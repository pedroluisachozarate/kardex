<?php

namespace App\Services\Device;

use App\Models\Intervention;
use App\Services\InterventionReservation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordAccess
{
    public static function open(Intervention $record): bool
    {
        $user = auth()->user();
        $draft = in_array($record->status, ['borrador', 'observado']) && $user->role === 'tecnico';
        if (! config('mobile.enabled')) {
            if ($draft) {
                $record = InterventionReservation::acquire($record, $user);
            }

            return DeviceProfile::canEdit($record) && $record->mobile_sync_complete;
        }
        if ($draft && $record->remote_id && ! $record->pending_uuid && ! DeviceProfile::state()['online']
            && ! DeviceProfile::canEdit($record) && (! $record->reserved_by || $record->reserved_by === $user->id)) {
            // An explicit open can arrive before the reconnect event.
            $state = app(Synchronize::class)->run();
            if (empty($state['online']) || ! $record->fresh()) {
                return false;
            }
            $record->refresh();
            $draft = in_array($record->status, ['borrador', 'observado']);
        }
        if ($record->remote_id && DeviceProfile::state()['online']) {
            try {
                if ($draft && ! $record->pending_uuid) {
                    $result = DeviceProfile::server()->timeout(6)->post('records/'.$record->remote_id.'/reserve')->throw()->json();
                    if (! is_array($result) || ! array_key_exists('reserved_by', $result) || ! is_int($result['version'] ?? null)) {
                        logger()->warning('device_invalid_reservation', ['record' => $record->id]);

                        return false;
                    }
                    if ($result['editor'] ?? null) {
                        DeviceProfile::user($result['editor']);
                    }
                    $record->update(['reserved_by' => $result['reserved_by'],
                        'reservation_device' => ($result['reserved_here'] ?? false) && $result['version'] === $record->version ? 'here' : null]);
                    if ($result['version'] !== $record->version) {
                        app(Synchronize::class)->run();
                        if (! $record->fresh() || $record->refresh()->version !== $result['version']) {
                            return false;
                        }
                    }
                }
                DevicePhotos::cache($record);
            } catch (ConnectionException $e) {
                DB::table('device_state')->where('user_id', $user->id)->update(['online' => false]);
            } catch (RequestException $e) {
                if (in_array($e->response->status(), [401, 403, 404])) {
                    return false;
                }
            } catch (\RuntimeException $e) {
                logger()->warning('device_open_pending', ['exception' => get_class($e)]);

                return false;
            }
        }

        return DeviceProfile::canEdit($record) && $record->mobile_sync_complete;
    }

    public static function finish(Intervention $record, int $version): void
    {
        if ($record->reserved_by !== auth()->id() || $record->version !== $version || $record->pending_uuid || $record->pending_review) {
            return;
        }
        if (! config('mobile.enabled')) {
            InterventionReservation::finish(auth()->user(), $record, $version);

            return;
        }
        if (! $record->remote_id || $record->reservation_device !== 'here' || ! DeviceProfile::state()['online']) {
            return;
        }
        try {
            $reply = DeviceProfile::server()->timeout(4)->post('records/'.$record->remote_id.'/finish', ['version' => $version]);
            if ($reply->successful() && $reply->json('released') === true) {
                Intervention::whereKey($record->id)->whereNull('pending_uuid')->where('version', $version)
                    ->where('reservation_device', 'here')->update(['reserved_by' => null, 'reservation_device' => null]);
            }
        } catch (HttpClientException $e) {
            // Keep the local reservation until the next confirmed snapshot.
        }
    }

    public static function technical(Intervention $i, array $values): void
    {
        if (DeviceProfile::provisionalTechnical($i)) {
            return;
        }
        if (! $i->asset->remote_id || ! $i->remote_id || $i->pending_uuid || ! DeviceProfile::state()['online']) {
            throw ValidationException::withMessages(['technical' => 'Editar la ficha técnica requiere conexión y un Kardex sincronizado.']);
        }
        try {
            if ($i->reserved_by !== auth()->id()) {
                $reservation = DeviceProfile::server()->post('records/'.$i->remote_id.'/reserve')->throw()->json();
                if (($reservation['reserved_by'] ?? null) !== auth()->id() || ($reservation['version'] ?? null) !== $i->version) {
                    throw ValidationException::withMessages(['technical' => 'La intervención cambió. Vuelve a abrirla para editar la ficha.']);
                }
            }
            $response = DeviceProfile::server()->post('records/'.$i->remote_id.'/technical', [
                'technical' => $values, 'version' => $i->version,
            ])->throw();
            $i->update(['version' => $response->json('version')]);
        } catch (HttpClientException $e) {
            throw ValidationException::withMessages(['technical' => 'No se confirmó la ficha. Comprueba la conexión y abre de nuevo el Kardex.']);
        }
    }
}
