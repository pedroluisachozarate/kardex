<?php

namespace App\Http\Middleware;

use App\Services\Device\DeviceProfile;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DeviceDatabase
{
    public function handle(Request $request, Closure $next)
    {
        if (! config('mobile.enabled')) {
            return $next($request);
        }
        $default = DB::getDefaultConnection();
        try {
            if ($owner = $request->session()->get('mobile.owner')) {
                DeviceProfile::select((int) $owner);
            }
            $response = $next($request);
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        } finally {
            DB::setDefaultConnection($default);
        }
    }
}
