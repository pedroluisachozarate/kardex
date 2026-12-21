<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuthenticateMobile
{
    public function handle(Request $request, Closure $next)
    {
        abort_if(config('mobile.enabled'), 404);
        $plain = $request->bearerToken();
        abort_unless($plain && strlen($plain) <= 200, 401);
        $token = DB::table('mobile_tokens')->where('token_hash', hash('sha256', $plain))->first();
        abort_unless($token, 401);
        $user = User::find($token->user_id);
        abort_unless($user, 401);
        $expired = $token->expires_at <= now()->toDateTimeString();
        $request->attributes->set('expired_token', $expired);
        if (! $request->routeIs('replica.pull')) {
            abort_if($expired, 401);
            abort_unless($user->active && ! $user->must_change_password && in_array($user->role, ['tecnico', 'consulta', 'supervisor']), 403);
            if ($request->is('api/mobile/drafts*')) {
                abort_unless($user->role === 'tecnico', 403);
            }
            if ($token->expires_at < now()->addDays(15)->toDateTimeString()) {
                DB::table('mobile_tokens')->where('id', $token->id)->update(['expires_at' => now()->addDays(30)]);
            }
        }
        auth()->setUser($user);
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('mobile_token_id', $token->id);

        return $next($request);
    }
}
