<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class RequireFamilyAccess
{
    public function handle(Request $request, Closure $next)
    {
        if (! $request->user()?->can('family-view')) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            abort(403, 'This account does not have active access.');
        }

        return $next($request);
    }
}
