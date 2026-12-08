<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\FirebaseTokenGuard;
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

        // BUG-057: fresh, Google-provider, single-use token only.
        if (! FirebaseTokenGuard::passes($claims, 'google.com', $validated['id_token'])) {
            Log::warning('Firebase ID token freshness/provider/replay check failed.');
            return response()->json(['success' => false, 'message' => 'Invalid Google sign-in. Please try again.'], 401);
        }

        $uid = $claims->get('sub');
        $email = $claims->get('email');
        $name = trim((string) ($claims->get('name') ?? $validated['name'] ?? '')) ?: explode('@', $email)[0];
        // BUG-031 fix: use ?? so an omitted avatar key no longer crashes.
        $avatar = $claims->get('picture') ?? $validated['avatar'] ?? null;
        $avatar = $avatar ?: ('https://ui-avatars.com/api/?name=' . urlencode($name) . '&background=B45309&color=fff');

        [$user, $conflict] = $this->resolveGoogleUser($uid, $email, $name, $avatar);
        if ($conflict) {
            return response()->json(['success' => false, 'message' => 'This Google account conflicts with an existing account. Please contact support.'], 409);
        }

        // BUG-036: deactivated accounts cannot sign in via Google.
        if ($user->is_deactivated) {
            return response()->json(['success' => false, 'message' => 'This account has been deactivated. Please contact support.'], 403);
        }

        // BUG-057: remember-me only when the user opted in.
        Auth::login($user, $request->boolean('remember'));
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

            // BUG-066 residual: never link by an unverified Google email.
            $raw = $googleUser->getRaw();
            $emailVerified = $raw['email_verified'] ?? $raw['verified_email'] ?? null;
            if ($emailVerified === false || $emailVerified === 'false') {
                return redirect()->route('login')->with('error', 'Your Google email address is not verified.');
            }

            [$user, $conflict] = $this->resolveGoogleUser(
                $googleUser->getId(),
                $googleUser->getEmail(),
                $googleUser->getName() ?: ($googleUser->getNickname() ?: 'Google User'),
                $googleUser->getAvatar()
            );
            if ($conflict) {
                return redirect()->route('login')->with('error', 'This Google account conflicts with an existing account. Please contact support.');
            }

            // BUG-036: deactivated accounts cannot sign in via Google.
            if ($user->is_deactivated) {
                return redirect()->route('login')->with('error', 'This account has been deactivated. Please contact support.');
            }

            Auth::login($user, $request->boolean('remember')); // BUG-057: opt-in only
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
            return redirect()->route('login')->with('error', 'Google authentication failed. Please try again.');
        }
    }

    /**
     * Resolve a verified Google identity to a local account (BUG-037).
     *
     * Identity conflicts (google_id and email pointing at different
     * accounts, or the email account already linked to another Google
     * identity) are refused instead of silently picking the first row.
     *
     * Pre-hijacking defence: if the email-matched account was created
     * with a password but its email was never verified, that password
     * may belong to an attacker who registered the victim's email. On
     * first Google link the password is cleared and all existing
     * sessions/tokens are revoked; the owner can set a new password via
     * the reset flow.
     *
     * @return array{0: ?User, 1: bool} [user, conflict]
     */
    private function resolveGoogleUser(string $uid, string $email, string $name, ?string $avatar): array
    {
        $email = strtolower($email);
        $byGoogleId = User::where('google_id', $uid)->first();
        $byEmail = User::where('email', $email)->first();

        if ($byGoogleId && $byEmail && $byGoogleId->id !== $byEmail->id) {
            Log::warning('Google identity conflict: google_id and email match different accounts.');
            return [null, true];
        }

        $user = $byGoogleId ?: $byEmail;

        if (! $user) {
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

            return [$user, false];
        }

        if ($user->google_id && $user->google_id !== $uid) {
            Log::warning('Google identity conflict: email account linked to another Google identity.');
            return [null, true];
        }

        $isFirstLink = ! $user->google_id;
        $wasUnverifiedPasswordAccount = $isFirstLink
            && $user->password
            && ! $user->email_verified_at;

        $user->forceFill([
            'google_id'         => $user->google_id ?: $uid,
            'avatar'            => $user->avatar ?: $avatar,
            'email_verified_at' => $user->email_verified_at ?: now(),
            // BUG-037: drop a possibly attacker-chosen password.
            'password'          => $wasUnverifiedPasswordAccount ? null : $user->password,
        ])->save();

        if ($wasUnverifiedPasswordAccount) {
            Log::warning('Cleared unverified password on first Google link for user id ' . $user->id);
            $user->revokeAllCredentials();
        }

        return [$user, false];
    }
}
