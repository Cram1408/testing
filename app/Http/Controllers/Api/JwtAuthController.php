<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\JwtService;
use App\Support\ValidationRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpFoundation\Response;

class JwtAuthController extends Controller
{
    public function __construct(protected JwtService $jwtService) {}

    /**
     * User registration with JWT token generation.
     */
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate(
            array_merge(
                ValidationRules::name(),
                [
                    'email'    => ['required', 'email', 'max:100', 'unique:users,email'],
                    'password' => ['required', 'string', Password::defaults(), 'confirmed'],
                    'address'  => 'nullable|string|max:255',
                ],
                ValidationRules::phone('phone', true, unique: true), // BUG-018
                ValidationRules::addressFields(false),
                ValidationRules::avatar()
            ),
            array_merge(ValidationRules::commonMessages(), [
                'email.required'     => 'Email address is required.',
                'email.email'        => 'Please provide a valid email address.',
                'email.unique'       => 'An account with this email address already exists.',
                'password.required'  => 'Password is required.',
                'password.min'       => 'Password must be at least 10 characters.',
                'password.confirmed' => 'Password confirmation does not match.',
            ])
        );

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
            'email_verified_at' => now(),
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

        if (! $user || ! $user->password || ! Hash::check($credentials['password'], $user->password)) {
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
        if ($request->has('refresh_token')) {
            $this->jwtService->revoke($request->input('refresh_token'));
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Successfully logged out. Your token has been revoked.',
        ]);
    }
}

