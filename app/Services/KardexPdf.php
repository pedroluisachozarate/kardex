<?php

namespace App\Services;

use App\Models\Intervention;
use App\Models\Photo;
use App\Models\Template;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;

class KardexPdf
{
    public function data(Intervention $i): array
    {

        $i->loadMissing('asset.project.client', 'activities.photos', 'activities.performer');

        $snapshot = $i->status === 'finalizado' ? ($i->snapshot ?? []) : [];

        $record = array_merge($i->toArray(), $snapshot['record'] ?? []);

        $activities = collect($snapshot['activities'] ?? $i->activities->map(fn ($a) => [

            ...$a->toArray(), 'performer_name' => $a->performer?->name,

        ])->all());

        $photos = [];

        foreach ($activities as $index => $activity) {

            foreach ($activity['photos'] ?? [] as $photo) {

                $source = null;
                $photo['path'] = isset($photo['id']) ? (Photo::on($i->getConnectionName())->find($photo['id'])?->path ?? $photo['path']) : $photo['path'];

                if (Storage::disk('local')->exists($photo['path'])) {

                    $bytes = Storage::disk('local')->get($photo['path']);

                    $jpeg = self::jpeg($bytes ?? '');
                    if ($jpeg !== null) {
                        $source = 'data:image/jpeg;base64,'.base64_encode($jpeg);
                    }

                }

                $photos[] = ['source' => $source, 'activity' => ($index + 1).'. '.$activity['name'], 'description' => $photo['description'] ?? ''];

            }

        }

        $technical = Template::orderedTechnicalData(
            $snapshot['technical'] ?? $i->asset->technical_data ?? [],
            $snapshot['equipment'] ?? $i->asset->equipment->toArray(),
        );

        return compact('i', 'record', 'activities', 'photos') + [

            'client' => $snapshot['client'] ?? $i->asset->project->client->name,

            'project' => $snapshot['project'] ?? $i->asset->project->name,

            'technical' => $technical,

        ];

    }

    public static function jpeg(string $bytes): ?string
    {
        $info = @getimagesizefromstring($bytes);
        if (! $info) {
            return null;
        }
        // NativePHP may have GD without libjpeg. Dompdf can embed JPEG directly.
        if ($info[2] === IMAGETYPE_JPEG && (max($info[0], $info[1]) <= 1000 || ! function_exists('imagejpeg'))) {
            return str_ends_with(rtrim($bytes), "\xff\xd9") ? $bytes : null;
        }
        if (! function_exists('imagejpeg') || ! ($image = @imagecreatefromstring($bytes))) {
            return null;
        }
        $scale = min(1, 1000 / max($info[0], $info[1]));
        $thumb = imagescale($image, max(1, (int) ($info[0] * $scale)), max(1, (int) ($info[1] * $scale)));
        if (! $thumb) {
            return null;
        }
        ob_start();
        try {
            return imagejpeg($thumb, null, 85) ? ob_get_contents() : null;
        } finally {
            ob_end_clean();
        }
    }

    public function render(Intervention $i, ?array $data = null)
    {

        $pdf = Pdf::loadView('print', $data ?? $this->data($i))->setPaper('letter')->setOptions([

            'defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false, 'isPhpEnabled' => false,

        ]);

        $pdf->getDomPDF()->getOptions()->set('isFontSubsettingEnabled', true);
        $pdf->render();

        $canvas = $pdf->getDomPDF()->getCanvas();

        $font = $pdf->getDomPDF()->getFontMetrics()->getFont('DejaVu Sans', 'normal');

        $canvas->page_text(560, 762, '{PAGE_NUM} / {PAGE_COUNT}', $font, 8, [0.36, 0.43, 0.47]);

        return $pdf;

    }
}
