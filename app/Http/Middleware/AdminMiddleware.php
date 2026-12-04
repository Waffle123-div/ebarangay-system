<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!auth()->check()) {
            return redirect()->route('admin.login');
        }

        $user = auth()->user();

        // Ignore accidental spaces and capitalization in role check
        if (trim(strtolower((string) $user->role)) !== 'admin') {
            return redirect()->route('resident.dashboard')->withErrors(['error' => 'Access Denied. Admins only.']);
        }

        // Enforce active status for administrator accounts
        if (trim(strtolower((string) $user->status)) !== 'active') {
            auth()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('admin.login')->withErrors([
                'email' => 'Your administrator account is inactive. Please contact a system administrator.',
            ]);
        }

        return $next($request);
    }
}