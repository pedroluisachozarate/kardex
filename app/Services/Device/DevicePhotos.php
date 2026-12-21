<?php

namespace App\Services\Device;

use App\Models\Intervention;
use App\Models\MobileDraft;
use App\Models\Photo;
use App\Services\PhotoThumbnail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class DevicePhotos
{
    public static function trackUploads(int $project, iterable $references): void
    {
        foreach ($references as $reference) {
            $filename = TemporaryUploadedFile::extractPathFromSignedPath($reference);
            abort_unless($filename, 422);
            DB::table('sync_uploads')->insert([
                'uuid' => (string) Str::uuid(), 'user_id' => auth()->id(), 'project_id' => $project,
                'path' => FileUploadConfiguration::path($filename), 'created_at' => now(),
            ]);
        }
    }

    public static function forgetTemporary(array $assigned): void
    {
        $uploads = DB::table('sync_uploads')->where('user_id', auth()->id())->whereNotIn('project_id', $assigned);
        $paths = $uploads->pluck('path');
        if ($paths->isNotEmpty()) {
            $disk = Storage::disk(FileUploadConfiguration::disk());
            foreach ($paths as $path) {
                $disk->delete([$path, $path.'.json']);
            }
            $uploads->delete();
        }
    }

    public static function stored(TemporaryUploadedFile $file): void
    {
        if (! config('mobile.enabled')) {
            return;
        }
        $path = FileUploadConfiguration::path($file->getFilename());
        $owner = auth()->id();
        DB::afterCommit(function () use ($path, $owner) {
            try {
                Storage::disk(FileUploadConfiguration::disk())->delete([$path, $path.'.json']);
                DB::table('sync_uploads')->where('user_id', $owner)->where('path', $path)->delete();
            } catch (\Throwable $e) {
                // The committed photo remains available. Livewire also cleans up expired uploads.
                logger()->warning('device_temp_cleanup_pending', ['exception' => get_class($e)]);
            }
        });
    }

    public static function remove(Photo $photo): void
    {
        Storage::disk('local')->delete([$photo->path, $photo->path.'.thumb.jpg']);
    }

    public static function clean(): int
    {
        $count = 0;
        $limit = now()->subMonthsNoOverflow(3);
        foreach (Photo::whereNotNull('remote_id')->where('synced_at', '<', $limit)->cursor() as $photo) {
            if (Storage::disk('local')->exists($photo->path)) {
                self::remove($photo);
                $count++;
            }
        }
        foreach (MobileDraft::where('owner_id', auth()->id())->where('sync_status', 'synced')->where('updated_at', '<', $limit)->get() as $draft) {
            Storage::disk('local')->delete(array_column($draft->photos, 'path'));
            $count += count($draft->photos);
            $draft->update(['photos' => []]);
        }

        return $count;
    }

    public static function cache(Intervention $record): void
    {
        if (! $record->remote_id || ! DeviceProfile::state()['online']) {
            return;
        }
        // This marker exists only while a user-initiated download is incomplete.
        // A completed or deliberately cleaned record is never refetched by polling.
        $record->update(['opened_online_at' => now()]);
        self::download($record);
    }

    public static function resume(): void
    {
        foreach (Intervention::whereNotNull('opened_online_at')->oldest('opened_online_at')->limit(5)->get() as $record) {
            self::download($record);
        }
    }

    private static function download(Intervention $record): void
    {
        $disk = Storage::disk('local');
        foreach ($record->activities()->with('photos')->get() as $activity) {
            foreach ($activity->photos as $photo) {
                if (! $photo->remote_id) {
                    continue;
                }
                if (! $disk->exists($photo->path)) {
                    $bytes = DeviceProfile::server()->timeout(12)->get('photos/'.$photo->remote_id)->throw()->body();
                    if (! @getimagesizefromstring($bytes) || ! $disk->put($photo->path, $bytes)) {
                        throw new \RuntimeException('No se pudo guardar la foto para el PDF.');
                    }
                }
                app(PhotoThumbnail::class)->path($photo);
            }
        }
        $record->update(['opened_online_at' => null]);
    }
}
