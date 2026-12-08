<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SuperAdminMiddleware
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (!auth()->check()) {
            return redirect()->route('admin.login')->with('error', 'Please log in to access the Super Admin panel.');
        }

        if (auth()->user()->is_deactivated) {
            auth()->logout();
            return redirect()->route('admin.login')->with('error', 'Your administrator account has been deactivated. Please contact the Super Admin.');
        }

        if (!auth()->user()->isSuperAdmin()) {
            // BUG-054: settings/admin management are Super-Admin-only
            // (not assignable modules). Redirect to a permitted module
            // instead of assuming dashboard access.
            $landing = \App\Services\AdminRoleService::landingRoute(auth()->user());
            $message = 'Access denied. Super Administrator privileges are required to access this module.';

            if ($landing) {
                return redirect()->route($landing)->with('error', $message);
            }

            abort(403, $message);
        }

        return $next($request);
    }
}

