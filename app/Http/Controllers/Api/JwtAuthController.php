<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\JwtService;
use App\Services\OtpService;
use App\Support\PhoneNumber;
use App\Support\ValidationRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpFoundation\Response;

class JwtAuthController extends Controller
{
    /** Bcrypt hash of a random string, for timing-equalised login failures. */
    private const DUMMY_HASH = '$2y$12$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';

    public function __construct(protected JwtService $jwtService, protected OtpService $otpService) {}

    /**
     * User registration with JWT token generation.
     */
    public function register(Request $request): JsonResponse
    {
        // BUG-051: canonical phone before validation/uniqueness checks.
        $request->merge(['phone' => PhoneNumber::normalize((string) $request->input('phone'))]);

        $validated = $request->validate(
            array_merge(
                ValidationRules::name(),
                [
                    'email'    => ['required', 'email', 'max:100', 'unique:users,email'],
                    'password' => ['required', 'string', Password::defaults(), 'confirmed'],
                    'address'  => 'nullable|string|max:255',
                    // BUG-032: same OTP proof as web registration.
                    'otp'      => ['required', 'string'],
                ],
                ValidationRules::phone('phone', true, unique: true), // BUG-018
                ValidationRules::addressFields(false),
                ValidationRules::avatar()
            ),
            array_merge(ValidationRules::commonMessages(), [
                'email.required'     => 'Email address is required.',
                'email.email'        => 'Please provide a valid email address.',
                // Generic: do not confirm the email is registered (BUG-056).
                'email.unique'       => 'These details cannot be used. If you already have an account, please sign in or reset your password.',
                'otp.required'       => 'Please verify your mobile number with the OTP sent to it.',
                'password.required'  => 'Password is required.',
                'password.min'       => 'Password must be at least 10 characters.',
                'password.confirmed' => 'Password confirmation does not match.',
            ])
        );

        // BUG-032: verify (and consume) the registration OTP for this
        // exact phone before creating anything.
        $otpResult = $this->otpService->verify($validated['phone'], $validated['otp'], 'registration');
        if (! $otpResult['success']) {
            return response()->json([
                'status'  => 'error',
                'code'    => 'otp_verification_failed',
                'message' => $otpResult['message'],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $avatarPath = null;
        if ($request->hasFile('avatar')) {
            $avatarPath = $request->file('avatar')->store('avatars', 'public');
        }

        // BUG-025: role is not mass-assignable; set it explicitly.
        $user = new User;
        $user->forceFill([
            'name'              => $validated['name'],
            'email'             => strtolower($validated['email']),
            'password'          => Hash::make($validated['password']),
            'role'              => 'customer',
            'phone'             => $validated['phone'],
            'avatar'            => $avatarPath,
            'address'           => $validated['address'] ?? null,
            'city'              => $validated['city'] ?? null,
            'state'             => $validated['state'] ?? null,
            'postal_code'       => $validated['postal_code'] ?? null,
            // BUG-032: phone OTP does not verify the email address.
            'email_verified_at' => null,
        ])->save();

        $tokenData = $this->jwtService->generateTokenPair($user);

        return response()->json([
            'status'  => 'success',
            'message' => 'Account created successfully! You are authenticated.',
            'data'    => $tokenData,
        ], Response::HTTP_CREATED);
    }

    /**
     * User login with credential validation and JWT token issuance.
     */
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email'    => 'required|email',
            'password' => 'required|string',
        ], [
            'email.required'    => 'Email address is required.',
            'email.email'       => 'Please enter a valid email address.',
            'password.required' => 'Password is required.',
        ]);

        $user = User::where('email', strtolower($credentials['email']))->first();

        // BUG-056: run a dummy hash check for unknown/passwordless
        // accounts so response timing does not reveal existence.
        $hash = ($user && $user->password) ? $user->password : self::DUMMY_HASH;
        $passwordOk = Hash::check($credentials['password'], $hash);

        if (! $user || ! $user->password || ! $passwordOk) {
            return response()->json([
                'status'  => 'error',
                'code'    => 'invalid_credentials',
                'message' => 'The provided email or password does not match our records.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        // BUG-036: deactivated accounts must not receive JWTs.
        if ($user->is_deactivated) {
            return response()->json([
                'status'  => 'error',
                'code'    => 'account_deactivated',
                'message' => 'This account has been deactivated. Please contact support.',
            ], Response::HTTP_FORBIDDEN);
        }

        $tokenData = $this->jwtService->generateTokenPair($user);

        return response()->json([
            'status'  => 'success',
            'message' => 'Authentication successful.',
            'data'    => $tokenData,
        ]);
    }

    /**
     * Get authenticated user profile and token details.
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $payload = $request->attributes->get('jwt_payload');

        return response()->json([
            'status' => 'success',
            'data'   => [
                // BUG-012: explicit allow-list, never the raw model
                // (which serialised password hash + remember_token).
                'user'    => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'avatar' => $user->avatar,
                    'role' => $user->role,
                    'address' => $user->address,
                    'city' => $user->city,
                    'state' => $user->state,
                    'postal_code' => $user->postal_code,
                    'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                    'created_at' => $user->created_at?->toIso8601String(),
                    'updated_at' => $user->updated_at?->toIso8601String(),
                ],
                'token'   => [
                    'jti'        => $payload->jti ?? null,
                    'issued_at'  => isset($payload->iat) ? date('Y-m-d H:i:s', $payload->iat) : null,
                    'expires_at' => isset($payload->exp) ? date('Y-m-d H:i:s', $payload->exp) : null,
                ],
            ],
        ]);
    }

    /**
     * Refresh access token using a valid refresh token (Token Rotation).
     */
    public function refresh(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'refresh_token' => 'required|string',
        ], [
            'refresh_token.required' => 'Refresh token is required.',
        ]);

        $result = $this->jwtService->refreshToken($validated['refresh_token']);

        if (! $result['success']) {
            return response()->json([
                'status'  => 'error',
                'code'    => $result['code'] ?? 'token_refresh_failed',
                'message' => $result['error'] ?? 'Unable to refresh token.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Token refreshed successfully.',
            'data'    => $result['data'],
        ]);
    }

    /**
     * Invalidate (revoke) access token and log out.
     */
    public function logout(Request $request): JsonResponse
    {
        $token = $request->attributes->get('jwt_token');

        if ($token) {
            $this->jwtService->revoke($token);
        }

        // Also revoke refresh token if supplied in the request body
        if ($request->filled('refresh_token')) {
            $this->jwtService->revoke($request->input('refresh_token'));
        }

        // BUG-045: logout revokes ALL of the user's tokens/sessions, not
        // just the ones the client volunteered — a stolen refresh token
        // must not survive logout.
        $request->user()?->revokeAllCredentials();

        return response()->json([
            'status'  => 'success',
            'message' => 'Successfully logged out. Your token has been revoked.',
        ]);
    }
}

