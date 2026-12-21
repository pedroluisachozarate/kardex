<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Support\Facades\DB;

class EquipmentReview
{
    // Called inside the project lock. A decision only applies to the frozen operation.
    public static function check(Project $project, array $data, array $identity): ?int
    {
        $normalize = fn ($value) => mb_strtoupper(preg_replace('/\s+/u', '', (string) $value));
        $serial = $normalize($identity['serial'] ?? null);
        $code = $normalize($identity['code'] ?? null);
        if ($serial === '' && $code === '') {
            return 0;
        }
        $review = DB::table('equipment_reviews')->where('uuid', $data['uuid'])->lockForUpdate()->first();
        if ($review) {
            abort_unless($review->project_id === $project->id && $review->user_id === auth()->id()
                && $review->template_id === (int) $data['template_id'] && $review->serial === ($serial !== '' ? $serial : null)
                && $review->code === ($code !== '' ? $code : null), 409);

            return $review->reviewed_by ? (int) $review->selected_asset : null;
        }
        $matches = $project->assets()->where('template_id', $data['template_id'])->with('equipment')->get()
            ->filter(function ($asset) use ($normalize, $serial, $code) {
                $other = $asset->identity_data;

                return ($serial !== '' && $serial === $normalize($other['serial'] ?? null))
                    || ($code !== '' && $code === $normalize($other['code'] ?? null));
            })->map(fn ($asset) => ['id' => $asset->id, 'name' => $asset->kardex_code,
                'serial' => $asset->identity_data['serial'] ?? null, 'code' => $asset->identity_data['code'] ?? null])->values();
        if ($matches->isEmpty()) {
            return 0;
        }
        DB::table('equipment_reviews')->insert(['uuid' => $data['uuid'], 'project_id' => $project->id,
            'user_id' => auth()->id(), 'template_id' => $data['template_id'], 'serial' => $serial !== '' ? $serial : null,
            'code' => $code !== '' ? $code : null, 'candidates' => $matches->toJson(), 'created_at' => now()]);

        return null;
    }
}
