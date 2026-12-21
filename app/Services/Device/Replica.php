<?php

namespace App\Services\Device;

use App\Models\AuditLog;
use App\Models\Equipment;
use App\Models\Intervention;
use App\Models\MobileDraft;
use App\Models\Photo;
use App\Models\Project;
use App\Models\ProjectEquipment;
use App\Models\Template;
use App\Models\User;
use App\Services\MaintenanceFields;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class Replica
{
    // Server ids identify shared catalog entries. Mutable records keep a stable
    // device id so a confirmation never breaks links or an open Livewire form.
    public function apply(array $snapshot): void
    {
        DB::transaction(function () use ($snapshot) {
            foreach ($snapshot['users'] as $person) {
                DeviceProfile::user($person);
            }
            $recordMap = [];
            foreach ($snapshot['projects'] as $row) {
                DB::table('clients')->updateOrInsert(['id' => $row['client']['id']], ['name' => $row['client']['name']]);
                $id = $row['id'];
                $values = Arr::only($row, ['name', 'description', 'code']) + ['client_id' => $row['client']['id']];
                if (! Project::whereKey($id)->exists()) {
                    $values += ['next_kardex' => 1000000000, 'created_at' => now()];
                }
                DB::table('projects')->updateOrInsert(['id' => $id], $values);
                DB::table('project_user')->insertOrIgnore(['project_id' => $id, 'user_id' => auth()->id()]);
                foreach ($row['templates'] as $template) {
                    Template::updateOrCreate(['id' => $template['id']], $template + ['project_id' => $id]);
                }
                $project = Project::findOrFail($id);
                foreach ($row['assets'] as $data) {
                    $asset = $project->assets()->firstOrNew(['remote_id' => $data['id']]);
                    $equipment = $asset->exists ? $asset->equipment : new Equipment;
                    $equipment->fill($data['equipment'])->save();
                    if (! $asset->exists) {
                        $asset->next_intervention = 1000000000;
                    }
                    $asset->fill(Arr::only($data, ['number', 'template_id', 'technical_data']) + ['equipment_id' => $equipment->id])->save();
                    foreach ($data['interventions'] as $record) {
                        $i = $asset->interventions()->firstOrNew(['remote_id' => $record['id']]);
                        if (! $i->pending_uuid) {
                            $this->importRecord($i, $record);
                        }
                        $recordMap[$record['id']] = $i->id;
                    }
                    foreach ($asset->interventions()->whereNotNull('remote_id')->whereNull('pending_uuid')
                        ->whereNotIn('remote_id', array_column($data['interventions'], 'id'))->get() as $i) {
                        $this->removeRecord($i);
                    }
                }
                foreach ($project->assets()->whereNotNull('remote_id')->whereNotIn('remote_id', array_column($row['assets'], 'id'))->get() as $asset) {
                    if (! $asset->interventions()->whereNotNull('pending_uuid')->exists()) {
                        $this->removeAsset($asset);
                    }
                }
                $project->templates()->whereNotIn('id', array_column($row['templates'], 'id'))
                    ->whereNotIn('id', ProjectEquipment::select('template_id'))->delete();
            }
            DB::table('sync_operations')->whereNotNull('receipt')->whereNotNull('payload')->delete();
            DB::table('equipment_reviews')->delete();
            foreach ($snapshot['reviews'] ?? [] as $review) {
                DB::table('equipment_reviews')->insert($review);
            }
            foreach ($snapshot['conflicts'] ?? [] as $conflict) {
                $conflict['intervention_id'] = $recordMap[$conflict['intervention_id']];
                DB::table('sync_operations')->insert($conflict);
            }
            AuditLog::whereNotNull('intervention_id')->delete();
            foreach ($snapshot['history'] as $entry) {
                if ($local = $recordMap[$entry['intervention_id']] ?? null) {
                    AuditLog::create(['intervention_id' => $local, 'user_id' => $entry['user_id'], 'action' => $entry['action'],
                        'details' => ['note' => $entry['note']], 'created_at' => $entry['created_at']]);
                }
            }
            DB::table('device_state')->where('user_id', auth()->id())->update(['digest' => $snapshot['digest']]);
        });
    }

    private function importRecord(Intervention $i, array $record): void
    {
        $i->reservation_device = ($record['reserved_here'] ?? false) ? 'here' : null;
        $i->fill(Arr::only($record, ['number', 'version', 'reserved_by', 'has_conflict', 'status', 'created_by', 'date',
            'type', 'snapshot', 'finalized_at', 'mobile_sync_complete', 'review_note', 'measurements', 'parts',
            ...MaintenanceFields::TEXT]))->save();
        $lines = $i->activities()->orderBy('id')->get();
        $snapshot = $i->snapshot;
        foreach ($record['activities'] as $index => $entry) {
            $line = $lines->get($index) ?? $i->activities()->make();
            $line->fill(Arr::only($entry, ['name', 'result', 'notes', 'procedure', 'performed_by', 'performed_on']))->save();
            $photos = [];
            foreach ($entry['photos'] as $image) {
                $photo = $line->photos()->firstOrNew(['remote_id' => $image['id']]);
                if (! $photo->exists) {
                    $photo->path = 'replica/'.auth()->id().'/'.$image['id'].'.img';
                    $photo->synced_at = $image['created_at'] ?? now();
                    $photo->optimized_at = now();
                }
                $photo->fill(Arr::only($image, ['uploaded_by', 'description', 'stage']))->saveQuietly();
                $photos[] = $photo->toArray();
            }
            if (isset($snapshot['activities'][$index])) {
                $snapshot['activities'][$index]['photos'] = $photos;
            }
        }
        if ($snapshot) {
            $i->update(['snapshot' => $snapshot]);
        }
    }

    public function revoke(array $assigned, bool $disabled): array
    {
        $removed = Project::whereNotIn('id', $assigned)->get();
        $owner = auth()->id();
        DB::transaction(function () use ($removed, $owner, $disabled, $assigned) {
            foreach ($removed as $project) {
                foreach ($project->assets as $asset) {
                    $this->removeAsset($asset);
                }
                $project->users()->detach();
                $project->templates()->delete();
                $project->delete();
            }
            DB::table('sync_operations')->whereNotIn('project_id', $assigned)->delete();
            DevicePhotos::forgetTemporary($assigned);
            DB::table('clients')->whereNotIn('id', Project::select('client_id'))->delete();
            if ($disabled) {
                DB::table('device_state')->delete();
                AuditLog::query()->delete();
                User::query()->delete();
            } elseif ($removed->isNotEmpty()) {
                AuditLog::whereNull('intervention_id')->delete();
                User::whereKeyNot($owner)->whereNotIn('id', Intervention::select('created_by'))
                    ->whereNotIn('id', Intervention::whereNotNull('reserved_by')->select('reserved_by'))
                    ->whereNotIn('id', DB::table('activities')->whereNotNull('performed_by')->select('performed_by'))
                    ->whereNotIn('id', Photo::select('uploaded_by'))->whereNotIn('id', AuditLog::select('user_id'))->delete();
            }
        });
        foreach (MobileDraft::where('owner_id', $owner)->get() as $draft) {
            if ($disabled || ! in_array($draft->payload['project_id'] ?? null, $assigned)) {
                Storage::disk('local')->delete(array_column($draft->photos, 'path'));
                $draft->delete();
            }
        }

        return $removed->modelKeys();
    }

    private function removeAsset(ProjectEquipment $asset): void
    {
        foreach ($asset->interventions as $record) {
            $this->removeRecord($record);
        }
        $asset->delete();
        Equipment::whereKey($asset->equipment_id)->delete();
    }

    private function removeRecord(Intervention $record): void
    {
        foreach ($record->activities as $activity) {
            foreach ($activity->photos as $photo) {
                DB::afterCommit(fn () => DevicePhotos::remove($photo));
            }
            $activity->photos()->delete();
            $activity->delete();
        }
        AuditLog::where('intervention_id', $record->id)->delete();
        $record->delete();
    }
}
