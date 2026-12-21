<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Equipment;
use App\Models\Intervention;
use App\Models\Photo;
use App\Models\Template;
use App\Services\EquipmentReview;
use App\Services\InterventionReservation;
use App\Services\MaintenanceFields;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DeviceChangesController extends Controller
{
    public function stage(Request $request)
    {
        $d = $request->validate(['uuid' => 'required|uuid', 'project_id' => 'required|integer',
            'photo' => 'required|image|mimes:jpg,jpeg,png,webp|max:8192']);
        $user = $request->user();
        abort_unless($user->role === 'tecnico' && $user->projects()->whereKey($d['project_id'])->exists(), 403);
        $key = ['uuid' => $d['uuid'], 'user_id' => $user->id, 'project_id' => $d['project_id']];
        if (Photo::where('mobile_uuid', $d['uuid'])->where('uploaded_by', $user->id)->exists()) {
            return response()->json(['uuid' => $d['uuid']]);
        }
        if (! DB::table('sync_uploads')->where($key)->exists()) {
            $path = $request->file('photo')->store('device-evidence', 'local');
            abort_unless($path, 500);
            if (! DB::table('sync_uploads')->insertOrIgnore($key + ['path' => $path, 'created_at' => now()])) {
                Storage::disk('local')->delete($path);
                abort_unless(DB::table('sync_uploads')->where($key)->exists(), 409);
            }
        }

        return response()->json(['uuid' => $d['uuid']]);
    }

    public function push(Request $request)
    {
        $user = $request->user();
        abort_unless($user->role === 'tecnico', 403);
        $rules = [
            'uuid' => 'required|uuid', 'project_id' => 'required|integer', 'template_id' => 'required|integer',
            'asset_id' => 'nullable|integer', 'intervention_id' => 'nullable|integer', 'version' => 'required|integer|min:0',
            'template_version' => 'required|string|size:64', 'technical' => 'nullable|array|max:100',
            'technical.*' => 'nullable|string|max:1000', 'type' => 'required|in:preventivo,correctivo',
            'date' => 'required|date_format:Y-m-d', 'review' => 'required|boolean',
            'activities' => 'present|array|list|max:200', 'activities.*.result' => 'required|in:pendiente,realizado,no_realizado,no_aplica',
            'activities.*.notes' => 'nullable|string|max:10000', 'activities.*.performed_on' => 'nullable|date_format:Y-m-d',
            'activities.*.photos' => 'present|array|list|max:10', 'activities.*.photos.*' => 'required|uuid|distinct',
        ] + MaintenanceFields::rules();
        foreach (MaintenanceFields::TEXT as $field) {
            $max = match ($field) {
                'location_text' => 500, 'agent', 'fiscal' => 255, default => 10000
            };
            $rules[$field] = "nullable|string|max:$max";
        }
        $d = $request->validate($rules);

        return DB::transaction(function () use ($user, $d) {
            $project = $user->projects()->lockForUpdate()->findOrFail($d['project_id']);
            $prior = DB::table('sync_operations')->where('uuid', $d['uuid'])->first();
            if ($prior) {
                abort_unless($prior->user_id === $user->id && $prior->project_id === $project->id, 409);

                return response()->json(json_decode($prior->receipt, true, flags: JSON_THROW_ON_ERROR));
            }
            $template = $project->templates()->findOrFail($d['template_id']);
            $uuids = collect($d['activities'])->pluck('photos')->flatten();
            $uploads = DB::table('sync_uploads')->where('user_id', $user->id)->where('project_id', $project->id)
                ->whereIn('uuid', $uuids)->lockForUpdate()->get()->keyBy('uuid');
            abort_unless($uploads->count() === $uuids->count() && $uploads->every(fn ($row) => Storage::disk('local')->exists($row->path)), 409);
            $asset = ! empty($d['asset_id']) ? $project->assets()->lockForUpdate()->findOrFail($d['asset_id']) : null;
            abort_if($asset && $asset->template_id !== $template->id, 422);
            if (! empty($d['intervention_id'])) {
                abort_unless($asset, 422);
                $i = $asset->interventions()->lockForUpdate()->findOrFail($d['intervention_id']);
                abort_unless($i->type === $d['type'], 422);
                $authorized = $i->created_by === $user->id || $i->reserved_by === $user->id;
                if (! $authorized) {
                    abort_unless(AuditLog::where('user_id', $user->id)->where('intervention_id', $i->id)
                        ->where('action', 'Reserva de edición')->where('details->version', $d['version'])->exists(), 403);
                }
                if ($i->version !== $d['version'] || ! in_array($i->status, ['borrador', 'observado'])
                    || $i->reserved_by !== $user->id || $i->reservation_device !== InterventionReservation::device()) {
                    $i->update(['has_conflict' => true]);
                    AuditLog::create(['user_id' => $user->id, 'intervention_id' => $i->id, 'action' => 'Conflicto – revisar']);

                    return $this->receipt($d, $i, [], true);
                }
                abort_unless($i->created_by === $user->id || $i->reserved_by === $user->id, 403);
                abort_unless($i->mobile_sync_complete, 409);
            } else {
                abort_unless(hash_equals($template->syncVersion(), $d['template_version']), 409, 'La plantilla cambió.');
                if (! $asset) {
                    [$technical, $identity] = $this->technical($template, $d['technical'] ?? []);
                    $choice = EquipmentReview::check($project, $d, $identity);
                    if ($choice === null) {
                        return response()->json(['uuid' => $d['uuid'], 'duplicate_pending' => true], 409);
                    }
                    if ($choice) {
                        $asset = $project->assets()->where('template_id', $template->id)->lockForUpdate()->findOrFail($choice);
                    }
                }
                if (! $asset) {
                    $identity['name'] = $template->name.' #'.$project->code.'-'.sprintf('%03d', $project->next_kardex);
                    $equipment = Equipment::create($identity);
                    $asset = $project->assets()->create(['template_id' => $template->id, 'equipment_id' => $equipment->id,
                        'technical_data' => $technical, 'number' => $project->next_kardex, 'next_intervention' => 1]);
                    $project->increment('next_kardex');
                }
                $i = $asset->interventions()->create(['created_by' => $user->id, 'number' => $asset->next_intervention,
                    'status' => 'borrador', 'type' => $d['type'], 'date' => $d['date'], 'version' => 0]);
                $asset->increment('next_intervention');
                foreach ($d['type'] === 'preventivo' ? $template->preventive : $template->corrective as $line) {
                    $parts = explode('|', $line, 2);
                    $i->activities()->create(['name' => trim($parts[0]), 'procedure' => trim($parts[1] ?? '')]);
                }
            }
            $activities = $i->activities()->orderBy('id')->get();
            abort_unless(count($d['activities']) === $activities->count(), 409);
            $photos = [];
            foreach ($activities as $index => $activity) {
                $entry = $d['activities'][$index];
                abort_if($activity->photos()->count() + count($entry['photos']) > 10, 422);
                $activity->fill(Arr::only($entry, ['result', 'notes', 'performed_on']));
                if ($activity->isDirty()) {
                    $activity->performed_by = $entry['result'] === 'pendiente' ? null : $user->id;
                    $activity->save();
                }
                foreach ($entry['photos'] as $uuid) {
                    $photo = $activity->photos()->create(['uploaded_by' => $user->id, 'path' => $uploads[$uuid]->path, 'mobile_uuid' => $uuid]);
                    $photos[$uuid] = $photo->id;
                }
            }
            $i->fill(Arr::only($d, [...MaintenanceFields::TEXT, 'date', 'measurements', 'parts']));
            if ($d['review']) {
                if ($message = $i->reviewValidationMessage()) {
                    throw ValidationException::withMessages(['review' => $message]);
                }
                $i->fill(['status' => 'revision', 'review_note' => null]);
            }
            $i->fill(['version' => $i->version + 1, 'reserved_by' => null, 'reservation_device' => null])->save();
            AuditLog::create(['user_id' => $user->id, 'intervention_id' => $i->id,
                'action' => $d['review'] ? 'Enviado a revisión desde el dispositivo' : 'Borrador sincronizado']);
            DB::table('equipment_reviews')->where('uuid', $d['uuid'])->where('user_id', $user->id)->delete();
            DB::table('sync_uploads')->whereIn('uuid', $uuids)->delete();

            return $this->receipt($d, $i, $photos, false);
        }, 3);
    }

    private function receipt(array $d, Intervention $i, array $photos, bool $conflict)
    {
        $receipt = ['uuid' => $d['uuid'], 'intervention_id' => $i->id, 'asset_id' => $i->project_equipment_id,
            'number' => $i->number, 'asset_number' => $i->asset->number, 'version' => $i->version,
            'photos' => $photos, 'conflict' => $conflict, 'status' => $i->status];
        DB::table('sync_operations')->insert(['uuid' => $d['uuid'], 'user_id' => auth()->id(), 'project_id' => $d['project_id'],
            'intervention_id' => $i->id, 'created_at' => now(), 'receipt' => json_encode($receipt, JSON_THROW_ON_ERROR),
            'payload' => $conflict ? json_encode($d, JSON_THROW_ON_ERROR) : null]);

        return response()->json($receipt);
    }

    private function technical(Template $template, array $values): array
    {
        $technical = $identity = [];
        foreach ($template->fields as $k => $field) {
            $value = $values[$k] ?? null;
            $column = Template::identityColumn($field['name']);
            validator(['value' => $value], ['value' => ['nullable', match ($field['type']) {
                'numero' => 'numeric', 'fecha' => 'date', 'lista' => Rule::in($field['options']), default => 'string',
            }, ...($column ? ['string', 'max:'.($column === 'serial' ? 200 : 100)] : [])]])->validate();
            $technical[$field['name']] = ['value' => $value, 'unit' => $field['unit'] ?? ''];
            if ($column && $column !== 'name') {
                $identity[$column] = $value;
            }
        }

        return [$technical, $identity];
    }

    public function updateTechnical(Request $request, Intervention $intervention)
    {
        $user = $request->user();
        abort_unless($user->role === 'tecnico' && $user->projects()->whereKey($intervention->asset->project_id)->exists(), 403);
        $data = $request->validate(['technical' => 'present|array', 'technical.*' => 'nullable|string|max:1000', 'version' => 'required|integer']);

        return DB::transaction(function () use ($intervention, $user, $data) {
            $asset = $intervention->asset()->lockForUpdate()->firstOrFail();
            $i = $asset->interventions()->lockForUpdate()->findOrFail($intervention->id);
            abort_unless($i->reserved_by === $user->id && $i->reservation_device === InterventionReservation::device() && $i->version === $data['version'] && in_array($i->status, ['borrador', 'observado']), 409);
            [$technical, $identity] = $this->technical($asset->template, $data['technical']);
            $asset->update(['technical_data' => array_replace($asset->technical_data, $technical)]);
            $asset->equipment->update($identity);
            $i->increment('version');

            return response()->json(['version' => $i->version]);
        });
    }
}
