<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\ValidationRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class CustomerAuthController extends Controller
{
    public function showLogin()
    {
        if (Auth::check()) {
            if (Auth::user()->is_deactivated) {
                Auth::logout();
                return view('auth.customer-login');
            }
            $landing = Auth::user()->isAdmin() ? \App\Services\AdminRoleService::landingRoute(Auth::user()) : null;
            return $landing
                ? redirect()->route($landing)
                : redirect()->route('customer.dashboard');
        }
        return view('auth.customer-login');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email'    => 'required|email',
            'password' => 'required',
        ]);

        $remember = $request->boolean('remember');

        if (Auth::attempt($credentials, $remember)) {
            $request->session()->regenerate();

            if (Auth::user()->is_deactivated) {
                Auth::logout();
                return back()->withInput($request->only('email'))->withErrors([
                    'email' => 'Your account has been deactivated. Please contact customer support.',
                ]);
            }

            if (Auth::user()->isAdmin()) {
                $landing = \App\Services\AdminRoleService::landingRoute(Auth::user());
                if ($landing) {
                    return redirect()->route($landing);
                }
                // Admin with no modules: no admin page is available.
                Auth::logout();
                return back()->withInput($request->only('email'))->withErrors([
                    'email' => 'Your administrator account has no module access. Please contact the Super Admin.',
                ]);
            }

            return redirect()->intended(route('customer.dashboard'))
                ->with('success', 'Welcome back, ' . Auth::user()->name . '!');
        }

        return back()->withInput($request->only('email'))->withErrors([
            'email' => 'The provided credentials do not match our records.',
        ]);
    }

    public function showRegister()
    {
        if (Auth::check()) {
            return redirect()->route('customer.dashboard');
        }
        return view('auth.customer-register');
    }

    public function register(Request $request)
    {
        $validated = $request->validate(
            array_merge(
                ValidationRules::name(),
                [
                    'email'    => 'required|email|unique:users,email|max:100',
                    'password' => ['required', 'string', Password::defaults(), 'confirmed'],
                    'address'  => 'nullable|string|max:255',
                ],
                ValidationRules::phone('phone', true, unique: true), // BUG-018
                ValidationRules::addressFields(false),
                ValidationRules::avatar()
            ),
            ValidationRules::commonMessages()
        );

        // Ensure the mobile number was OTP-verified in this session
        $sessionKey = "otp_verified_registration_{$validated['phone']}";
        if (! $request->session()->get($sessionKey)) {
            return back()->withInput()->withErrors([
                'phone' => 'Please verify your mobile number with OTP before creating an account.',
            ]);
        }

        $avatarPath = null;
        if ($request->hasFile('avatar')) {
            $avatarPath = $request->file('avatar')->store('avatars', 'public');
        }

        // BUG-025: role is not mass-assignable; set it explicitly.
        $user = new User;
        $user->forceFill([
            'name'        => $validated['name'],
            'email'       => $validated['email'],
            'password'    => Hash::make($validated['password']),
            'role'        => 'customer',
            'phone'       => $validated['phone'],
            'avatar'      => $avatarPath,
            'address'     => $validated['address'] ?? null,
            'city'        => $validated['city'] ?? null,
            'state'       => $validated['state'] ?? null,
            'postal_code' => $validated['postal_code'] ?? null,
        ])->save();

        // Consume the session flag so it cannot be replayed
        $request->session()->forget($sessionKey);

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('customer.dashboard')
            ->with('success', 'Your account has been created successfully!');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')->with('success', 'You have been logged out.');
    }
}
