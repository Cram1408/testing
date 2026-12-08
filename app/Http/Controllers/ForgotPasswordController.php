<?php

namespace App\Http\Controllers;

use App\Models\User;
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
        $validated = $request->validate([
            'phone'    => ['required', 'regex:/^[6-9]\d{9}$/'],
            'password' => ['required', 'string', PasswordRule::defaults(), 'confirmed'],
        ], [
            'phone.required' => 'Mobile number is required.',
            'phone.regex'    => 'Enter a valid 10-digit Indian mobile number.',
            'password.min'   => 'Password must be at least 10 characters.',
        ]);

        $phone = $validated['phone'];
        $sessionKey = "otp_verified_password_reset_{$phone}";

        // Ensure the phone number was verified via OTP in this session
        if (! $request->session()->get($sessionKey)) {
            return back()->withInput()->withErrors([
                'phone' => 'Please verify the OTP sent to your mobile number before resetting your password.',
            ]);
        }

        // Find user by phone (BUG-018: phone is unique; refuse if legacy duplicates exist)
        $matches = User::where('phone', $phone)->get();
        if ($matches->count() > 1) {
            return back()->withInput()->withErrors([
                'phone' => 'Multiple accounts share this mobile number. Please contact support.',
            ]);
        }
        $user = $matches->first();
        if (! $user) {
            return back()->withInput()->withErrors([
                'phone' => 'No account found with this mobile number.',
            ]);
        }

        // BUG-036: a deactivated account cannot reset its way back in.
        if ($user->is_deactivated) {
            return back()->withInput()->withErrors([
                'phone' => 'This account has been deactivated. Please contact support.',
            ]);
        }

        // Update password and clear session OTP flag
        $user->update([
            'password' => Hash::make($validated['password']),
        ]);
        $request->session()->forget($sessionKey);

        // Auto login user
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

        Password::sendResetLink($request->only('email'));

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

        $user = User::where('email', $request->email)->first();
        if (! $user) {
            return back()->withErrors(['email' => 'No account found with this email address.']);
        }

        // Verify token in password_reset_tokens table
        $record = DB::table('password_reset_tokens')->where('email', $request->email)->first();
        if (! $record || ! Hash::check($request->token, $record->token)) {
            return back()->withErrors(['email' => 'This password reset link is invalid or has expired. Please request a new one.']);
        }

        // BUG-036: a deactivated account cannot reset its way back in.
        if ($user->is_deactivated) {
            return back()->withErrors(['email' => 'This account has been deactivated. Please contact support.']);
        }

        // Check token expiration (60 minutes default)
        if (now()->subMinutes(60)->gt($record->created_at)) {
            DB::table('password_reset_tokens')->where('email', $request->email)->delete();
            return back()->withErrors(['email' => 'This password reset link has expired. Please request a new one.']);
        }

        // Update password and remove used token
        $user->update([
            'password' => Hash::make($request->password),
        ]);
        DB::table('password_reset_tokens')->where('email', $request->email)->delete();

        // Auto login user
        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('customer.dashboard')
            ->with('success', 'Your password has been reset successfully! Welcome back.');
    }
}

