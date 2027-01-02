<?php

namespace App\Services;

use App\Repositories\ClientRepository;
use App\Support\CsvSanitizer;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ClientLicenseService
{
    /**
     * @return array<int, array<string, string>>
     */
    public function licenseHistoryRows(int $clientId, ?int $limit = null): array
    {
        $records = app(ClientRepository::class)->recentDownloads($clientId, $limit);

        return $records->map(function ($d) {
            $assetTitle = $d->mediaAsset?->title ?? 'Media Asset #'.$d->item_id;
            $source = $d->mediaAsset?->source ?? 'unb';

            if ($source === 'ap') {
                $lic = 'AP';
                $licClass = 'ap';
            } elseif ($d->mediaAsset && str_contains(strtolower($d->mediaAsset->title), 'exclusive')) {
                $lic = 'UNB · exclusive';
                $licClass = 'exclusive';
            } else {
                $lic = 'UNB';
                $licClass = 'unb';
            }

            return [
                'asset' => $assetTitle,
                'license' => $lic,
                'lic_class' => $licClass,
                'downloaded_by' => $d->clientUser?->email ?? 'N/A',
                'date' => $d->created_at ? $d->created_at->format('M j, g:i A') : 'Recently',
            ];
        })->toArray();
    }

    public function exportLicenseHistoryCsv(int $clientId): StreamedResponse
    {
        $downloads = $this->licenseHistoryRows($clientId, null);

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="unb-license-history.csv"',
        ];

        return response()->stream(function () use ($downloads) {
            $file = fopen('php://output', 'w');
            fputcsv($file, ['Asset', 'License', 'Downloaded by', 'Date']);

            foreach ($downloads as $row) {
                fputcsv($file, CsvSanitizer::sanitizeRow([
                    $row['asset'],
                    $row['license'],
                    $row['downloaded_by'],
                    $row['date'],
                ]));
            }

            fclose($file);
        }, 200, $headers);
    }
}
