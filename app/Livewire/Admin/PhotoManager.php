<?php

namespace App\Livewire\Admin;

use App\Repositories\MediaRepository;
use App\Services\Media\MediaDeskService;
use App\Services\Media\MediaUploadService;
use App\Services\RbacService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PhotoManager extends Component
{
    use WithFileUploads, WithPagination;

    // Workflow tabs: all, field, review, library, packaged, published, embargo
    public string $tab = 'all';

    // Toolbar filters
    public string $search = '';

    public string $photographer = 'all';

    public string $category = 'all';

    public string $sort = 'new';

    public bool $unattachedOnly = false;

    // Multi-select & Bulk Bar
    public array $selectedIds = [];

    public array $clientUsage = [];

    public array $uploadDuplicates = [];

    public array $aiSuggestions = [];

    public string $inspEmbargo = '';

    // Burst Series Stack expansion
    public ?int $expandedStackId = null;

    // Sticky Inspector Panel
    public ?int $selectedAssetId = null;

    public string $inspCaption = '';

    public string $inspPhotographer = '';

    public string $inspLocation = '';

    public string $inspKeywords = '';

    public string $inspPackage = '—';

    public string $inspStoryInput = '';

    // Field Intake Queue Reason Modal
    public bool $modalOpen = false;

    public string $modalType = ''; // 'reject_batch', 'reedit_batch', 'reject_photo'

    public string $modalTitle = '';

    public ?int $targetBatchId = null;

    public ?int $targetAssetId = null;

    public string $selectedReason = '';

    public string $reasonNote = '';

    // Uploads
    public $uploads = [];

    protected $queryString = [
        'tab' => ['except' => 'all'],
        'search' => ['except' => ''],
        'photographer' => ['except' => 'all'],
        'category' => ['except' => 'all'],
        'sort' => ['except' => 'new'],
    ];

    public function mount(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'media', 'view');
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedPhotographer(): void
    {
        $this->resetPage();
    }

    public function updatedCategory(): void
    {
        $this->resetPage();
    }

    public function updatedSort(): void
    {
        $this->resetPage();
    }

    public function updatedUploads(): void
    {
        $this->handleUploads();
    }

    public function setTab(string $tab): void
    {
        $this->tab = $tab;
        $this->resetPage();
        $this->selectedIds = [];
        $this->expandedStackId = null;
    }

    public function toggleUnattached(): void
    {
        $this->unattachedOnly = ! $this->unattachedOnly;
        $this->resetPage();
    }

    public function toggleSelect(int $id): void
    {
        if (in_array($id, $this->selectedIds, true)) {
            $this->selectedIds = array_values(array_diff($this->selectedIds, [$id]));
        } else {
            $this->selectedIds[] = $id;
        }
    }

    public function selectAll(array $ids): void
    {
        $this->selectedIds = $ids;
    }

    public function clearSelection(): void
    {
        $this->selectedIds = [];
    }

    public function toggleStack(int $id): void
    {
        $this->expandedStackId = $this->expandedStackId === $id ? null : $id;
    }

    public function setStackCover(int $parentId, int $frame): void
    {
        if (app(MediaDeskService::class)->setStackCover($parentId, $frame)) {
            $this->dispatch('toast', message: '✓ Frame '.$frame.' set as stack cover');
        }
    }

    public function suggestAiMetadata(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'media', 'edit');
        if (! $this->selectedAssetId) {
            return;
        }

        $res = app(MediaDeskService::class)->suggestAiMetadata($this->selectedAssetId, auth()->id());
        if (! empty($res['disabled'])) {
            $this->dispatch('toast', message: 'Photos AI is disabled in AI settings');

            return;
        }
        if (! empty($res['error'])) {
            $this->dispatch('toast', message: 'AI suggestion failed');

            return;
        }

        $this->aiSuggestions = [
            'caption' => $res['caption'] ?? '',
            'tags' => $res['tags'] ?? [],
        ];
        $this->dispatch('toast', message: 'AI suggestions ready — confirm with Use');
    }

    public function applyAiSuggestion(string $field): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'media', 'edit');
        if ($field === 'caption' && ($this->aiSuggestions['caption'] ?? '') !== '') {
            $this->inspCaption = $this->aiSuggestions['caption'];
        }
        if ($field === 'tags' && ($this->aiSuggestions['tags'] ?? []) !== []) {
            $this->inspKeywords = implode(', ', $this->aiSuggestions['tags']);
        }
        $this->dispatch('toast', message: 'Suggestion applied — review and Save changes');
    }

    // Inspector
    public function selectAsset(int $id): void
    {
        if ($this->selectedAssetId === $id) {
            $this->selectedAssetId = null;

            return;
        }

        $this->selectedAssetId = $id;
        $repo = app(MediaRepository::class);
        $asset = $repo->findWithRelations($id);
        if (! $asset) {
            $this->selectedAssetId = null;

            return;
        }

        $this->inspCaption = (string) ($asset->caption ?: $asset->title);
        $this->inspPhotographer = (string) ($asset->photographer?->name ?: str_replace(['Photo: ', ' / UNB'], '', $asset->credit_line));
        $this->inspLocation = (string) ($asset->location_city ?: '');
        $this->inspKeywords = is_array($asset->en_tags) ? implode(', ', $asset->en_tags) : '';

        $pkg = $asset->packages->first();
        $this->inspPackage = $pkg ? ($pkg->code === 'PREMIUM-BUNDLE' ? 'Exclusive' : 'Standard') : '—';
        $this->inspEmbargo = $asset->embargo_until ? $asset->embargo_until->setTimezone('Asia/Dhaka')->format('Y-m-d\TH:i') : '';
        $this->inspStoryInput = '';
        $this->clientUsage = $repo->clientUsageForAsset($id);
    }

    public function downloadZip(RbacService $rbac): ?StreamedResponse
    {
        $rbac->assertCan(auth()->user(), 'media', 'view');

        $response = app(MediaDeskService::class)->buildAdminZipResponse($this->selectedIds);
        if (! $response) {
            $this->dispatch('toast', message: 'Select photos to download');
        }

        return $response;
    }

    public function closeInspector(): void
    {
        $this->selectedAssetId = null;
    }

    public function saveAssetMetadata(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'media', 'edit');
        if (! $this->selectedAssetId) {
            return;
        }

        if (app(MediaDeskService::class)->saveMetadata(
            $this->selectedAssetId,
            $this->inspCaption,
            $this->inspPhotographer,
            $this->inspLocation,
            $this->inspKeywords,
            $this->inspEmbargo,
            $this->inspPackage,
        )) {
            $this->dispatch('toast', message: '✓ Metadata saved');
        }
    }

    public function approveInspected(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'media', 'edit');
        if (! $this->selectedAssetId) {
            return;
        }

        if (app(MediaDeskService::class)->approveSingle($this->selectedAssetId, auth()->id())) {
            $this->dispatch('toast', message: '✓ Approved — now in library');
        }
    }

    public function linkAssetStory(): void
    {
        if (! $this->selectedAssetId) {
            return;
        }
        if (trim($this->inspStoryInput) === '') {
            $this->dispatch('toast', message: 'Type a story title or ID first');

            return;
        }

        $story = app(MediaDeskService::class)->linkToStory($this->selectedAssetId, $this->inspStoryInput);
        if (! $story) {
            $this->dispatch('toast', message: 'No matching story found');

            return;
        }

        $this->inspStoryInput = '';
        $this->dispatch('toast', message: '✓ Linked to story: '.Str::limit($story->headline, 30));
    }

    // Bulk actions
    public function bulkApprove(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'media', 'edit');
        if (empty($this->selectedIds)) {
            return;
        }

        $count = app(MediaDeskService::class)->bulkApprove($this->selectedIds, auth()->id());
        $this->selectedIds = [];
        $this->dispatch('toast', message: $count > 0 ? '✓ '.$count.' photo'.($count > 1 ? 's' : '').' approved to library' : 'Nothing in “Needs review” among selected');
    }

    public function bulkAssignPackage(string $packageName): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'media', 'edit');
        if (empty($this->selectedIds) || empty($packageName)) {
            return;
        }

        app(MediaRepository::class)->bulkSyncPackages($this->selectedIds, $packageName);
        $count = count($this->selectedIds);
        $this->dispatch('toast', message: '✓ '.$count.' assets assigned to '.$packageName.' package');
    }

    // Field Queue Actions
    public function approve(int $id): void
    {
        $this->approveFieldAsset($id);
    }

    public function approveFieldAsset(int $id): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'media', 'edit');

        $asset = app(MediaDeskService::class)->approveAsset($id, auth()->id());
        if (! $asset) {
            return;
        }

        $photogName = $asset->credit_line ? str_replace(['Photo: ', ' / UNB'], '', $asset->credit_line) : 'photographer';
        $this->dispatch('toast', message: '✓ Approved to library — '.$photogName.' notified');
    }

    public function approveFieldBatch(int $batchId): void
    {
        $res = app(MediaDeskService::class)->approveBatch($batchId, auth()->id());
        if (! $res) {
            return;
        }

        $this->dispatch('toast', message: '✓ '.$res['count'].' frames approved to library — '.$res['photographer'].' notified');
    }

    // Modal: Reject / Request Re-edit
    public function openModal(string $type, ?int $batchId = null, ?int $assetId = null): void
    {
        $this->modalType = $type;
        $this->targetBatchId = $batchId;
        $this->targetAssetId = $assetId;
        $this->reasonNote = '';

        $repo = app(MediaRepository::class);
        if ($type === 'reject_photo') {
            $this->modalTitle = 'Reject photo';
            $this->selectedReason = 'Out of focus / soft at full size';
        } elseif ($type === 'reject_batch') {
            $batch = $batchId ? $repo->findBatch($batchId) : null;
            $this->modalTitle = 'Reject batch'.($batch ? ' — '.$batch->event_label : '');
            $this->selectedReason = 'Out of focus / soft at full size';
        } elseif ($type === 'reedit_batch') {
            $batch = $batchId ? $repo->findBatch($batchId) : null;
            $this->modalTitle = 'Request re-edit'.($batch ? ' — '.$batch->event_label : '');
            $this->selectedReason = 'Captions need names / places filled in';
        }

        $this->modalOpen = true;
    }

    public function closeModal(): void
    {
        $this->modalOpen = false;
        $this->targetBatchId = null;
        $this->targetAssetId = null;
        $this->selectedReason = '';
        $this->reasonNote = '';
    }

    public function confirmModalAction(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'media', 'edit');

        $photogName = app(MediaDeskService::class)->rejectOrReedit(
            $this->modalType,
            $this->targetBatchId,
            $this->targetAssetId,
            $this->selectedReason,
            $this->reasonNote,
            auth()->id(),
        );

        if ($photogName !== null) {
            $msg = match ($this->modalType) {
                'reject_photo' => '✕ Photo rejected — '.$photogName.' notified with reason',
                'reject_batch' => '✕ Batch rejected — '.$photogName.' notified with reason',
                default => '↩ Sent back — '.$photogName.' asked to fix and resend',
            };
            $this->dispatch('toast', message: $msg);
        }

        $this->closeModal();
    }

    public function handleUploads(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'media', 'create');

        $this->validate(['uploads.*' => 'image|mimes:jpg,jpeg,png,webp|max:10240']);
        $res = app(MediaUploadService::class)->storeFieldUploads($this->uploads, auth()->id());

        $this->uploads = [];
        $this->uploadDuplicates = $res['duplicates'];
        if ($this->uploadDuplicates !== []) {
            $this->dispatch('toast', message: 'Possible duplicates detected - verify before publishing');
        }
        $count = $res['count'];
        $this->dispatch('toast', message: '✓ '.$count.' photo'.($count > 1 ? 's' : '').' added to “Needs review”');
    }

    #[On('echo:photo-desk,MediaUploaded')]
    public function onMediaUploaded(array $payload): void
    {
        $this->dispatch('toast', message: 'New photo: '.($payload['title'] ?? 'upload'));
    }

    public function render(): View
    {
        $repo = app(MediaRepository::class);
        $counts = $repo->getWorkflowTabCounts();
        $fieldBatches = $this->tab === 'field' ? $repo->getPendingBatches() : null;
        $duplicateIds = ($this->tab === 'field' && $fieldBatches)
            ? $repo->duplicateFlags($fieldBatches->flatMap(fn ($b) => $b->assets->pluck('id'))->all())
            : [];

        $assets = $this->tab === 'field' ? collect([]) : $repo->paginateAssets(
            $this->tab,
            $this->search,
            $this->photographer,
            $this->category,
            $this->unattachedOnly,
            $this->sort,
        );

        return view('livewire.admin.photo-manager', [
            'counts' => $counts,
            'fieldBatches' => $fieldBatches,
            'duplicateIds' => $duplicateIds,
            'assets' => $assets,
            'photographersList' => $repo->getPhotographersList(),
            'categoriesList' => $repo->getRootCategoriesList(),
            'selected' => $this->selectedAssetId ? $repo->findWithRelations($this->selectedAssetId) : null,
        ]);
    }
}
