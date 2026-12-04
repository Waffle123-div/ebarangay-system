<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EnsureResidentHasPin
{
    public function handle(Request $request, Closure $next)
    {
        $user = Auth::user();

        // Prevent administrator accounts from accessing resident portal routes
        if ($user && trim(strtolower((string) $user->role)) === 'admin') {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Administrator accounts cannot access the Resident Portal.'], 403);
            }
            return redirect()->route('admin.dashboard')->withErrors(['error' => 'Administrator accounts cannot access the Resident Portal.']);
        }

        // Enforce server-side session lock when the resident locked their screen
        if ($user && $request->session()->get('is_locked') === true) {
            if (!$request->routeIs('resident.dashboard', 'resident.session.unlock', 'resident.session.lock', 'resident.logout')) {
                if ($request->expectsJson()) {
                    return response()->json(['message' => 'Session is locked. Please unlock with your PIN.'], 423);
                }
                return redirect()->route('resident.dashboard')->with('warning', 'Your session is locked. Please enter your security PIN to continue.');
            }
        }

        // If they are a Resident, active, and DO NOT have a PIN set yet...
        if ($user && trim(strtolower((string) $user->role)) === 'resident' && trim(strtolower((string) $user->status)) === 'active' && is_null($user->security_pin)) {
            
            // Allow them to access the dashboard ONLY to see the PIN setup modal,
            // but block them from submitting any forms or navigating away!
            if (!$request->routeIs('resident.dashboard') && !$request->routeIs('resident.pin.setup')) {
                return redirect()->route('resident.dashboard')->with('warning', 'Please set up your security PIN first.');
            }
        }

        return $next($request);
    }
}