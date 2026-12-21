<?php

namespace App\Services\Device;

use App\Models\Intervention;
use App\Models\Photo;
use App\Services\MaintenanceFields;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Outbox
{
    // Freeze attempts before the first network call. If an acknowledgement is
    // lost, replay precisely that operation even if the technician saved again.
    private function freeze(int $id): array
    {
        return DB::transaction(function () use ($id) {
            $i = Intervention::lockForUpdate()->findOrFail($id);
            $stored = DB::table('sync_operations')->where('intervention_id', $id)->whereNull('receipt')->first();
            if ($stored) {
                return json_decode($stored->payload, true, flags: JSON_THROW_ON_ERROR);
            }
            $asset = $i->asset;
            $template = $asset->template;
            $data = $i->only([...MaintenanceFields::TEXT, 'measurements', 'parts', 'type']) + [
                'uuid' => $i->pending_uuid, 'version' => $i->version, 'review' => (bool) $i->pending_review,
                'intervention_id' => $i->remote_id, 'asset_id' => $asset->remote_id, 'project_id' => $asset->project_id,
                'template_id' => $template->id, 'template_version' => $template->syncVersion(), 'date' => $i->date->toDateString(),
                'technical' => $asset->remote_id ? [] : array_map(fn ($field) => $asset->technical_data[$field['name']]['value'] ?? null, $template->fields),
                'activities' => [],
            ];
            foreach ($i->activities()->orderBy('id')->get() as $activity) {
                $photos = [];
                foreach ($activity->photos()->whereNull('remote_id')->get() as $photo) {
                    if (! $photo->mobile_uuid) {
                        $photo->update(['mobile_uuid' => (string) Str::uuid()]);
                    }
                    $photos[] = $photo->mobile_uuid;
                }
                $data['activities'][] = $activity->only('result', 'notes', 'performed_on') + ['photos' => $photos];
            }
            DB::table('sync_operations')->insert(['uuid' => $data['uuid'], 'user_id' => auth()->id(), 'project_id' => $asset->project_id,
                'intervention_id' => $id, 'created_at' => now(), 'payload' => json_encode($data, JSON_THROW_ON_ERROR)]);

            return $data;
        });
    }

    public function send(Intervention $record): bool
    {
        $data = $this->freeze($record->id);
        $uuids = collect($data['activities'])->pluck('photos')->flatten();
        // The server has verified all staged files before requesting a duplicate review.
        foreach ($record->duplicate_pending ? [] : $uuids as $uuid) {
            $photo = Photo::where('mobile_uuid', $uuid)->firstOrFail();
            $handle = Storage::disk('local')->readStream($photo->path);
            if (! $handle) {
                throw new \RuntimeException('Falta una foto pendiente.');
            }
            try {
                $answer = DeviceProfile::server()->attach('photo', $handle, basename($photo->path))
                    ->post('evidence', ['uuid' => $uuid, 'project_id' => $data['project_id']])->throw();
                if ($answer->json('uuid') !== $uuid) {
                    throw new \RuntimeException('Falta la confirmación de una foto.');
                }
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }
        }
        $response = DeviceProfile::server()->post('changes', $data);
        if ($response->status() === 409 && $response->json('duplicate_pending') === true && $response->json('uuid') === $data['uuid']) {
            $record->update(['duplicate_pending' => true]);

            return false;
        }
        if ($response->status() === 422 && $response->json('errors') && $record->fresh()?->pending_uuid !== $data['uuid']) {
            // Only an explicit validation rejection lets a newer correction
            // replace the frozen attempt. Never thaw on a timeout or a 5xx.
            DB::table('sync_operations')->where('uuid', $data['uuid'])->whereNull('receipt')->delete();
        }
        $r = $response->throw()->json();
        if (($r['uuid'] ?? null) !== $data['uuid'] || ! isset($r['version'], $r['intervention_id'], $r['asset_id'],
            $r['asset_number'], $r['number'], $r['status'], $r['conflict'], $r['photos'])
            || ! collect(['version', 'intervention_id', 'asset_id', 'asset_number', 'number'])->every(fn ($key) => is_int($r[$key]) && $r[$key] > 0)
            || ! is_bool($r['conflict']) || ! is_array($r['photos'])
            || ! in_array($r['status'], ['borrador', 'observado', 'revision', 'finalizado'], true)
            || ($r['conflict'] && ! $data['intervention_id'])
            || (! $r['conflict'] && (($data['review'] && $r['status'] !== 'revision')
                || $r['version'] <= ($data['intervention_id'] ? $data['version'] : 0)
                || ! $uuids->every(fn ($uuid) => is_int($r['photos'][$uuid] ?? null) && $r['photos'][$uuid] > 0)))
            || ($data['intervention_id'] && $data['intervention_id'] !== $r['intervention_id'])
            || ($data['asset_id'] && $data['asset_id'] !== $r['asset_id'])) {
            throw new \RuntimeException('Confirmación de Kardex incompleta.');
        }
        DB::transaction(function () use ($record, $r, $uuids) {
            $i = Intervention::lockForUpdate()->findOrFail($record->id);
            $same = $i->pending_uuid === $r['uuid'];
            $i->duplicate_pending = false;
            $asset = $i->asset;
            $existing = $asset->project->assets()->where('remote_id', $r['asset_id'])->whereKeyNot($asset->id)->first();
            if ($existing) {
                abort_if($asset->remote_id || $existing->template_id !== $asset->template_id, 409);
                foreach ($asset->interventions()->orderBy('id')->get() as $child) {
                    $child->update(['project_equipment_id' => $existing->id, 'number' => $existing->next_intervention]);
                    $existing->increment('next_intervention');
                }
                $i->refresh();
                $i->duplicate_pending = false;
                $asset->delete();
                $asset->equipment->delete();
            } else {
                $asset->update(['remote_id' => $r['asset_id'], 'number' => $r['asset_number']]);
            }
            $i->fill(['remote_id' => $r['intervention_id'], 'number' => $r['number']]);
            if (! $r['conflict']) {
                foreach ($uuids as $uuid) {
                    Photo::where('mobile_uuid', $uuid)->update(['remote_id' => $r['photos'][$uuid], 'synced_at' => now()]);
                }
                $i->fill(['version' => $r['version'], 'reserved_by' => null, 'reservation_device' => null, 'status' => $r['status']]);
            } elseif ($same) {
                foreach (Photo::whereIn('mobile_uuid', $uuids)->get() as $photo) {
                    $photo->delete();
                    DB::afterCommit(fn () => DevicePhotos::remove($photo));
                }
                $i->has_conflict = true;
            }
            if ($same) {
                $i->fill(['pending_uuid' => null, 'pending_review' => false]);
            }
            $i->save();
            DB::table('sync_operations')->where('intervention_id', $i->id)->whereNull('payload')->delete();
            DB::table('sync_operations')->where('uuid', $r['uuid'])->update(['payload' => null,
                'receipt' => json_encode($r, JSON_THROW_ON_ERROR)]);
            DB::table('device_state')->where('user_id', auth()->id())->update(['digest' => null]);
        });

        return true;
    }
}
