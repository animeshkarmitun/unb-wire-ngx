<?php

namespace App\Livewire\Admin\Concerns;

use App\Repositories\MediaRepository;
use App\Services\Media\MediaUploadService;
use Illuminate\Validation\ValidationException;

trait HandlesWizardMedia
{
    public function updatedMediaUpload(): void
    {
        if (! $this->mediaUpload) {
            return;
        }
        $this->uploadMedia($this->uploadMode ?? 'attach');
    }

    /** Auto-prune role-`body` attachments whose embed is no longer in the text. */
    private function pruneInlineBodyAttachments(): void
    {
        if (preg_match_all('/<img\b[^>]*\bdata-media-id="(\d+)"[^>]*>/i', $this->bodyHtml, $mm)) {
            $bodyIds = collect($mm[1])->map(fn ($v) => (int) $v);
        } else {
            $bodyIds = collect();
        }
        $this->attachedMedia = array_values(array_filter($this->attachedMedia, function ($m) use ($bodyIds) {
            return ($m['role'] ?? '') !== 'body' || $bodyIds->contains((int) $m['id']);
        }));
    }

    public function setFeatured(int $assetId, string $caption = '', ?string $src = null): void
    {
        $this->featuredMediaId = $assetId;
        $this->featuredCaption = $caption;
        if (! in_array($assetId, $this->selectedMediaIds, true)) {
            $this->selectedMediaIds[] = $assetId;
        }

        $asset = null;
        if (! $src) {
            $asset = app(MediaRepository::class)->findById($assetId);
            $src = $asset?->staffUrl();
        }

        $found = false;
        foreach ($this->attachedMedia as &$item) {
            if ($item['id'] === $assetId) {
                $item['role'] = 'featured';
                if ($src) {
                    $item['src'] = $src;
                }
                if ($caption) {
                    $item['cap'] = $caption;
                }
                $found = true;
                break;
            }
        }
        unset($item);

        if (! $found) {
            $asset = $asset ?? app(MediaRepository::class)->findById($assetId);
            $this->attachedMedia[] = [
                'id' => $assetId,
                'cap' => $caption ?: ($asset?->caption ?: 'Featured #'.$assetId),
                'role' => 'featured',
                'rights' => 'story',
                'type' => ($asset?->kind === 'video') ? 'video' : 'photo',
                'grad' => 'g'.(($assetId % 8) + 1),
                'src' => $src,
            ];
        }

        $this->dispatch('toast', message: 'Featured image set');
        $this->dispatch('story-updated');
        $this->autosave();
    }

    public function toggleMedia(int $id, string $caption = '', string $kind = 'photo', ?string $src = null): void
    {
        if (in_array($id, $this->selectedMediaIds, true)) {
            $this->selectedMediaIds = array_values(array_diff($this->selectedMediaIds, [$id]));
            $this->attachedMedia = array_values(array_filter($this->attachedMedia, fn ($m) => $m['id'] !== $id));
            if ($this->featuredMediaId === $id) {
                $this->featuredMediaId = null;
                $this->featuredCaption = '';
            }
        } else {
            $this->selectedMediaIds[] = $id;
            if (! $src) {
                $asset = app(MediaRepository::class)->findById($id);
                $src = $asset?->staffUrl();
            }
            $this->attachedMedia[] = [
                'id' => $id,
                'cap' => $caption ?: 'Photo #'.$id,
                'role' => 'inline',
                'rights' => 'story',
                'type' => $kind === 'video' ? 'video' : 'photo',
                'grad' => 'g'.(($id % 8) + 1),
                'src' => $src,
            ];
        }
        $this->dispatch('story-updated');
        $this->autosave();
    }

    public function attachInline(int $id, string $caption = '', string $kind = 'photo', ?string $src = null): void
    {
        if (! app(MediaRepository::class)->findById($id)) {
            return;
        }
        if (in_array($id, $this->selectedMediaIds, true)) {
            foreach ($this->attachedMedia as &$item) {
                if ((int) $item['id'] === $id && $item['role'] !== 'featured') {
                    $item['role'] = 'body';
                }
            }
            unset($item);

            return;
        }
        $this->selectedMediaIds[] = $id;
        $this->attachedMedia[] = [
            'id' => $id,
            'cap' => $caption ?: 'Photo #'.$id,
            'role' => 'body',
            'rights' => 'story',
            'type' => $kind === 'video' ? 'video' : 'photo',
            'grad' => 'g'.(($id % 8) + 1),
            'src' => $src,
        ];
        $this->dispatch('story-updated');
    }

    public function clearMedia(): void
    {
        $this->selectedMediaIds = [];
        $this->attachedMedia = [];
        $this->featuredMediaId = null;
        $this->featuredCaption = '';
        $this->dispatch('story-updated');
        $this->autosave();
    }

    public function updateAttachedMedia(int $index, string $caption, string $rights = 'story'): void
    {
        if (! isset($this->attachedMedia[$index])) {
            return;
        }
        $this->attachedMedia[$index]['cap'] = $caption;
        $this->attachedMedia[$index]['rights'] = $rights;

        if ($this->attachedMedia[$index]['id'] === $this->featuredMediaId) {
            $this->featuredCaption = $caption;
        }

        $this->dispatch('story-updated');
        $this->autosave();
    }

    public function promoteToFeatured(int $index): void
    {
        if (! isset($this->attachedMedia[$index])) {
            return;
        }
        $item = $this->attachedMedia[$index];
        $this->featuredMediaId = $item['id'];
        $this->featuredCaption = $item['cap'];
        $this->dispatch('toast', message: 'Promoted to featured image');
        $this->dispatch('story-updated');
        $this->autosave();
    }

    public function uploadMedia(string $mode = 'featured'): void
    {
        $maxKb = (int) ($this->mediaUpload && str_starts_with($this->mediaUpload->getMimeType() ?? '', 'video/') ? 204800 : 51200);

        $this->validate([
            'mediaUpload' => 'required|file|mimes:jpg,jpeg,png,webp,mp4|max:'.$maxKb,
        ]);

        $file = $this->mediaUpload;
        $isVideo = str_starts_with($file->getMimeType(), 'video/');
        $asset = app(MediaUploadService::class)->storeWizardAsset($file, $this->keepOriginalFormat, auth()->id());

        if ($mode === 'featured') {
            $this->featuredMediaId = $asset->id;
            $this->featuredCaption = $asset->title;
            $this->dispatch('toast', message: 'Featured image uploaded');
        } else {
            $this->dispatch('toast', message: 'Media attached');
        }

        $this->selectedMediaIds[] = $asset->id;
        $this->attachedMedia[] = [
            'id' => $asset->id,
            'cap' => $asset->title,
            'role' => $mode === 'featured' ? 'featured' : 'inline',
            'rights' => 'story',
            'type' => $isVideo ? 'video' : 'photo',
            'grad' => 'g'.(($asset->id % 8) + 1),
            'src' => $asset->staffUrl(),
        ];

        $this->mediaUpload = null;
        $this->dispatch('story-updated');
        $this->dispatch('media-uploaded');
        $this->autosave();
    }

    public function updatedArchiveUpload(): void
    {
        if (! $this->archiveUpload) {
            return;
        }
        $isVideo = str_starts_with($this->archiveUpload->getMimeType() ?? '', 'video/');
        try {
            $this->validate([
                'archiveUpload' => 'required|file|mimes:'.($isVideo ? 'mp4' : 'jpg,jpeg,png,webp').'|max:'.($isVideo ? 204800 : 51200),
            ], [
                'archiveUpload.mimes' => $isVideo ? 'Only MP4 videos are supported.' : 'Only JPG, PNG or WEBP images are supported.',
            ]);
        } catch (ValidationException $e) {
            $this->archiveUpload = null;
            $this->resetErrorBag('archiveUpload');
            $this->dispatch('toast', message: collect($e->errors())->flatten()->first() ?: 'Upload failed.');

            return;
        }

        $asset = app(MediaUploadService::class)->storeWizardAsset($this->archiveUpload, $this->keepOriginalFormat, auth()->id());
        $this->archiveUpload = null;
        $this->dispatch('archive-uploaded',
            id: $asset->id,
            cap: $asset->title,
            kind: $isVideo ? 'video' : 'photo',
            src: $asset->staffUrl(),
        );
    }

    public function reorderMedia(array $order): void
    {
        $reordered = [];
        foreach ($order as $idx) {
            if (isset($this->attachedMedia[$idx])) {
                $reordered[] = $this->attachedMedia[$idx];
            }
        }
        if (count($reordered) === count($this->attachedMedia)) {
            $this->attachedMedia = $reordered;
            $this->autosave();
        }
    }
}
