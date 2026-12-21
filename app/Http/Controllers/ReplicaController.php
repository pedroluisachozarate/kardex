<?php

namespace App\Http\Controllers;

use App\Livewire\ProjectWorkspace;
use App\Models\AuditLog;
use App\Models\Intervention;
use App\Models\Photo;
use App\Models\Project;
use App\Models\User;
use App\Services\InterventionReservation;
use App\Services\OptimizedPhoto;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class ReplicaController extends Controller
{
    // A revoked account may only receive an authenticated purge instruction.
    public function pull(Request $request)
    {
        $data = $request->validate(['pending' => 'present|array', 'pending.*.uuid' => 'required|uuid',
            'pending.*.project_id' => 'required|integer', 'digest' => 'nullable|string|size:64']);
        $user = $request->user();
        $disabled = ! $user->active || $user->role === 'admin';
        $assigned = $disabled ? collect() : $user->projects()->pluck('projects.id');
        $discarded = [];
        foreach ($data['pending'] as $item) {
            if ($assigned->contains($item['project_id'])) {
                continue;
            }
            DB::transaction(function () use ($item, $user, $disabled) {
                DB::table('equipment_reviews')->where('user_id', $user->id)->where('project_id', $item['project_id'])->delete();
                if (DB::table('sync_discards')->insertOrIgnore(['uuid' => $item['uuid'], 'user_id' => $user->id,
                    'project_id' => $item['project_id'], 'created_at' => now()])) {
                    AuditLog::create(['user_id' => $user->id, 'action' => 'Cambio local descartado',
                        'details' => $item + ['reason' => $disabled ? 'Cuenta sin acceso' : 'Proyecto desasignado']]);
                } else {
                    abort_unless(DB::table('sync_discards')->where('uuid', $item['uuid'])->where('user_id', $user->id)
                        ->where('project_id', $item['project_id'])->exists(), 409);
                }
            });
            $discarded[] = $item['uuid'];
        }
        if ($disabled) {
            return response()->json(['purge' => true, 'user_id' => $user->id, 'discarded' => $discarded], 403);
        }
        abort_if($user->must_change_password || $request->attributes->get('expired_token'), 401);
        DB::table('mobile_tokens')->where('id', $request->attributes->get('mobile_token_id'))
            ->where('expires_at', '<', now()->addDays(15))->update(['expires_at' => now()->addDays(30)]);
        $projects = Project::whereKey($assigned)->with(['client', 'templates', 'assets.equipment',
            'assets.interventions.activities.photos', 'assets.interventions.editor'])->get();
        $ids = collect([$user->id]);
        $records = collect();
        $projects = $projects->map(function ($project) use ($ids, $records) {
            $assets = $project->assets->map(function ($asset) use ($ids, $records) {
                $interventions = $asset->interventions->map(function ($i) use ($ids, $records) {
                    $ids->push($i->created_by, $i->reserved_by);
                    $records->push($i->id);
                    $activities = $i->activities->sortBy('id')->values()->map(function ($activity) use ($ids) {
                        $ids->push($activity->performed_by);
                        $photos = $activity->photos->map(function ($photo) use ($ids) {
                            $ids->push($photo->uploaded_by);

                            return $photo->only('id', 'description', 'stage', 'uploaded_by', 'created_at');
                        });

                        return $activity->attributesToArray() + ['photos' => $photos];
                    });
                    $record = Arr::except($i->attributesToArray(), ['reservation_device', 'duplicate_pending', 'mobile_uuid', 'pending_uuid', 'pending_review', 'remote_id', 'opened_online_at']);
                    $record['reserved_here'] = $i->reserved_by === auth()->id() && $i->reservation_device !== null
                        && $i->reservation_device === InterventionReservation::device();
                    $record['date'] = $i->date->toDateString();
                    // Never send server storage paths, even for a finalized snapshot.
                    if (isset($record['snapshot']['activities'])) {
                        foreach ($record['snapshot']['activities'] as &$line) {
                            unset($line['photos'], $line['performer']);
                        }
                    }

                    return $record + ['activities' => $activities];
                });

                return $asset->only('id', 'number', 'template_id', 'technical_data') + [
                    'equipment' => $asset->equipment->only('name', 'brand', 'model', 'code', 'serial'),
                    'interventions' => $interventions];
            });

            return $project->only('id', 'name', 'code', 'description') + [
                'client' => $project->client->only('id', 'name'),
                'templates' => $project->templates->map(fn ($t) => $t->only('id', 'name', 'fields', 'preventive', 'corrective')),
                'assets' => $assets];
        });
        $history = AuditLog::whereIn('intervention_id', $records)->orderBy('id')->get()->map(function ($log) use ($ids) {
            $ids->push($log->user_id);

            return $log->only('user_id', 'intervention_id', 'action', 'created_at') + ['note' => $log->details['note'] ?? null];
        });
        $conflicts = $user->role === 'supervisor' ? DB::table('sync_operations')->whereIn('intervention_id', $records)
            ->whereNotNull('payload')->get()->all() : [];
        $reviews = $user->role === 'supervisor' ? DB::table('equipment_reviews')->whereIn('project_id', $assigned)
            ->whereNull('reviewed_by')->get()->all() : [];
        $users = User::whereKey($ids->merge(array_column($reviews, 'user_id'))->filter()->unique()->values())->get(['id', 'name', 'role']);
        $body = compact('projects', 'users', 'history', 'conflicts', 'reviews');
        $digest = hash('sha256', json_encode($body, JSON_THROW_ON_ERROR));

        return response()->json(['user_id' => $user->id, 'assigned' => $assigned, 'digest' => $digest, 'discarded' => $discarded]
            + ($digest === ($data['digest'] ?? null) ? [] : $body))->header('Cache-Control', 'no-store');
    }

    public function delete(Request $request, Intervention $intervention)
    {
        abort_unless($request->user()->role === 'supervisor', 403);
        $workspace = app(ProjectWorkspace::class);
        $workspace->projectId = $intervention->asset->project_id;
        $workspace->deleteMaintenance($intervention->id);

        return response()->json(['ok' => true]);
    }

    public function reserve(Request $request, Intervention $intervention)
    {
        $record = InterventionReservation::acquire($intervention, $request->user());

        return response()->json($record->only('id', 'reserved_by', 'status', 'version')
            + ['reserved_here' => $record->reserved_by === $request->user()->id && $record->reservation_device !== null
                && $record->reservation_device === InterventionReservation::device(), 'editor' => $record->editor?->only('id', 'name', 'role')]);
    }

    public function finish(Request $request, Intervention $intervention)
    {
        $user = $request->user();
        abort_unless($user->role === 'tecnico' && $user->projects()->whereKey($intervention->asset->project_id)->exists(), 403);
        $data = $request->validate(['version' => 'required|integer|min:0']);

        return response()->json(['released' => InterventionReservation::finish($user, $intervention, $data['version'])]);
    }

    public function unlock(Request $request, Intervention $intervention)
    {
        InterventionReservation::release($intervention, $request->user());

        return $request->expectsJson() ? response()->json(['ok' => true]) : back()->with('success', 'Reserva liberada.');
    }

    public function photo(Request $request, Photo $photo)
    {
        abort_unless($photo->activity->intervention->asset->project->users()->whereKey($request->user()->id)->exists(), 403);

        $path = app(OptimizedPhoto::class)->path($photo);
        if ($request->header('X-Kardex-Image') === 'jpeg') {
            $jpeg = \App\Services\KardexPdf::jpeg(file_get_contents($path));
            abort_if(! $jpeg, 422, 'No se pudo preparar la fotografía.');

            return response($jpeg, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store']);
        }

        return response()->file($path, ['Cache-Control' => 'private, no-store']);
    }
}
