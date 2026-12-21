<?php

namespace App\Http\Controllers;

use App\Models\Intervention;
use App\Services\Device\DevicePhotos;
use App\Services\Device\DeviceProfile;
use App\Services\Device\Synchronize;
use App\Services\InterventionReservation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DeviceController extends Controller
{
    public function sync(Synchronize $sync)
    {
        abort_unless(config('mobile.enabled'), 404);

        return response()->json($sync->run());
    }

    public function clean()
    {
        abort_unless(config('mobile.enabled'), 404);

        return response()->json(['count' => DevicePhotos::clean()]);
    }

    public function unlock(Request $request, Intervention $intervention)
    {
        $user = $request->user();
        abort_unless($user->role === 'supervisor' && $user->projects()->whereKey($intervention->asset->project_id)->exists(), 403);
        if (config('mobile.enabled')) {
            return $this->action($intervention, 'unlock');
        }
        InterventionReservation::release($intervention, $user);

        return back()->with('success', 'Reserva liberada.');
    }

    public function action(Intervention $record, string $action, array $data = [])
    {
        abort_unless(auth()->user()->role === 'supervisor' && $record->remote_id, 403);
        try {
            $response = DeviceProfile::server()->post('records/'.$record->remote_id.'/'.$action, $data);
            if (! $response->successful() || ! $response->json('ok')) {
                return back()->withErrors(['review' => $response->json('message') ?: 'No se confirmó la operación.']);
            }
            app(Synchronize::class)->run();

            return back()->with('success', 'Cambios confirmados por el servidor.');
        } catch (ConnectionException $e) {
            return back()->withErrors(['review' => 'Requiere conexión']);
        }
    }

    public function conflictPhoto(Request $request, Intervention $intervention, string $uuid)
    {
        $user = $request->user();
        abort_unless($user->role === 'supervisor' && $user->projects()->whereKey($intervention->asset->project_id)->exists(), 403);
        abort_unless(Str::isUuid($uuid), 404);
        if (config('mobile.enabled')) {
            $response = DeviceProfile::server()->get('records/'.$intervention->remote_id.'/conflicts/'.$uuid)->throw();

            return response($response->body())->header('Content-Type', $response->header('Content-Type'));
        }
        $matches = DB::table('sync_operations')->where('intervention_id', $intervention->id)->whereNotNull('payload')
            ->pluck('payload')->contains(fn ($payload) => collect(json_decode($payload, true)['activities'])->pluck('photos')->flatten()->contains($uuid));
        abort_unless($matches, 404);
        $path = DB::table('sync_uploads')->where('uuid', $uuid)->where('project_id', $intervention->asset->project_id)->value('path');
        abort_unless($path, 404);

        return response()->file(Storage::disk('local')->path($path), ['Cache-Control' => 'private, no-store']);
    }
}
