<?php

namespace App\Http\Controllers;

use App\Models\Intervention;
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

        $result = $sync->run();
        if (! isset($result['busy']) && auth()->check() && ($id = request()->integer('editing'))) {
            $record = Intervention::whereHas('asset.project.users', fn ($q) => $q->where('users.id', auth()->id()))->find($id);
            $result['editor'] = ['id' => $id, 'writable' => $record && DeviceProfile::canEdit($record),
                'provisional' => $record && DeviceProfile::provisionalTechnical($record)];
        }

        return response()->json($result);
    }

    public function review(Request $request, string $uuid)
    {
        $user = $request->user();
        abort_unless($user->role === 'supervisor', 403);
        $data = $request->validate(['asset' => 'required|integer|min:0']);
        if (config('mobile.enabled')) {
            try {
                $reply = DeviceProfile::server()->post('reviews/'.$uuid, $data);
                if (! $reply->successful() || ! $reply->json('ok')) {
                    return back()->withErrors(['review' => 'Actualiza el proyecto antes de decidir.']);
                }
                app(Synchronize::class)->run();

                return back()->with('success', 'Decisión guardada. Se aplicará cuando sincronice el técnico.');
            } catch (ConnectionException $e) {
                return back()->withErrors(['review' => 'Requiere conexión']);
            }
        }
        DB::transaction(function () use ($user, $uuid, $data) {
            $row = DB::table('equipment_reviews')->where('uuid', $uuid)->whereNull('reviewed_by')->lockForUpdate()->first();
            abort_unless($row, 409);
            $project = $user->projects()->findOrFail($row->project_id);
            $asset = (int) $data['asset'];
            if ($asset) {
                abort_unless(in_array($asset, array_column(json_decode($row->candidates, true), 'id'), true), 422);
                $project->assets()->where('template_id', $row->template_id)->findOrFail($asset);
            }
            DB::table('equipment_reviews')->where('uuid', $uuid)->update(['selected_asset' => $asset, 'reviewed_by' => $user->id]);
            \App\Models\AuditLog::create(['user_id' => $user->id, 'action' => 'Revisión de equipo duplicado',
                'details' => ['uuid' => $uuid, 'project_id' => $project->id, 'asset' => $asset]]);
        });

        return $request->expectsJson() || $request->is('api/*') ? response()->json(['ok' => true])
            : back()->with('success', 'Decisión guardada. Se aplicará cuando sincronice el técnico.');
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
