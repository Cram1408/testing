<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\OtpSessionProof;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;

class ForgotPasswordController extends Controller
{
    /**
     * Display the Forgot Password page (supports both Mobile OTP & Email Link).
     */
    public function showForgotForm()
    {
        if (Auth::check()) {
            return redirect()->route('customer.dashboard');
        }
        return view('auth.forgot-password');
    }

    /**
     * Reset password via verified Mobile OTP.
     */
    public function resetWithOtp(Request $request)
    {
        $request->merge(['phone' => PhoneNumber::normalize((string) $request->input('phone'))]);
        $validated = $request->validate([
            'phone'    => ['required', 'regex:/^[6-9]\\d{9}$/'],
            'password' => ['required', 'string', PasswordRule::defaults(), 'confirmed'],
        ], [
            'phone.required' => 'Mobile number is required.',
            'phone.regex'    => 'Enter a valid 10-digit Indian mobile number.',
            'password.min'   => 'Password must be at least 10 characters.',
        ]);

        $phone = $validated['phone'];

        // BUG-056: one generic failure for missing/expired proof, unknown
        // number, duplicate legacy numbers and deactivated accounts, so
        // the endpoint cannot enumerate registered phones.
        $generic = fn () => back()->withInput()->withErrors([
            'phone' => 'We could not reset the password with the details provided. Please verify the OTP and try again, or contact support.',
        ]);

        // Timestamped, expiring, single-use proof (BUG-057).
        if (! OtpSessionProof::consume($request->session(), 'password_reset', $phone)) {
            return $generic();
        }

        $matches = User::where('phone', $phone)->get();
        if ($matches->count() !== 1) {
            return $generic();
        }
        $user = $matches->first();

        // BUG-036: a deactivated account cannot reset its way back in.
        if ($user->is_deactivated) {
            return $generic();
        }

        $user->update(['password' => Hash::make($validated['password'])]);

        // BUG-045: revoke other sessions, remember-me and all JWTs.
        $user->revokeAllCredentials();

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('customer.dashboard')
            ->with('success', 'Your password has been successfully reset! Welcome back, ' . $user->name . '.');
    }

    /**
     * Send password reset link to user's email.
     *
     * BUG-003 fix: the reset link must only ever reach the mailbox owner.
     * It is sent by email (Password::sendResetLink, via the user's
     * ResetPassword notification) and is never returned in the response.
     * The reply is identical whether or not the account exists, so the
     * endpoint cannot be used to enumerate registered email addresses.
     * The broker's status is intentionally ignored for that reason.
     */
    public function sendResetEmail(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        // BUG-056: approximate the mail-path work for unknown emails so
        // timing does not reveal existence. (The broker itself only
        // sends when the account exists.)
        if (User::where('email', strtolower($request->input('email')))->exists()) {
            Password::sendResetLink($request->only('email'));
        } else {
            Hash::make(Str::random(32));
        }

        return back()->with('status', 'If an account exists for that email address, a password reset link has been sent to it. Please check your inbox (and spam folder).');
    }

    /**
     * Display the reset password form (from email link).
     */
    public function showResetForm(Request $request, $token)
    {
        return view('auth.reset-password', [
            'token' => $token,
            'email' => $request->query('email'),
        ]);
    }

    /**
     * Process password reset via token from email link.
     */
    public function resetWithEmail(Request $request)
    {
        $request->validate([
            'token'    => 'required',
            'email'    => 'required|email',
            'password' => ['required', 'string', PasswordRule::defaults(), 'confirmed'],
        ]);

        // BUG-056: identical failure for unknown email, bad/expired
        // token and deactivated account.
        $generic = fn () => back()->withErrors([
            'email' => 'This password reset link is invalid or has expired. Please request a new one.',
        ]);

        $email = strtolower($request->email);
        $user = User::where('email', $email)->first();
        if (! $user || $user->is_deactivated) {
            // Dummy hash check for timing parity with the token check.
            Hash::check($request->token, '$2y$12$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
            return $generic();
        }

        // BUG-043: consume the token atomically — conditional delete
        // inside a transaction; only the request that actually deletes
        // the row may reset the password.
        $reset = DB::transaction(function () use ($request, $email, $user) {
            $record = DB::table('password_reset_tokens')
                ->where('email', $email)->lockForUpdate()->first();

            if (! $record || ! Hash::check($request->token, $record->token)) {
                return false;
            }

            if (now()->subMinutes(60)->gt($record->created_at)) {
                DB::table('password_reset_tokens')->where('email', $email)->delete();
                return false;
            }

            $deleted = DB::table('password_reset_tokens')
                ->where('email', $email)
                ->where('token', $record->token)
                ->delete();

            if ($deleted !== 1) {
                return false;
            }

            $user->update(['password' => Hash::make($request->password)]);

            return true;
        });

        if (! $reset) {
            return $generic();
        }

        // BUG-045: revoke other sessions, remember-me and all JWTs.
        $user->revokeAllCredentials();

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('customer.dashboard')
            ->with('success', 'Your password has been reset successfully! Welcome back.');
    }
}
