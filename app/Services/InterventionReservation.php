<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Intervention;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class InterventionReservation
{
    public static function device(): ?string
    {
        if (! request()->attributes->has('mobile_token_id')) {
            return null;
        }
        $id = request()->header('X-Kardex-Device');

        return hash('sha256', \Illuminate\Support\Str::isUuid($id) ? $id : 'session:'.request()->attributes->get('mobile_token_id'));
    }

    public static function acquire(Intervention $record, User $user): Intervention
    {
        abort_unless($user->role === 'tecnico' && $user->active && ! $user->must_change_password, 403);

        return DB::transaction(function () use ($record, $user) {
            $i = Intervention::lockForUpdate()->findOrFail($record->id);
            abort_unless($i->asset->project->users()->whereKey($user->id)->exists(), 403);
            $device = self::device();
            $transfer = $i->reserved_by === $user->id && $i->reservation_device !== $device;
            if (in_array($i->status, ['borrador', 'observado']) && (! $i->reserved_by || $transfer) && $i->mobile_sync_complete) {
                // A handover invalidates the previous offline copy, even on a later round trip.
                $i->update(['reserved_by' => $user->id, 'reservation_device' => $device,
                    'version' => $i->version + (int) $transfer]);
                AuditLog::create(['user_id' => $user->id, 'intervention_id' => $i->id,
                    'action' => 'Reserva de edición', 'details' => ['version' => $i->version]]);
            }

            return $i;
        });
    }

    public static function finish(User $user, ?Intervention $record = null, ?int $version = null): bool
    {
        return DB::transaction(function () use ($user, $record, $version) {
            $query = Intervention::where('reserved_by', $user->id)->where('reservation_device', self::device())
                ->whereIn('status', ['borrador', 'observado']);
            if ($record) {
                $query->whereKey($record->id)->where('version', $version);
            }
            $rows = $query->orderBy('id')->lockForUpdate()->get();
            foreach ($rows as $i) {
                $i->update(['reserved_by' => null, 'reservation_device' => null, 'version' => $i->version + 1]);
                AuditLog::create(['user_id' => $user->id, 'intervention_id' => $i->id,
                    'action' => 'Reserva liberada', 'details' => ['editor' => $user->id]]);
            }

            return $rows->isNotEmpty();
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
                $i->update(['reserved_by' => null, 'reservation_device' => null, 'version' => $i->version + 1]);
            }
        });
    }
}
