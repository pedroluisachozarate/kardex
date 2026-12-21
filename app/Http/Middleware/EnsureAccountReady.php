<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EnsureAccountReady
{
    public function handle(Request $request, Closure $next)
    {
        if (config('mobile.enabled')) {
            abort_unless($request->user()->id === session('mobile.owner') && session('mobile.token')
                && $request->user()->role !== 'admin', 403);
            if (! $request->isMethod('GET')) {
                abort_unless($request->routeIs('device.*', 'password.update', 'logout', 'projects.photo-upload', 'interventions.transition', 'interventions.unlock'), 403);
            }
        }
        if (! $request->user()->active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['email' => 'La cuenta está inactiva.']);
        }
        if ($request->user()->must_change_password && ! $request->routeIs('password.*', 'logout')) {
            return redirect()->route('password.edit');
        }

        return $next($request);
    }
}
