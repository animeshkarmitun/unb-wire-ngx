<?php

namespace App\Livewire\Admin;

use App\Repositories\MediaRepository;
use App\Repositories\StoryRepository;
use App\Services\RbacService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Component;

class ApPhotoManager extends Component
{
    public const CATEGORIES = [
        'all' => 'All categories',
        'world' => 'World',
        'politics' => 'Politics',
        'business' => 'Business',
        'sports' => 'Sports',
        'tech' => 'Tech',
        'entertainment' => 'Entertainment',
        'lifestyle' => 'Lifestyle',
        'health' => 'Health',
        'science' => 'Science',
        'environment' => 'Environment',
        'weather' => 'Weather',
        'election' => 'Election',
    ];

    public const SUB_CATEGORIES = [
        'all' => 'All sub categories',
        'Asia' => 'Asia',
        'Europe' => 'Europe',
        'Americas' => 'Americas',
        'Middle East' => 'Middle East',
    ];

    // Filters
    public string $search = '';

    public string $category = 'all';

    public string $subCategory = 'all';

    public string $tag = '';

    public int $perPage = 11;

    // Lightbox & Modal state
    public ?int $selectedId = null;

    public bool $showSyncLog = false;

    public array $attachedIds = [];

    public bool $isSyncing = false;

    // COS-72: honest state — derived from real data in mount(), never a
    // hardcoded time (the old '9:14 PM' default rendered in the future).
    public string $lastSyncTime = 'never';

    public int $todaySyncCount = 0;

    protected $queryString = [
        'search' => ['except' => ''],
        'category' => ['except' => 'all'],
    ];

    public function mount(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'media', 'view');
        $this->refreshSyncStatus();
    }

    /**
     * COS-72: "Last synced" reflects the newest AP-source asset (Dhaka time),
     * or 'never' when the AP wire is not connected.
     */
    private function refreshSyncStatus(): void
    {
        $mediaRepo = app(MediaRepository::class);
        $last = $mediaRepo->latestApSyncAt();
        $this->lastSyncTime = $last
            ? Carbon::parse($last)->setTimezone('Asia/Dhaka')->format('g:i A')
            : 'never';
        $this->todaySyncCount = $mediaRepo->apCountOnDate(now()->toDateString());
    }

    public function updatedSearch(): void
    {
        $this->perPage = 11;
    }

    public function updatedCategory(): void
    {
        $this->perPage = 11;
    }

    public function updatedSubCategory(): void
    {
        $this->perPage = 11;
    }

    public function setCategory(string $cat): void
    {
        $this->category = $cat;
        $this->perPage = 11;
    }

    public function resetFilters(): void
    {
        $this->search = '';
        $this->category = 'all';
        $this->subCategory = 'all';
        $this->tag = '';
        $this->perPage = 11;
    }

    public function loadMore(): void
    {
        $this->perPage += 5;
    }

    public function openLightbox(int $id): void
    {
        $this->selectedId = $id;
    }

    public function closeLightbox(): void
    {
        $this->selectedId = null;
    }

    public function attachToStory(int $assetId, ?int $storyId = null): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'media', 'edit');

        $mediaRepo = app(MediaRepository::class);
        $asset = $mediaRepo->findById($assetId);
        if (! $asset) {
            return;
        }

        $storyRepo = app(StoryRepository::class);
        $story = $storyId
            ? $storyRepo->findWithMinimal($storyId)
            : $storyRepo->latestEditableStory();

        if ($story) {
            $story->media()->syncWithoutDetaching([
                $asset->id => ['role' => 'featured', 'sort_order' => 0],
            ]);
        }

        if ($asset->status !== 'library') {
            $mediaRepo->update($asset, ['status' => 'library']);
        }

        $this->attachedIds[$assetId] = true;
        $this->dispatch('toast', message: 'AP photo attached to story draft');
    }

    public function downloadOriginal(int $assetId): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'media', 'view');

        $mediaRepo = app(MediaRepository::class);
        $asset = $mediaRepo->findById($assetId);
        if ($asset) {
            $mediaRepo->incrementDownloadCount($asset);
            $this->dispatch('toast', message: 'Downloading original AP photo: '.Str::limit($asset->caption ?: $asset->title, 35));
        }
    }

    public function syncNow(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'media', 'edit');

        // COS-72: honest state — no AP partner integration is connected yet,
        // so nothing is synced and the last-synced time stays real.
        $this->dispatch('toast', message: 'AP feed not configured - add partner credentials to enable sync');
    }

    public function toggleSyncLog(): void
    {
        $this->showSyncLog = ! $this->showSyncLog;
    }

    public function render(): View
    {
        $mediaRepo = app(MediaRepository::class);
        $search = $mediaRepo->searchApAssets(
            $this->category,
            $this->subCategory,
            $this->tag,
            $this->search,
            $this->perPage,
        );
        $assets = $search['assets'];
        $filteredTotal = $search['filteredTotal'];
        $totalApCount = $mediaRepo->totalApCount();

        $visibleCount = $assets->count();
        $remainingCount = max(0, $filteredTotal - $visibleCount);

        $selected = $this->selectedId ? $mediaRepo->findById($this->selectedId) : null;

        $syncLogs = [];

        return view('livewire.admin.ap-photo-manager', [
            'assets' => $assets,
            'selected' => $selected,
            'visibleCount' => $visibleCount,
            'totalApCount' => $totalApCount,
            'remainingCount' => $remainingCount,
            'syncLogs' => $syncLogs,
            'categories' => self::CATEGORIES,
            'subCategories' => self::SUB_CATEGORIES,
        ]);
    }
}
