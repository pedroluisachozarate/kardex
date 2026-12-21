<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Device\DeviceProfile;
use App\Services\Device\Synchronize;
use App\Services\MobileGateway;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MobileAppController extends Controller
{
    public function start(Request $request)
    {
        abort_unless(config('mobile.enabled'), 404);
        $destination = $this->destination($request);
        if (Auth::check() && Auth::id() === session('mobile.owner') && session('mobile.token')) {
            return redirect($destination);
        }
        // An upgraded installation can still have the previous encrypted session.
        if (session('mobile.token') && session('mobile.owner') && session('mobile.user.id') === session('mobile.owner')) {
            return $this->activate($request, session('mobile.user'));
        }
        $state = $request->session()->get('mobile.app_state');
        if (! $state) {
            $state = Str::random(64);
            $request->session()->put('mobile.app_state', $state);
        }
        app(MobileGateway::class)->request();
        $target = rtrim(config('mobile.server_url'), '/').'/native/entry?'.http_build_query(['state' => $state, 'path' => $destination, 'unified' => 1, ...(config('mobile.desktop_runtime') ? ['device' => 'desktop'] : [])]);

        return response()->view('mobile-entry', ['serverEntry' => $target])->header('Cache-Control', 'no-store');
    }

    public function entry(Request $request)
    {
        abort_if(config('mobile.enabled'), 404);
        $data = $request->validate(['state' => ['required', 'regex:/^[A-Za-z0-9]{64}$/']]);
        if ($request->query('device') === 'desktop') {
            $request->session()->put('native_app_device', 'desktop');
        } else {
            $request->session()->forget('native_app_device');
        }
        $request->session()->put('native_app_state', $data['state']);

        $path = $this->destination($request);
        if ($request->boolean('unified')) {
            $request->session()->put('native_unified', true);

            return redirect()->route('native.connect');
        }

        return redirect($path);
    }

    public static function deviceOrigin(): string
    {
        return session('native_app_device') === 'desktop'
            ? rtrim(config('mobile.desktop_origin') ?: 'http://127.0.0.1:8003', '/') : 'http://127.0.0.1';
    }

    private function destination(Request $request): string
    {
        $data = $request->validate(['path' => ['nullable', 'regex:#^/(?:proyectos(?:/[0-9]+)?|intervenciones/[0-9]+(?:/imprimir)?|administracion|password)?$#']]);

        return $data['path'] ?? '/';
    }

    public function prepare(Request $request)
    {
        abort_if(config('mobile.enabled'), 404);
        $user = $request->user();
        if ($user->role === 'admin') {
            return redirect()->route('dashboard');
        }
        abort_unless($user->active && ! $user->must_change_password && in_array($user->role, ['tecnico', 'supervisor', 'consulta']), 403);
        $state = $request->session()->get('native_app_state');
        abort_unless(is_string($state) && preg_match('/^[A-Za-z0-9]{64}$/', $state), 403);
        $code = Str::random(64);
        DB::table('mobile_handoffs')->where('expires_at', '<', now())->delete();
        DB::table('mobile_handoffs')->insert(['user_id' => $user->id, 'code_hash' => hash('sha256', $code), 'state_hash' => hash('sha256', $state), 'expires_at' => now()->addMinute()]);

        $deviceUrl = self::deviceOrigin().'/mobile/handoff?'.http_build_query(['code' => $code, 'state' => $state]);
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->view('mobile-return', compact('deviceUrl'))->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function exchange(Request $request)
    {
        abort_if(config('mobile.enabled'), 404);
        $data = $request->validate(['code' => ['required', 'regex:/^[A-Za-z0-9]{64}$/'], 'state' => ['required', 'regex:/^[A-Za-z0-9]{64}$/']]);

        return DB::transaction(function () use ($request, $data) {
            $handoff = DB::table('mobile_handoffs')->where('code_hash', hash('sha256', $data['code']))->where('state_hash', hash('sha256', $data['state']))->where('expires_at', '>', now())->lockForUpdate()->first();
            abort_unless($handoff, 401);
            $user = User::find($handoff->user_id);
            abort_unless($user && $user->active && ! $user->must_change_password && in_array($user->role, ['tecnico', 'supervisor', 'consulta']), 403);
            DB::table('mobile_handoffs')->where('id', $handoff->id)->delete();
            $request->setUserResolver(fn () => $user);
            $sync = app(MobileSyncController::class);

            return response()->json($sync->credentials($user, $data['state']))->header('Cache-Control', 'no-store');
        });
    }

    public function signout(Request $request)
    {
        abort_unless(config('mobile.enabled'), 404);
        $expected = $request->session()->get('mobile.app_state');
        abort_unless(is_string($expected) && is_string($request->query('state')) && hash_equals($expected, $request->query('state')), 403);
        Auth::logout();
        $request->session()->forget(['mobile.owner', 'mobile.user', 'mobile.token', 'mobile.catalog', 'mobile.app_state']);
        $request->session()->regenerate();

        return redirect()->route('mobile.start');
    }

    public function receive(Request $request)
    {
        abort_unless(config('mobile.enabled'), 404);
        $data = $request->validate(['code' => ['required', 'regex:/^[A-Za-z0-9]{64}$/'], 'state' => ['required', 'regex:/^[A-Za-z0-9]{64}$/']]);
        $expected = $request->session()->get('mobile.app_state');
        abort_unless(is_string($expected) && hash_equals($expected, $data['state']), 403);
        $phase = 'exchange';
        try {
            $response = app(MobileGateway::class)->request()->post('handoff', $data)->throw();
            $phase = 'validate_response';
            $auth = $response->json();
            if (! isset($auth['user']['id'], $auth['token'], $auth['user']['role'])) {
                throw new \RuntimeException('Respuesta incompleta.');
            }
            $phase = 'store_session';
            $request->session()->regenerate();
            $request->session()->forget(['mobile.catalog', 'mobile.downloaded_at']);
            $request->session()->put(['mobile.owner' => $auth['user']['id'], 'mobile.user' => $auth['user'],
                'mobile.token' => Crypt::encryptString($auth['token']), 'mobile.app_state' => Str::random(64)]);
            DeviceProfile::select($auth['user']['id']);

            return $this->activate($request, $auth['user']);
        } catch (\Throwable $exception) {
            Log::warning('mobile_download_failed', [
                'exception_class' => get_class($exception),
                'phase' => $phase,
                'response_status' => isset($response) ? $response->status() : null,
                'response_is_json' => isset($response) ? is_array($response->json()) : null,
                'http_status' => $exception instanceof RequestException ? $exception->response->status() : null,
            ]);

            return response()->view('mobile-retry', [], 503)->header('Cache-Control', 'no-store');
        }
    }

    private function activate(Request $request, array $data)
    {
        $user = DeviceProfile::user($data);
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->forget(['mobile.catalog', 'mobile.downloaded_at']);
        $result = app(Synchronize::class)->run();

        return redirect()->route(isset($result['purged']) || isset($result['login']) ? 'mobile.start' : 'dashboard');
    }
}
