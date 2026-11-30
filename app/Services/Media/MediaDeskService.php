<?php

namespace App\Services\Media;

use App\Models\MediaAsset;
use App\Models\Story;
use App\Models\User;
use App\Repositories\MediaRepository;
use App\Repositories\SettingRepository;
use App\Repositories\StoryRepository;
use App\Services\AiService;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class MediaDeskService
{
    public function __construct(
        private ?MediaRepository $media = null,
        private ?NotificationService $notifications = null,
        private ?SettingRepository $settings = null,
    ) {}

    private function repo(): MediaRepository
    {
        return $this->media ??= app(MediaRepository::class);
    }

    private function notifs(): NotificationService
    {
        return $this->notifications ??= app(NotificationService::class);
    }

    private function settingRepo(): SettingRepository
    {
        return $this->settings ??= app(SettingRepository::class);
    }

    /**
     * @return array{disabled?: bool, error?: bool, caption?: string, tags?: array<int, string>}
     */
    public function suggestAiMetadata(int $assetId, ?int $actorId = null): array
    {
        $cfg = $this->settingRepo()->getAiDeskConfig();
        if (isset($cfg['preeditPhotos']) && ! $cfg['preeditPhotos']) {
            return ['disabled' => true];
        }

        $asset = $this->repo()->findById($assetId);
        if (! $asset) {
            return ['error' => true];
        }

        $pack = app(AiService::class)->call('tags', [
            'text' => (string) ($asset->caption ?: $asset->title),
            'headline' => (string) $asset->title,
        ], $actorId ?? auth()->id() ?? User::first()?->id);

        if (isset($pack['error'])) {
            return ['error' => true];
        }

        return [
            'caption' => (string) ($pack['caption'] ?? ''),
            'tags' => array_values(array_filter((array) ($pack['tags'] ?? []), fn ($t) => is_string($t) && $t !== '')),
        ];
    }

    public function setStackCover(int $parentId, int $frame): bool
    {
        $parent = $this->repo()->findById($parentId);
        if (! $parent) {
            return false;
        }

        $derivatives = $parent->derivatives ?? [];
        $rValues = [1.5, 1.33, 1.78, 1.5, 0.8];
        $derivatives['r'] = $rValues[($frame - 1) % 5];
        $derivatives['grad'] = 'g'.(($frame % 8) + 1);

        $this->repo()->update($parent, ['derivatives' => $derivatives]);

        return true;
    }

    public function buildAdminZipResponse(array $assetIds): ?StreamedResponse
    {
        $assets = $this->repo()->getAssetsByIds($assetIds);
        if ($assets->isEmpty()) {
            return null;
        }

        $zipPath = tempnam(sys_get_temp_dir(), 'unb-admin-zip-');
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $entries = [];
        $manifest = [];

        foreach ($assets as $asset) {
            $disk = Storage::disk($asset->storage_disk ?: 'local');
            if ($asset->original_path && $disk->exists($asset->original_path)) {
                $ext = pathinfo($asset->original_path, PATHINFO_EXTENSION) ?: 'bin';
                $name = (string) ($asset->public_id ?: 'asset-'.$asset->id).'.'.$ext;
                $tmp = tempnam(sys_get_temp_dir(), 'unb-zip-entry-');
                $in = $disk->readStream($asset->original_path);
                $out = fopen($tmp, 'wb');
                stream_copy_to_stream($in, $out);
                fclose($out);
                fclose($in);
                $zip->addFile($tmp, $name);
                $entries[] = $tmp;
                $manifest[] = $name."\t".$asset->title."\tPhoto: ".($asset->photographer?->name ?: 'UNB').' / UNB';
            } else {
                $manifest[] = '(original file not available)'."\t".$asset->title;
            }
        }

        $zip->addFromString('captions.txt', implode("\n", $manifest));
        $zip->close();
        foreach ($entries as $tmp) {
            @unlink($tmp);
        }

        return response()->streamDownload(function () use ($zipPath) {
            readfile($zipPath);
            @unlink($zipPath);
        }, 'unb-photos-'.$assets->count().'.zip', ['Content-Type' => 'application/zip']);
    }

    public function saveMetadata(
        int $assetId,
        string $caption,
        string $photographer,
        string $location,
        string $keywordsCsv,
        string $embargoDhaka,
        string $packageName,
    ): bool {
        $repo = $this->repo();
        $asset = $repo->findById($assetId);
        if (! $asset) {
            return false;
        }

        $tags = array_values(array_filter(array_map('trim', explode(',', $keywordsCsv))));

        $repo->update($asset, [
            'caption' => $caption,
            'title' => Str::limit($caption, 120),
            'credit_line' => 'Photo: '.$photographer.' / UNB',
            'location_city' => $location,
            'en_tags' => $tags,
            'embargo_until' => $embargoDhaka !== '' ? Carbon::parse($embargoDhaka, 'Asia/Dhaka') : null,
        ]);

        $repo->syncPackages($asset->id, $packageName);

        return true;
    }

    public function approveSingle(int $assetId, ?int $reviewerId = null): ?MediaAsset
    {
        $repo = $this->repo();
        $asset = $repo->findById($assetId);
        if (! $asset) {
            return null;
        }

        return $repo->update($asset, [
            'status' => 'library',
            'approved_at' => now(),
            'approved_by' => $reviewerId ?? auth()->id() ?? User::first()?->id,
        ]);
    }

    public function linkToStory(int $assetId, string $query): ?Story
    {
        $trimmed = trim($query);
        if ($trimmed === '') {
            return null;
        }

        $story = is_numeric($trimmed)
            ? app(StoryRepository::class)->findWithMinimal((int) $trimmed)
            : $this->repo()->findStoryByHeadline($trimmed);

        if (! $story) {
            return null;
        }

        $this->repo()->linkToStory($story->id, $assetId);

        return $story;
    }

    public function bulkApprove(array $ids, ?int $reviewerId = null): int
    {
        return $this->repo()->bulkUpdateStatus($ids, 'library', $reviewerId ?? auth()->id() ?? User::first()?->id);
    }

    public function approveAsset(int $assetId, ?int $reviewerId = null): ?MediaAsset
    {
        $repo = $this->repo();
        $asset = $repo->findById($assetId);
        if (! $asset) {
            return null;
        }

        $actorId = $reviewerId ?? auth()->id() ?? User::first()?->id;

        $asset = $repo->update($asset, [
            'status' => 'library',
            'approved_at' => now(),
            'approved_by' => $actorId,
        ]);

        if (! $asset->packages()->exists()) {
            $isBreaking = $asset->event_label && str_contains(strtolower($asset->event_label), 'breaking');
            $repo->syncPackages($asset->id, $isBreaking ? 'Exclusive' : 'Standard');
        }

        $repo->createReview([
            'asset_id' => $asset->id,
            'reviewer_id' => $actorId,
            'action' => 'approve',
            'created_at' => now(),
        ]);

        $uploader = $asset->batch?->uploader;
        if ($uploader && $uploader->id !== $actorId) {
            $this->notifs()->notifyMediaDecision($asset->batch_id ?? 0, 'media_approved', $actorId, $uploader);
        }

        return $asset;
    }

    /**
     * @return array{count: int, photographer: string}|null
     */
    public function approveBatch(int $batchId, ?int $reviewerId = null): ?array
    {
        $repo = $this->repo();
        $batch = $repo->findBatchWithAssets($batchId);
        if (! $batch) {
            return null;
        }

        $actorId = $reviewerId ?? auth()->id() ?? User::first()?->id;
        $count = $batch->assets->count();

        foreach ($batch->assets as $asset) {
            $repo->update($asset, [
                'status' => 'library',
                'approved_at' => now(),
                'approved_by' => $actorId,
            ]);

            $repo->createReview([
                'asset_id' => $asset->id,
                'reviewer_id' => $actorId,
                'action' => 'approve',
                'created_at' => now(),
            ]);
        }

        $repo->updateBatch($batch, [
            'status' => 'reviewed',
            'reviewed_by' => $actorId,
            'reviewed_at' => now(),
        ]);

        $uploader = $batch->uploader;
        if ($uploader && $uploader->id !== $actorId) {
            $this->notifs()->notifyMediaDecision($batchId, 'media_approved', $actorId, $uploader);
        }

        return [
            'count' => $count,
            'photographer' => $batch->uploader?->name ?? 'photographer',
        ];
    }

    public function rejectOrReedit(
        string $modalType,
        ?int $batchId,
        ?int $assetId,
        string $selectedReason,
        string $reasonNote,
        ?int $reviewerId = null,
    ): ?string {
        $repo = $this->repo();
        $actorId = $reviewerId ?? auth()->id() ?? User::first()?->id;
        $fullNote = $selectedReason.($reasonNote ? ' — '.trim($reasonNote) : '');
        $reasonCode = Str::slug(Str::limit($selectedReason, 40));

        if ($modalType === 'reject_photo' && $assetId) {
            $asset = $repo->findById($assetId);
            if (! $asset) {
                return null;
            }
            $repo->update($asset, ['status' => 'rejected']);
            $repo->createReview([
                'asset_id' => $asset->id,
                'reviewer_id' => $actorId,
                'action' => 'reject',
                'reason_code' => $reasonCode,
                'note' => $fullNote,
                'created_at' => now(),
            ]);
            $uploader = $asset->batch?->uploader;
            if ($uploader && $uploader->id !== $actorId) {
                $this->notifs()->notifyMediaDecision($asset->batch_id ?? 0, 'media_rejected', $actorId, $uploader);
            }

            return $asset->credit_line ? str_replace(['Photo: ', ' / UNB'], '', $asset->credit_line) : 'photographer';
        }

        if (in_array($modalType, ['reject_batch', 'reedit_batch'], true) && $batchId) {
            $batch = $repo->findBatchWithAssets($batchId);
            if (! $batch) {
                return null;
            }
            $isReject = $modalType === 'reject_batch';
            $assetStatus = $isReject ? 'rejected' : 'reedit';
            $reviewAction = $isReject ? 'reject' : 'reedit';
            $notifEvent = $isReject ? 'media_rejected' : 'media_reedit';

            foreach ($batch->assets as $asset) {
                $repo->update($asset, ['status' => $assetStatus]);
                $repo->createReview([
                    'asset_id' => $asset->id,
                    'reviewer_id' => $actorId,
                    'action' => $reviewAction,
                    'reason_code' => $reasonCode,
                    'note' => $fullNote,
                    'created_at' => now(),
                ]);
            }

            $repo->updateBatch($batch, [
                'status' => 'reviewed',
                'reviewed_by' => $actorId,
                'reviewed_at' => now(),
            ]);

            $uploader = $batch->uploader;
            if ($uploader && $uploader->id !== $actorId) {
                $this->notifs()->notifyMediaDecision($batchId, $notifEvent, $actorId, $uploader);
            }

            return $batch->uploader?->name ?? 'photographer';
        }

        return null;
    }
}
