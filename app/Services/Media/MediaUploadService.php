<?php

namespace App\Services\Media;

use App\Jobs\GenerateDerivatives;
use App\Models\MediaAsset;
use App\Models\User;
use App\Repositories\MediaRepository;
use App\Support\ImageWebpConverter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MediaUploadService
{
    public function __construct(private ?MediaRepository $media = null) {}

    private function repo(): MediaRepository
    {
        return $this->media ??= app(MediaRepository::class);
    }

    /**
     * Store a wizard-uploaded image or video (defaults to WebP conversion for images).
     */
    public function storeWizardAsset(UploadedFile $file, bool $keepOriginalFormat = false, ?int $uploadedBy = null): MediaAsset
    {
        $mime = (string) $file->getMimeType();
        $isVideo = str_starts_with($mime, 'video/');
        $realPath = $file->getRealPath();
        $rawBytes = (! $isVideo && is_string($realPath) && is_file($realPath))
            ? (string) file_get_contents($realPath)
            : '';

        // COS-6: accompanying story images convert to WebP by default unless
        // the uploader checked "Keep original image format".
        $converted = (! $isVideo && ! $keepOriginalFormat && $rawBytes !== '')
            ? ImageWebpConverter::convertBytes($rawBytes, null, 85)
            : null;

        if ($converted !== null) {
            $path = 'media/originals/'.Str::ulid().'.webp';
            Storage::disk('local')->put($path, $converted['bytes']);
            $storedMime = 'image/webp';
            $sizeBytes = $converted['size_bytes'];
            $width = $converted['width'];
            $height = $converted['height'];
            $checksum = hash('sha256', $converted['bytes']);
        } else {
            $path = $file->store('media/originals', 'local');
            $storedMime = $mime;
            $sizeBytes = (int) $file->getSize();
            [$width, $height] = $this->readDimensions($isVideo ? null : $realPath);
            $checksum = (is_string($realPath) && is_file($realPath) ? hash_file('sha256', $realPath) : false)
                ?: hash('sha256', $file->getClientOriginalName().time());
        }

        $asset = $this->repo()->create([
            'kind' => $isVideo ? 'video' : 'photo',
            'status' => 'library',
            'title' => pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
            'caption' => '',
            'credit_line' => 'UNB',
            'mime' => $storedMime,
            'size_bytes' => $sizeBytes,
            'width' => $width,
            'height' => $height,
            'checksum' => $checksum,
            'storage_disk' => 'local',
            'original_path' => $path,
            'uploaded_by' => $uploadedBy ?? auth()->id(),
        ]);

        if (! $isVideo) {
            GenerateDerivatives::dispatch($asset->id);
        }

        return $asset;
    }

    /**
     * Store photo desk field uploads and return upload count + detected duplicates.
     *
     * @param  array<int, UploadedFile>  $files
     * @return array{count: int, duplicates: array<int, array<string, mixed>>}
     */
    public function storeFieldUploads(array $files, ?int $uploadedBy = null): array
    {
        $uploaderId = $uploadedBy ?? auth()->id() ?? User::first()?->id;
        $duplicates = [];
        $gradientIndex = 1;

        foreach ($files as $file) {
            $path = $file->store('media/uploads', 'local');
            $filename = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
            $cleanTitle = ucwords(str_replace(['-', '_'], ' ', $filename));

            $realPath = $file->getRealPath();
            [$rawWidth, $rawHeight] = $this->readDimensions(is_string($realPath) ? $realPath : null);
            $width = $rawWidth ?? 1200;
            $height = $rawHeight ?? 800;
            $ratio = $height > 0 ? round($width / $height, 2) : 1.5;

            $asset = $this->repo()->create([
                'public_id' => (string) Str::ulid(),
                'title' => $cleanTitle,
                'caption' => $cleanTitle,
                'credit_line' => 'Photo: Field upload / UNB',
                'kind' => 'photo',
                'status' => 'field',
                'mime' => $file->getMimeType(),
                'size_bytes' => $file->getSize(),
                'width' => $width,
                'height' => $height,
                'checksum' => hash_file('sha256', (string) $realPath),
                'storage_disk' => 'local',
                'original_path' => $path,
                'derivatives' => [
                    'grad' => 'g'.(($gradientIndex % 8) + 1),
                    'r' => $ratio,
                ],
                'uploaded_by' => $uploaderId,
            ]);

            GenerateDerivatives::dispatch($asset->id);

            $dup = $this->repo()->findDuplicateOf($asset);
            if ($dup) {
                $duplicates[] = [
                    'id' => $asset->id,
                    'title' => (string) $asset->title,
                    'existing_id' => $dup->id,
                    'existing_title' => (string) $dup->title,
                ];
            }

            $gradientIndex++;
        }

        return [
            'count' => count($files),
            'duplicates' => $duplicates,
        ];
    }

    /**
     * @return array{0: ?int, 1: ?int}
     */
    private function readDimensions(?string $realPath): array
    {
        if (! is_string($realPath) || ! is_file($realPath)) {
            return [null, null];
        }

        $dims = @getimagesize($realPath);
        if (! is_array($dims)) {
            return [null, null];
        }

        return [$dims[0] ?? null, $dims[1] ?? null];
    }
}
