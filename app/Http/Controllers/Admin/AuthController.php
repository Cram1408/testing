<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function showLogin()
    {
        if (Auth::check() && Auth::user()->isAdmin() && ! Auth::user()->is_deactivated) {
            $landing = \App\Services\AdminRoleService::landingRoute(Auth::user());
            if ($landing) {
                return redirect()->route($landing);
            }
        }
        return view('admin.auth.login');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        $remember = $request->boolean('remember');

        if (Auth::attempt($credentials, $remember)) {
            $user = Auth::user();

            if (!$user->isAdmin()) {
                Auth::logout();
                return back()->withInput($request->only('email'))->withErrors([
                    'email' => 'Access denied. You do not have administrator permissions.',
                ]);
            }

            if ($user->is_deactivated) {
                Auth::logout();
                return back()->withInput($request->only('email'))->withErrors([
                    'email' => 'This administrator account has been deactivated. Please contact the Super Admin.',
                ]);
            }

            $landing = \App\Services\AdminRoleService::landingRoute($user);
            if (! $landing) {
                Auth::logout();
                return back()->withInput($request->only('email'))->withErrors([
                    'email' => 'Your administrator account has no module access. Please contact the Super Admin.',
                ]);
            }

            $request->session()->regenerate();
            return redirect()->route($landing)->with('success', 'Welcome to Store Admin Portal!');
        }

        return back()->withInput($request->only('email'))->withErrors([
            'email' => 'Invalid administrator credentials.',
        ]);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login')->with('success', 'Logged out of Admin Portal.');
    }
}
