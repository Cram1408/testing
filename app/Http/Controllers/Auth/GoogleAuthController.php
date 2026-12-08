<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use Kreait\Firebase\JWT\Error\IdTokenVerificationFailed;
use Kreait\Firebase\JWT\IdTokenVerifier;

class GoogleAuthController extends Controller
{
    /**
     * Redirect to login page where Firebase Google sign-in is handled.
     */
    public function redirectToGoogle()
    {
        return redirect()->route('login');
    }

    /**
     * Handle Firebase Google authentication callback via AJAX.
     */
    public function handleFirebaseLogin(Request $request)
    {
        // BUG-001 fix: never trust email/uid from the client. The Firebase
        // ID token is now required and verified (signature, audience,
        // issuer, expiry) against Google's public keys before any
        // identity is accepted. Identity comes only from the verified
        // token's claims.
        $validated = $request->validate([
            'email'    => 'required|email|max:100',
            'name'     => 'nullable|string|max:100',
            'uid'      => 'required|string|max:128',
            'avatar'   => 'nullable|string',
            'id_token' => 'required|string',
        ]);

        $projectId = config('services.firebase.project_id');

        if (! $projectId) {
            Log::error('Firebase login attempted without FIREBASE_PROJECT_ID configured.');

            return response()->json(['success' => false, 'message' => 'Google sign-in is not configured.'], 500);
        }

        try {
            $verifiedToken = IdTokenVerifier::createWithProjectId($projectId)
                ->verifyIdToken($validated['id_token']);
        } catch (IdTokenVerificationFailed $e) {
            Log::warning('Firebase ID token verification failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Invalid Google sign-in. Please try again.'], 401);
        }

        $claims = $verifiedToken->claims();

        // The client-supplied email/uid must match the verified token exactly.
        // A mismatch means the request mixed a real token with someone else's identity.
        if ($claims->get('sub') !== $validated['uid']
            || strtolower((string) $claims->get('email')) !== strtolower($validated['email'])
            || $claims->get('email_verified') !== true) {
            Log::warning('Firebase ID token identity mismatch for email: ' . $validated['email']);

            return response()->json(['success' => false, 'message' => 'Invalid Google sign-in. Please try again.'], 401);
        }

        $uid = $claims->get('sub');
        $email = $claims->get('email');
        $name = trim((string) ($claims->get('name') ?? $validated['name'] ?? '')) ?: explode('@', $email)[0];
        // BUG-031 fix: use ?? so an omitted avatar key no longer crashes.
        $avatar = $claims->get('picture') ?? $validated['avatar'] ?? null;
        $avatar = $avatar ?: ('https://ui-avatars.com/api/?name=' . urlencode($name) . '&background=B45309&color=fff');

        // Look up existing user by Google ID or email
        $user = User::where('google_id', $uid)
            ->orWhere('email', $email)
            ->first();

        if ($user) {
            // BUG-036: deactivated accounts cannot sign in via Google.
            if ($user->is_deactivated) {
                return response()->json(['success' => false, 'message' => 'This account has been deactivated. Please contact support.'], 403);
            }

            // BUG-025: google_id is not mass-assignable; set it explicitly.
            $user->forceFill([
                'google_id' => $user->google_id ?: $uid,
                'avatar'    => $user->avatar ?: $avatar,
                'email_verified_at' => $user->email_verified_at ?: now(),
            ])->save();
        } else {
            $user = new User;
            $user->forceFill([
                'name'              => $name,
                'email'             => $email,
                'google_id'         => $uid,
                'avatar'            => $avatar,
                'role'              => 'customer',
                'email_verified_at' => now(),
                'password'          => null,
            ])->save();
        }

        Auth::login($user, true);
        $request->session()->regenerate();

        $landing = $user->isAdmin() ? \App\Services\AdminRoleService::landingRoute($user) : null;
        $redirectUrl = $landing
            ? route($landing)
            : redirect()->intended(route('customer.dashboard'))->getTargetUrl();

        return response()->json([
            'success'      => true,
            'redirect_url' => $redirectUrl,
            'message'      => 'Successfully signed in with Google! Welcome back, ' . $user->name . '.',
        ]);
    }

    /**
     * Obtain the user information from Google.
     */
    public function handleGoogleCallback(Request $request)
    {
        // Check for cancellation or error returned by Google
        if ($request->has('error') || $request->has('denied')) {
            return redirect()->route('login')->with('warning', 'Google sign-in was cancelled.');
        }

        try {
            $googleUser = Socialite::driver('google')->user();

            if (! $googleUser || ! $googleUser->getEmail()) {
                return redirect()->route('login')->with('error', 'Failed to retrieve your account details from Google.');
            }

            // Check if user already exists with this google_id or email
            $user = User::where('google_id', $googleUser->getId())
                ->orWhere('email', $googleUser->getEmail())
                ->first();

            if ($user) {
                // BUG-036: deactivated accounts cannot sign in via Google.
                if ($user->is_deactivated) {
                    return redirect()->route('login')->with('error', 'This account has been deactivated. Please contact support.');
                }

                // Link Google ID and update avatar if not already present
                // BUG-025: google_id is not mass-assignable; set it explicitly.
                $user->forceFill([
                    'google_id' => $user->google_id ?: $googleUser->getId(),
                    'avatar'    => $user->avatar ?: $googleUser->getAvatar(),
                ])->save();
            } else {
                // Create a new customer user
                $user = new User;
                $user->forceFill([
                    'name'              => $googleUser->getName() ?: ($googleUser->getNickname() ?: 'Google User'),
                    'email'             => $googleUser->getEmail(),
                    'google_id'         => $googleUser->getId(),
                    'avatar'            => $googleUser->getAvatar(),
                    'role'              => 'customer',
                    'email_verified_at' => now(),
                    'password'          => null,
                ])->save();
            }

            Auth::login($user, true);
            $request->session()->regenerate();

            if ($user->isAdmin()) {
                $landing = \App\Services\AdminRoleService::landingRoute($user);
                if ($landing) {
                    return redirect()->route($landing);
                }
            }

            return redirect()->intended(route('customer.dashboard'))
                ->with('success', 'Successfully signed in with Google! Welcome back, ' . $user->name . '.');

        } catch (Exception $e) {
            Log::error('Google OAuth Callback Error: ' . $e->getMessage());
            return redirect()->route('login')->with('error', 'Google authentication failed: ' . $e->getMessage());
        }
    }
}
