<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Intervention;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class InterventionReservation
{
    public static function acquire(Intervention $record, User $user): Intervention
    {
        abort_unless($user->role === 'tecnico' && $user->active && ! $user->must_change_password, 403);

        return DB::transaction(function () use ($record, $user) {
            $i = Intervention::lockForUpdate()->findOrFail($record->id);
            abort_unless($i->asset->project->users()->whereKey($user->id)->exists(), 403);
            if (in_array($i->status, ['borrador', 'observado']) && ! $i->reserved_by && $i->mobile_sync_complete) {
                $i->update(['reserved_by' => $user->id]);
                AuditLog::create(['user_id' => $user->id, 'intervention_id' => $i->id,
                    'action' => 'Reserva de edición', 'details' => ['version' => $i->version]]);
            }

            return $i;
        });
    }

    public static function release(Intervention $record, User $user): void
    {
        abort_unless($user->role === 'supervisor' && $user->active && $record->asset->project->users()->whereKey($user->id)->exists(), 403);
        DB::transaction(function () use ($record, $user) {
            $i = Intervention::lockForUpdate()->findOrFail($record->id);
            if ($i->reserved_by) {
                AuditLog::create(['user_id' => $user->id, 'intervention_id' => $i->id,
                    'action' => 'Reserva liberada', 'details' => ['editor' => $i->reserved_by]]);
                $i->update(['reserved_by' => null, 'version' => $i->version + 1]);
            }
        });
    }
}
