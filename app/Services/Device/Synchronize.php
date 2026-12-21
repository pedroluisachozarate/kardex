<?php

namespace App\Services\Device;

use App\Models\Intervention;
use App\Models\MobileDraft;
use App\Models\Project;
use App\Services\SyncMobileDraft;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class Synchronize
{
    public function __construct(private Replica $replica, private Outbox $outbox) {}

    private function pending()
    {
        $queue = Intervention::whereNotNull('pending_uuid')->with('asset')->get()
            ->map(fn ($i) => ['uuid' => $i->pending_uuid, 'project_id' => $i->asset->project_id]);

        return $queue->concat($this->legacy()->get()->map(fn ($d) => ['uuid' => $d->id, 'project_id' => $d->payload['project_id']]))->values();
    }

    private function legacy()
    {
        return MobileDraft::where('owner_id', auth()->id())->where('sync_status', '!=', 'synced');
    }

    public function run(): array
    {
        $owner = auth()->id();
        $lock = Cache::lock('device-sync-'.$owner, 300);
        if (! $lock->get()) {
            return ['busy' => true];
        }
        $result = ['removed' => [], 'changed' => false];
        try {
            $pending = $this->pending();
            $digest = DB::table('device_state')->where('user_id', $owner)->value('digest');
            $response = DeviceProfile::server()->timeout(15)->post('replica', compact('pending', 'digest'));
            if ($response->status() === 403 && $response->json('purge') === true && $response->json('user_id') === $owner) {
                $this->revoke($response->json(), true);
                auth()->logout();
                session()->invalidate();
                session()->regenerateToken();

                return ['purged' => true, 'owner' => $owner];
            }
            if ($response->unauthorized()) {
                auth()->logout();
                session()->invalidate();

                return ['login' => true];
            }
            $snapshot = $response->throw()->json();
            $this->validate($snapshot, $owner, $digest);
            $result['removed'] = $this->revoke($snapshot);
            DB::table('device_state')->updateOrInsert(['user_id' => $owner], ['verified_at' => now(), 'online' => true]);
            if (isset($snapshot['users'])) {
                $self = collect($snapshot['users'])->firstWhere('id', $owner);
                DeviceProfile::user($self);
                auth()->user()->refresh();
            }
            $sent = false;
            if (auth()->user()->role === 'tecnico') {
                // Resume older downloads first. Individual invalid records must not block others.
                foreach ([$this->legacy()->get(), Intervention::whereNotNull('pending_uuid')->orderBy('id')->get()] as $items) {
                    $blocked = [];
                    foreach ($items as $item) {
                        if ($item instanceof Intervention && isset($blocked[$item->project_equipment_id])) {
                            continue;
                        }
                        try {
                            if ($item instanceof MobileDraft) {
                                app(SyncMobileDraft::class)->run($item, DeviceProfile::token());
                            } else {
                                if (! $this->outbox->send($item)) {
                                    $blocked[$item->project_equipment_id] = true;
                                    $result['duplicate_pending'] = true;
                                    $result['changed'] = $result['changed'] || $item->wasChanged('duplicate_pending');

                                    continue;
                                }
                            }
                            $sent = true;
                        } catch (ConnectionException $e) {
                            throw $e;
                        } catch (\Throwable $e) {
                            if ($item instanceof MobileDraft && $e instanceof RequestException && $e->response->status() === 409
                                && $e->response->json('duplicate_pending') === true) {
                                $result['duplicate_pending'] = true;
                                continue;
                            }
                            if ($item instanceof Intervention) {
                                $blocked[$item->project_equipment_id] = true;
                            }
                            $result['retry'] = true;
                            logger()->warning('device_push_pending', ['exception' => get_class($e), 'file' => basename($e->getFile()),
                                'line' => $e->getLine(), 'status' => $e instanceof RequestException ? $e->response->status() : null]);
                        }
                    }
                }
            }
            if ($sent) {
                $snapshot = DeviceProfile::server()->post('replica', ['pending' => $this->pending()])->throw()->json();
                $this->validate($snapshot, $owner, null);
                $result['removed'] = array_merge($result['removed'], $this->revoke($snapshot));
            }
            // A failed create may already have been committed. Do not import its
            // server copy under another local id before we recover the receipt.
            $unconfirmed = ! empty($result['retry']) && Intervention::whereNull('remote_id')->whereNotNull('pending_uuid')->exists();
            if (isset($snapshot['projects']) && ! $unconfirmed) {
                $this->replica->apply($snapshot);
                $result['changed'] = true;
            }
            try {
                $result['photos_pending'] = ! DevicePhotos::resume();
            } catch (\Throwable $e) {
                $result['photos_pending'] = true;
                logger()->warning('device_photos_pending', ['exception' => get_class($e)]);
            }
        } catch (\Throwable $e) {
            DB::table('device_state')->where('user_id', $owner)->update(['online' => false]);
            if (! ($e instanceof ConnectionException)) {
                logger()->warning('device_sync_pending', ['exception' => get_class($e), 'line' => $e->getLine(), 'file' => basename($e->getFile())]);
                $result['retry'] = true;
            }
        } finally {
            $lock->release();
        }

        return $result + DeviceProfile::state() + ['pending' => $this->pending()->count()];
    }

    private function revoke(array $snapshot, bool $disabled = false): array
    {
        $assigned = $disabled ? [] : $snapshot['assigned'];

        return DB::transaction(function () use ($assigned, $snapshot, $disabled) {
            // A technician may have saved while the server was checking access.
            // Wait for the audit receipt covering that save before purging it.
            $revoked = $this->pending()->whereNotIn('project_id', $assigned)->pluck('uuid');
            if ($revoked->diff($snapshot['discarded'] ?? [])->isNotEmpty()) {
                throw new \RuntimeException('Falta el registro de los cambios descartados.');
            }

            return $this->replica->revoke($assigned, $disabled);
        });
    }

    private function validate(?array $snapshot, int $owner, ?string $digest): void
    {
        $full = isset($snapshot['projects']);
        if (($snapshot['user_id'] ?? null) !== $owner || ! is_array($snapshot['assigned'] ?? null)
            || ! array_is_list($snapshot['assigned']) || ! collect($snapshot['assigned'])->every(fn ($id) => is_int($id) && $id > 0)
            || ! is_string($snapshot['digest'] ?? null) || ! preg_match('/^[0-9a-f]{64}$/D', $snapshot['digest'])
            || (! $full && ($snapshot['digest'] !== $digest || isset($snapshot['users'])))
            || ($full && (! is_array($snapshot['projects']) || ! is_array($snapshot['users'] ?? null)
                || ! is_array($snapshot['history'] ?? null) || ! collect($snapshot['users'])->containsStrict('id', $owner)))) {
            throw new \RuntimeException('Respuesta de sincronización inválida.');
        }
        $ids = $full ? array_column($snapshot['projects'], 'id') : Project::pluck('id')->all();
        if (collect($snapshot['assigned'])->sort()->values()->all() !== collect($ids)->sort()->values()->all()) {
            throw new \RuntimeException('Lista de proyectos incompleta.');
        }
    }
}
