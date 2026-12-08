<?php

namespace App\Http\Controllers;

use Kreait\Firebase\JWT\Error\IdTokenVerificationFailed;
use Kreait\Firebase\JWT\IdTokenVerifier;
use App\Services\OtpService;
use App\Support\FirebaseTokenGuard;
use App\Support\OtpSessionProof;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class OtpController extends Controller
{
    public function __construct(protected OtpService $otpService) {}

    /**
     * Send / Resend OTP to a given phone number.
     * Called via AJAX (returns JSON).
     */
    public function send(Request $request)
    {
        // BUG-051: accept +91/0-prefixed forms, store/compare canonical.
        $request->merge(['phone' => PhoneNumber::normalize((string) $request->input('phone'))]);
        $request->validate([
            'phone'   => ['required', 'regex:/^[6-9]\d{9}$/'],
            'purpose' => ['sometimes', 'in:registration,login,password_reset,phone_change'],
        ]);

        $phone   = $request->input('phone');
        $purpose = $request->input('purpose', 'registration');

        if ($purpose === 'phone_change' && ! Auth::check()) {
            return response()->json(['success' => false, 'message' => 'Please sign in first.'], 401);
        }

        // BUG-056: password-reset OTP send must not reveal whether the
        // number is registered — identical response either way, but no
        // OTP is actually created for unknown numbers.
        if ($purpose === 'password_reset'
            && ! \App\Models\User::where('phone', $phone)->exists()) {
            return response()->json([
                'success'    => true,
                'message'    => "OTP sent to +91 {$phone}. Valid for 10 minutes.",
                'expires_at' => now()->addMinutes(OtpService::EXPIRY_MINUTES)->toIso8601String(),
                'cooldown'   => OtpService::RESEND_COOLDOWN,
            ]);
        }

        if ($this->otpService->isOnCooldown($phone, $purpose)) {
            $remaining = $this->otpService->cooldownSecondsRemaining($phone, $purpose);
            return response()->json([
                'success'   => false,
                'message'   => "Please wait {$remaining} second(s) before requesting a new OTP.",
                'cooldown'  => $remaining,
            ], 429);
        }

        try {
            $result = $this->otpService->send($phone, $purpose);
            $response = [
                'success'    => true,
                'message'    => "OTP sent to +91 {$phone}. Valid for 10 minutes.",
                'expires_at' => $result['expires_at']->toIso8601String(),
                'cooldown'   => OtpService::RESEND_COOLDOWN,
            ];

            if (app()->environment('local')) {
                $response['dev_otp'] = $result['otp'];
            }

            return response()->json($response);
        } catch (\Throwable $e) {
            Log::error('OTP send failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to send OTP. Please try again.',
            ], 500);
        }
    }

    /**
     * Verify OTP entered by the user.
     * Called via AJAX (returns JSON).
     */
    public function verify(Request $request)
    {
        $request->merge(['phone' => PhoneNumber::normalize((string) $request->input('phone'))]);
        $request->validate([
            'phone'             => ['required', 'regex:/^[6-9]\d{9}$/'],
            'otp'               => ['nullable', 'string'],
            'purpose'           => ['sometimes', 'in:registration,login,password_reset,phone_change'],
            'id_token'          => ['nullable', 'string'],
            // NOTE: 'firebase_verified' is intentionally NOT accepted here.
            // A boolean sent by the client is not proof of anything (BUG-004).
            // Firebase Phone Auth must be proven with a verified ID token, below.
        ]);

        $phone   = $request->input('phone');
        $otp     = $request->input('otp');
        $purpose = $request->input('purpose', 'registration');

        if ($purpose === 'phone_change' && ! Auth::check()) {
            return response()->json(['success' => false, 'message' => 'Please sign in first.'], 401);
        }

        // Firebase Phone Auth path: only when a real ID token is supplied.
        // The Blade views already obtain this token via
        // userCredential.user.getIdToken() after confirm(otp); they previously
        // sent only the boolean flag instead of the token itself.
        if ($request->filled('id_token')) {
            $projectId = config('services.firebase.project_id');

            if (! $projectId) {
                Log::error('Firebase OTP verification attempted without FIREBASE_PROJECT_ID configured.');

                return response()->json([
                    'success' => false,
                    'message' => 'Mobile verification is not configured. Please try again.',
                ], 500);
            }

            try {
                $verifiedToken = IdTokenVerifier::createWithProjectId($projectId)
                    ->verifyIdToken($request->input('id_token'));
            } catch (IdTokenVerificationFailed $e) {
                Log::warning('Firebase OTP token verification failed: ' . $e->getMessage());

                return response()->json([
                    'success' => false,
                    'message' => 'Invalid verification. Please try again.',
                ], 401);
            }

            // The token's phone_number claim (E.164, e.g. +919988776655) must
            // match the phone number being verified — otherwise a real token
            // for one number could be replayed for another.
            $tokenPhone = $verifiedToken->claims()->get('phone_number');

            // BUG-057: fresh, phone-provider, single-use token only.
            if (! FirebaseTokenGuard::passes($verifiedToken->claims(), 'phone', $request->input('id_token'))) {
                Log::warning('Firebase OTP token freshness/provider/replay check failed for phone: ' . $phone);

                return response()->json([
                    'success' => false,
                    'message' => 'Invalid verification. Please try again.',
                ], 401);
            }

            if (! $tokenPhone || $this->normalizePhone((string) $tokenPhone) !== $phone) {
                Log::warning('Firebase OTP token phone mismatch for phone: ' . $phone);

                return response()->json([
                    'success' => false,
                    'message' => 'Invalid verification. Please try again.',
                ], 401);
            }

            OtpSessionProof::grant($request->session(), $purpose, $phone);

            return response()->json([
                'success' => true,
                'message' => 'Mobile number verified successfully via Firebase!',
            ]);
        }

        if (empty($otp)) {
            return response()->json([
                'success' => false,
                'message' => 'Please enter the 6-digit OTP code.',
            ], 422);
        }

        $result = $this->otpService->verify($phone, $otp, $purpose);

        if ($result['success']) {
            // Timestamped, expiring proof (BUG-057)
            OtpSessionProof::grant($request->session(), $purpose, $phone);
        }

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    /**
     * Normalize a phone number to the 10-digit Indian form used in requests
     * (e.g. '+919988776655' or '919988776655' -> '9988776655').
     */
    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (str_starts_with($digits, '91') && strlen($digits) === 12) {
            $digits = substr($digits, 2);
        }

        return $digits;
    }
}
