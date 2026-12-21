<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    public function login(Request $r)
    {
        abort_if(config('mobile.enabled'), 403);
        $validator = Validator::make($r->only('email', 'password'), ['email' => 'required|email', 'password' => 'required|string']);
        if ($validator->fails() || ! Auth::attempt([...$validator->validated(), 'active' => true], remember: true)) {
            return back()->withErrors(['login' => 'Los datos de acceso no son correctos.'])->onlyInput('email');
        }
        $r->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    public function logout(Request $r)
    {
        if (config('mobile.enabled')) {
            if (\App\Models\Intervention::whereNotNull('pending_uuid')->exists()
                || \App\Models\MobileDraft::where('owner_id', auth()->id())->where('sync_status', '!=', 'synced')->exists()) {
                return back()->withErrors(['review' => 'Hay cambios pendientes. Sincroniza antes de cerrar sesión.']);
            }
            try {
                $logout = \App\Services\Device\DeviceProfile::server()->timeout(4)->post('logout');
                if ($logout->successful()) {
                    \App\Models\Intervention::where('reserved_by', auth()->id())->where('reservation_device', 'here')
                        ->whereNull('pending_uuid')->update(['reserved_by' => null, 'reservation_device' => null]);
                }
            } catch (\Throwable $e) {
                // Local sign-out also works when disconnected. Keep the owner's pending work.
            }
        }
        if (! config('mobile.enabled') && $r->user()?->role === 'tecnico') {
            \App\Services\InterventionReservation::finish($r->user());
        }
        $nativeState = $r->session()->get('native_app_state');
        $deviceOrigin = MobileAppController::deviceOrigin();
        if ($nativeState && $r->user()) {
            DB::table('mobile_tokens')->where('user_id', $r->user()->id)->where('app_state_hash', hash('sha256', $nativeState))->delete();
        }
        Auth::logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        if ($nativeState) {
            return response()->view('mobile-return', ['deviceUrl' => $deviceOrigin.'/mobile/signout?state='.urlencode($nativeState)])->header('Cache-Control', 'no-store');
        }

        return redirect()->route('login');
    }

    public function password(Request $r)
    {
        if (config('mobile.enabled')) {
            try {
                $response = \App\Services\Device\DeviceProfile::server()->post('password',
                    $r->only('current_password', 'password', 'password_confirmation'));
                if (! $response->successful() || ! $response->json('ok')) {
                    return back()->withErrors($response->json('errors') ?: ['current_password' => 'No se pudo confirmar el cambio en el servidor.']);
                }

                return back()->with('password_updated', 'Contraseña actualizada correctamente.');
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                return back()->withErrors(['current_password' => 'Requiere conexión']);
            }
        }
        $forced = $r->user()->must_change_password;
        $data = $r->validate(['current_password' => 'required|current_password', 'password' => ['required', Password::min(10)->letters()->numbers(), 'different:current_password'], 'password_confirmation' => 'required|same:password'], [
            'current_password.required' => 'Escribe tu contraseña actual.',
            'current_password.current_password' => 'La contraseña actual es incorrecta.',
            'password.required' => 'Escribe la nueva contraseña.',
            'password_confirmation.required' => 'Confirma la nueva contraseña.',
            'password_confirmation.same' => 'Las contraseñas no coinciden.',
            'password.min' => 'La nueva contraseña debe tener al menos 10 caracteres.',
            'password.password.letters' => 'La nueva contraseña debe contener al menos una letra.',
            'password.password.numbers' => 'La nueva contraseña debe contener al menos un número.',
            'password.different' => 'La nueva contraseña debe ser diferente de la actual.',
        ]);
        $r->user()->update(['password' => $data['password'], 'must_change_password' => false]);
        if ($r->routeIs('replica.password')) {
            return response()->json(['ok' => true]);
        }
        $r->session()->regenerate();
        if ($forced) {
            return redirect()->route($r->session()->get('native_unified') ? 'native.connect' : 'dashboard');
        }

        return redirect()->route('password.edit')->with('password_updated', 'Contraseña actualizada correctamente.');
    }
}
