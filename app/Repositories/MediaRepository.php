<?php

namespace App\Repositories;

use App\Models\Category;
use App\Models\MediaAsset;
use App\Models\MediaBatch;
use App\Models\MediaReview;
use App\Models\Package;
use App\Models\Story;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MediaRepository
{
    // ─── Read Methods ───────────────────────────────────────────

    public function findById(int $id): ?MediaAsset
    {
        return MediaAsset::find($id);
    }

    public function findByPublicId(string $publicId): ?MediaAsset
    {
        return MediaAsset::where('public_id', $publicId)->first();
    }

    public function findWithRelations(int $id): ?MediaAsset
    {
        return MediaAsset::with(['category', 'photographer', 'packages', 'stories'])->find($id);
    }

    public function libraryAssets(int $limit = 24): Collection
    {
        return MediaAsset::where('status', 'library')
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();
    }

    public function getWorkflowTabCounts(): array
    {
        return [
            'all' => MediaAsset::whereNotIn('status', ['field', 'rejected', 'reedit'])->count(),
            'field' => MediaAsset::where('status', 'field')->whereNotNull('batch_id')->count(),
            'review' => MediaAsset::where(function ($q) {
                $q->where(function ($sq) {
                    $sq->where('status', 'field')->whereNull('batch_id');
                })->orWhere(function ($sq) {
                    $sq->where('status', 'library')->whereNull('approved_at');
                });
            })->count(),
            'library' => MediaAsset::where('status', 'library')->whereNotNull('approved_at')->count(),
            'packaged' => MediaAsset::whereHas('packages')->count(),
            'published' => MediaAsset::whereHas('stories', fn ($q) => $q->where('stories.status', 'published'))->count(),
            'embargo' => MediaAsset::whereNotNull('embargo_until')->where('embargo_until', '>', now())->count(),
        ];
    }

    public function paginateAssets(
        string $tab,
        string $search,
        string $photographer,
        string $category,
        bool $unattachedOnly,
        string $sort,
        int $perPage = 36,
    ): LengthAwarePaginator {
        $query = MediaAsset::with(['category', 'photographer', 'packages', 'stories']);

        // Tab conditions
        if ($tab === 'all') {
            $query->whereNotIn('status', ['field', 'rejected', 'reedit']);
        } elseif ($tab === 'review') {
            $query->where(function ($q) {
                $q->where(function ($sq) {
                    $sq->where('status', 'field')->whereNull('batch_id');
                })->orWhere(function ($sq) {
                    $sq->where('status', 'library')->whereNull('approved_at');
                });
            });
        } elseif ($tab === 'library') {
            $query->where('status', 'library')->whereNotNull('approved_at');
        } elseif ($tab === 'packaged') {
            $query->whereHas('packages');
        } elseif ($tab === 'published') {
            $query->whereHas('stories', fn ($q) => $q->where('stories.status', 'published'));
        } elseif ($tab === 'embargo') {
            $query->whereNotNull('embargo_until')->where('embargo_until', '>', now());
        }

        // Search query
        if ($search !== '') {
            $term = '%'.$search.'%';
            $query->where(function ($q) use ($term) {
                $q->where('caption', 'like', $term)
                    ->orWhere('title', 'like', $term)
                    ->orWhere('credit_line', 'like', $term)
                    ->orWhere('event_label', 'like', $term)
                    ->orWhere('location_city', 'like', $term);
            });
        }

        // Photographer filter
        if ($photographer !== 'all') {
            $query->where(function ($q) use ($photographer) {
                $q->where('credit_line', 'like', '%'.$photographer.'%')
                    ->orWhereHas('photographer', fn ($pq) => $pq->where('name', $photographer));
            });
        }

        // Category filter
        if ($category !== 'all') {
            $query->whereHas('category', fn ($cq) => $cq->where('name_en', $category)->orWhere('slug', Str::slug($category)));
        }

        // Unattached only filter
        if ($unattachedOnly) {
            $query->doesntHave('stories');
        }

        // Sorting
        if ($sort === 'dl') {
            $query->orderByDesc('download_count')->orderByDesc('id');
        } else {
            $query->orderByDesc('created_at')->orderByDesc('id');
        }

        return $query->paginate($perPage);
    }

    public function findDuplicateOf(MediaAsset $asset): ?MediaAsset
    {
        return MediaAsset::where('checksum', $asset->checksum)
            ->where('id', '!=', $asset->id)
            ->orderBy('id')
            ->first();
    }

    /**
     * @param  array<int>  $assetIds
     * @return array<int, bool>
     */
    public function duplicateFlags(array $assetIds): array
    {
        if ($assetIds === []) {
            return [];
        }
        $rows = MediaAsset::whereIn('id', $assetIds)->get(['id', 'checksum']);
        $elsewhere = MediaAsset::whereIn('checksum', $rows->pluck('checksum')->all())
            ->whereNotIn('id', $assetIds)
            ->pluck('checksum')
            ->flip();

        $flags = [];
        foreach ($rows as $r) {
            if (isset($elsewhere[$r->checksum])) {
                $flags[$r->id] = true;
            }
        }

        return $flags;
    }

    public function getPendingBatches(): Collection
    {
        return MediaBatch::with([
            'uploader',
            'assets' => fn ($q) => $q->where('status', 'field')->orderBy('id'),
        ])
            ->whereHas('assets', fn ($q) => $q->where('status', 'field'))
            ->where('status', 'pending')
            ->orderByDesc('submitted_at')
            ->get();
    }

    public function getPhotographersList(): Collection
    {
        return User::whereHas('role', fn ($q) => $q->where('name', 'like', '%Uploader%'))
            ->orWhereNotNull('name')
            ->pluck('name')
            ->unique()
            ->filter()
            ->values();
    }

    public function getRootCategoriesList(): Collection
    {
        return Category::whereNull('parent_id')->pluck('name_en')->filter()->values();
    }

    public function latestApSyncAt(): ?string
    {
        return MediaAsset::where('source', 'ap')->max('created_at');
    }

    public function apCountOnDate(string $date): int
    {
        return MediaAsset::where('source', 'ap')
            ->whereDate('created_at', $date)
            ->count();
    }

    public function totalApCount(): int
    {
        return MediaAsset::where('source', 'ap')->count();
    }

    /**
     * @return array{assets: Collection, filteredTotal: int}
     */
    public function searchApAssets(
        string $category,
        string $subCategory,
        string $tag,
        string $search,
        int $limit,
    ): array {
        $q = MediaAsset::where('source', 'ap');

        if ($category !== 'all') {
            $cat = strtolower($category);
            $q->where(function ($sub) use ($cat) {
                $sub->where('event_label', $cat)
                    ->orWhere('caption', 'like', "%{$cat}%")
                    ->orWhere('en_tags', 'like', "%{$cat}%");
            });
        }

        if ($subCategory !== 'all') {
            $sub = $subCategory;
            $q->where(function ($query) use ($sub) {
                $query->where('location_city', 'like', "%{$sub}%")
                    ->orWhere('location_country', 'like', "%{$sub}%")
                    ->orWhere('en_tags', 'like', "%{$sub}%");
            });
        }

        if ($tag !== '') {
            $t = trim($tag);
            $q->where(function ($query) use ($t) {
                $query->where('en_tags', 'like', "%{$t}%")
                    ->orWhere('caption', 'like', "%{$t}%");
            });
        }

        if ($search !== '') {
            $s = trim($search);
            $q->where(function ($query) use ($s) {
                $query->where('title', 'like', "%{$s}%")
                    ->orWhere('caption', 'like', "%{$s}%")
                    ->orWhere('location_city', 'like', "%{$s}%")
                    ->orWhere('location_country', 'like', "%{$s}%")
                    ->orWhere('event_label', 'like', "%{$s}%");
            });
        }

        $filteredTotal = (clone $q)->count();
        $assets = $q->orderByDesc('captured_at')->orderByDesc('created_at')->take($limit)->get();

        return [
            'assets' => $assets,
            'filteredTotal' => $filteredTotal,
        ];
    }

    public function incrementDownloadCount(MediaAsset $asset): void
    {
        $asset->increment('download_count');
    }

    // ─── Write Methods ─────────────────────────────────────────

    public function create(array $data): MediaAsset
    {
        return MediaAsset::create($data);
    }

    public function update(MediaAsset $asset, array $data): MediaAsset
    {
        $asset->update($data);

        return $asset->refresh();
    }

    public function bulkUpdateStatus(array $ids, string $status, ?int $approvedBy = null): int
    {
        $data = ['status' => $status];
        if ($status === 'library') {
            $data['approved_at'] = now();
            $data['approved_by'] = $approvedBy;
        }

        return MediaAsset::whereIn('id', $ids)
            ->where(function ($q) {
                $q->where('status', 'field')->orWhereNull('approved_at');
            })
            ->update($data);
    }

    public function syncPackages(int $assetId, ?string $packageName): void
    {
        DB::table('package_media')->where('asset_id', $assetId)->delete();
        if ($packageName && $packageName !== '—') {
            $pkgCode = $packageName === 'Exclusive' ? 'PREMIUM-BUNDLE' : 'STANDARD-NEWS';
            $pkg = Package::where('code', $pkgCode)->first();
            if ($pkg) {
                DB::table('package_media')->insert([
                    'package_id' => $pkg->id,
                    'asset_id' => $assetId,
                    'added_at' => now(),
                ]);
            }
        }
    }

    public function bulkSyncPackages(array $assetIds, string $packageName): void
    {
        $pkgCode = $packageName === 'Exclusive' ? 'PREMIUM-BUNDLE' : 'STANDARD-NEWS';
        $pkg = Package::where('code', $pkgCode)->first();
        if (! $pkg) {
            return;
        }

        foreach ($assetIds as $assetId) {
            DB::table('package_media')->updateOrInsert(
                ['package_id' => $pkg->id, 'asset_id' => $assetId],
                ['added_at' => now()]
            );
        }
    }

    public function createReview(array $data): MediaReview
    {
        return MediaReview::create($data);
    }

    public function linkToStory(int $storyId, int $assetId, string $role = 'featured'): void
    {
        DB::table('story_media')->updateOrInsert(
            ['story_id' => $storyId, 'asset_id' => $assetId],
            ['role' => $role, 'sort_order' => 1]
        );
    }

    public function findBatch(int $batchId): ?MediaBatch
    {
        return MediaBatch::find($batchId);
    }

    public function findBatchWithAssets(int $batchId): ?MediaBatch
    {
        return MediaBatch::with('assets')->find($batchId);
    }

    public function getAssetsByIds(array $ids): Collection
    {
        return MediaAsset::whereIn('id', $ids)->get();
    }

    public function clientUsageForAsset(int $assetId, int $limit = 5): array
    {
        return DB::table('downloads')
            ->join('clients', 'clients.id', '=', 'downloads.client_id')
            ->where('downloads.item_type', 'media')
            ->where('downloads.item_id', $assetId)
            ->groupBy('clients.id', 'clients.name')
            ->orderByDesc('cnt')
            ->limit($limit)
            ->get(['clients.name', DB::raw('count(*) as cnt')])
            ->map(fn ($r) => [(string) $r->name, (int) $r->cnt])
            ->all();
    }

    public function findStoryByHeadline(string $query): ?Story
    {
        return Story::where('headline', 'like', '%'.$query.'%')->first();
    }

    public function updateBatch(MediaBatch $batch, array $data): MediaBatch
    {
        $batch->update($data);

        return $batch;
    }
}
