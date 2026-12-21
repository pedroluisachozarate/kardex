<?php

namespace App\Services\Device;

use App\Models\Intervention;
use App\Models\User;
use App\Services\MobileGateway;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DeviceProfile
{
    public static function select(int $owner): void
    {
        abort_unless(config('mobile.enabled') && $owner > 0, 403);
        $path = Storage::disk('local')->path('profiles/'.$owner.'.sqlite');
        File::ensureDirectoryExists(dirname($path));
        $empty = ! is_file($path) || ! filesize($path);
        if (! is_file($path)) {
            touch($path);
        }
        $connection = 'profile_'.$owner;
        config(["database.connections.$connection" => array_replace(config('database.connections.sqlite'), [
            'url' => null, 'database' => $path, 'foreign_key_constraints' => true, 'busy_timeout' => 5000,
        ])]);
        DB::setDefaultConnection($connection);
        $version = basename(collect(glob(database_path('migrations/*.php')))->last());
        if ($empty || ! is_file($path.'.'.$version)) {
            if (Artisan::call('migrate', ['--database' => $connection, '--force' => true]) !== 0) {
                throw new \RuntimeException('No se pudo preparar el almacenamiento local.');
            }
            touch($path.'.'.$version);
        }
    }

    public static function token(): string
    {
        abort_unless(config('mobile.enabled') && session('mobile.token') && auth()->id() === session('mobile.owner'), 403);

        return Crypt::decryptString(session('mobile.token'));
    }

    public static function server()
    {
        $key = 'profiles/'.auth()->id().'.installation';
        $disk = Storage::disk('local');
        if (! $disk->exists($key)) {
            \Illuminate\Support\Facades\Cache::lock('installation-'.auth()->id(), 10)->block(5, function () use ($disk, $key) {
                if (! $disk->exists($key) && ! $disk->put($key, (string) Str::uuid())) {
                    throw new \RuntimeException('No se pudo identificar este dispositivo.');
                }
            });
        }
        $device = $disk->get($key);
        abort_unless(Str::isUuid($device), 503);

        return app(MobileGateway::class)->request(self::token())->connectTimeout(3)
            ->withHeaders(['X-Kardex-Device' => $device]);
    }

    public static function state(): array
    {
        $row = DB::table('device_state')->where('user_id', auth()->id())->first();
        $age = $row?->verified_at ? now()->timestamp - strtotime($row->verified_at) : PHP_INT_MAX;

        return ['online' => $row?->online && $age >= 0 && $age < 90,
            'warning' => $age >= 5 * 86400, 'expired' => $age < 0 || $age >= 7 * 86400];
    }

    public static function canEdit(?Intervention $record = null): bool
    {
        $user = auth()->user();
        if (! $user?->active || $user->role !== 'tecnico' || $user->must_change_password) {
            return false;
        }
        if ($record && (! in_array($record->status, ['borrador', 'observado']) || $record->pending_review || $record->duplicate_pending ||
            ($record->reserved_by && $record->reserved_by !== $user->id))) {
            return false;
        }
        if (! config('mobile.enabled')) {
            return ! $record?->reserved_by || ! $record->reservation_device;
        }

        return $user->id === session('mobile.owner') && ! self::state()['expired']
            && (! $record || (! $record->remote_id && $record->created_by === $user->id)
                || ($record->remote_id && $record->reserved_by === $user->id && $record->reservation_device === 'here'));
    }

    public static function provisionalTechnical(Intervention $record): bool
    {
        return config('mobile.enabled') && ! $record->duplicate_pending && ! $record->asset->remote_id && ! $record->remote_id
            && $record->created_by === auth()->id()
            && ! DB::table('sync_operations')->whereIn('intervention_id', $record->asset->interventions()->select('id'))
                ->whereNull('receipt')->exists();
    }

    public static function requireWrite(?Intervention $record = null): void
    {
        if (! self::canEdit($record)) {
            throw ValidationException::withMessages(['review' => 'Solo lectura. Comprueba la conexión y la reserva de la intervención.']);
        }
    }

    public static function queue(Intervention $record, bool $review): void
    {
        if (config('mobile.enabled')) {
            $record->update(['pending_uuid' => (string) Str::uuid(), 'pending_review' => $review]);
        } else {
            $record->update(['version' => $record->version + 1, 'reserved_by' => null]
                + ($review ? ['status' => 'revision', 'review_note' => null] : []));
        }
    }

    public static function user(array $data): User
    {
        $user = User::find($data['id']) ?? new User;
        $user->forceFill(['id' => $data['id'], 'name' => $data['name'], 'role' => $data['role'],
            'active' => true, 'must_change_password' => false, 'email' => $data['id'].'@device.invalid']);
        if (! $user->exists) {
            $user->password = Str::random(64);
        }
        $user->save();

        return $user;
    }
}
