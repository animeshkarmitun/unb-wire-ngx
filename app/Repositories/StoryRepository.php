<?php

namespace App\Repositories;

use App\Models\Category;
use App\Models\MediaAsset;
use App\Models\Story;
use App\Models\StoryEvent;
use App\Models\StoryNote;
use App\Models\StoryVersion;
use App\Models\Tag;
use App\Services\StoryFilterService;
use App\Support\StoryFilter;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StoryRepository
{
    public function __construct(private ?StoryFilterService $filters = null) {}

    private function filterService(): StoryFilterService
    {
        return $this->filters ??= app(StoryFilterService::class);
    }

    // ─── Read Methods ───────────────────────────────────────────

    public function filteredList(StoryFilter $f, int $perPage = 15): LengthAwarePaginator
    {
        return $this->sorted($this->filterService()->filter(Story::query(), $f), $f)
            ->with(['category', 'subCategory', 'owner.role', 'assignedEditor', 'lockedBy', 'notes.user.role'])
            ->paginate($perPage);
    }

    public function filteredIds(StoryFilter $f, int $perPage = 15): array
    {
        return $this->sorted($this->filterService()->filter(Story::query(), $f), $f)
            ->paginate($perPage)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->toArray();
    }

    public function filteredCount(StoryFilter $f): int
    {
        return $this->filterService()->filter(Story::query(), $f)->count();
    }

    public function findWithDetails(int $id): ?Story
    {
        return Story::with([
            'category', 'subCategory', 'owner.role',
            'assignedEditor', 'lockedBy', 'notes.user.role', 'events.actor',
        ])->find($id);
    }

    public function findWithAllRelations(int $id): ?Story
    {
        return Story::with([
            'category', 'subCategory', 'owner.role',
            'assignedEditor', 'creator', 'tags', 'media',
            'versions.creator', 'notes.user', 'events.actor',
            'deliveries',
        ])->find($id);
    }

    public function findByPublicId(string $publicId): ?Story
    {
        return Story::with(['category', 'tags', 'media'])
            ->where('public_id', $publicId)
            ->first();
    }

    public function findByPublicIdOrFail(string $publicId): Story
    {
        return Story::where('public_id', $publicId)->firstOrFail();
    }

    public function findWithAllRelationsByPublicId(string $publicId): Story
    {
        return Story::with([
            'category', 'subCategory', 'owner.role',
            'assignedEditor', 'creator', 'tags', 'media',
            'versions.creator', 'notes.user', 'events.actor',
            'deliveries',
        ])->where('public_id', $publicId)->firstOrFail();
    }

    public function latestEditableStory(): ?Story
    {
        return Story::whereIn('status', ['draft', 'in_review'])->latest()->first();
    }

    /**
     * @param  iterable<int, int|string>  $ids
     * @return array<int|string, string>
     */
    public function publicIdsByIds(iterable $ids): array
    {
        $idList = collect($ids)->filter()->unique()->values()->all();
        if ($idList === []) {
            return [];
        }

        return Story::whereIn('id', $idList)->pluck('public_id', 'id')->all();
    }

    public function findPublishedByPublicId(string $publicId): ?Story
    {
        return Story::with(['category', 'tags', 'media'])
            ->where('public_id', $publicId)
            ->where('status', 'published')
            ->first();
    }

    public function findOrFail(int $id): Story
    {
        return Story::with(['category'])->findOrFail($id);
    }

    public function findWithMinimal(int $id): ?Story
    {
        return Story::find($id);
    }

    public function lastCategoryIdForOwner(int $ownerId): ?int
    {
        $val = Story::where('owner_id', $ownerId)->latest('id')->value('category_id');

        return $val ? (int) $val : null;
    }

    public function internalNotes(int $storyId): Collection
    {
        return StoryNote::with('user.role')
            ->where('story_id', $storyId)
            ->where('is_internal', true)
            ->orderBy('created_at')
            ->get();
    }

    public function findMany(array $ids): Collection
    {
        return Story::with(['category'])->whereIn('id', $ids)->get();
    }

    public function statusCounts(string $language): array
    {
        $counts = Story::where('language', $language)
            ->groupBy('status')
            ->selectRaw('status, count(*) as c')
            ->pluck('c', 'status');

        return [
            'all' => (int) $counts->sum(),
            'published' => (int) ($counts['published'] ?? 0),
            'draft' => (int) ($counts['draft'] ?? 0),
            'in_review' => (int) ($counts['in_review'] ?? 0),
            'changes_requested' => (int) ($counts['changes_requested'] ?? 0),
        ];
    }

    public function recentPublished(int $limit = 4, int $fallbackDays = 30): Collection
    {
        $stories = Story::with(['category', 'tags', 'owner', 'deliveries'])
            ->whereIn('status', ['published', 'approved'])
            ->latest('published_at')
            ->limit($limit)
            ->get();

        if ($stories->count() < $limit) {
            $fallback = Story::with(['category', 'tags', 'owner', 'deliveries'])
                ->whereNotIn('id', $stories->pluck('id'))
                ->latest('updated_at')
                ->limit($limit - $stories->count())
                ->get();
            $stories = $stories->concat($fallback);
        }

        return $stories;
    }

    public function countByStatus(string $status): int
    {
        return Story::where('status', $status)->count();
    }

    public function countByDateAndStatus(Carbon $date, string $status = 'published'): int
    {
        return Story::whereBetween('published_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
            ->where('status', $status)
            ->count();
    }

    public function countExclusive(Carbon $date): int
    {
        return Story::whereBetween('published_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
            ->where('status', 'published')
            ->where(function ($q) {
                $q->where('is_breaking', true)
                    ->orWhereIn('priority', ['urgent', 'flash'])
                    ->orWhereHas('tags', function ($t) {
                        $t->where('name', 'exclusive')->orWhere('slug', 'exclusive');
                    });
            })
            ->count();
    }

    public function headlines(string $language, int $limit = 6): Collection
    {
        return Story::where('status', 'published')
            ->where('language', $language)
            ->latest('published_at')
            ->limit($limit)
            ->pluck('headline');
    }

    public function relatedStories(int $storyId, ?int $categoryId, int $limit = 3): Collection
    {
        $related = Story::with(['category', 'media'])
            ->where('id', '!=', $storyId)
            ->where('status', 'published')
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
            ->latest('published_at')
            ->limit($limit)
            ->get();

        if ($related->count() < $limit) {
            $fallback = Story::with(['category', 'media'])
                ->where('id', '!=', $storyId)
                ->where('status', 'published')
                ->whereNotIn('id', $related->pluck('id'))
                ->latest('published_at')
                ->limit($limit - $related->count())
                ->get();

            $related = $related->concat($fallback);
        }

        return $related;
    }

    public function latestRail(string $language, int $limit = 5, ?int $excludeId = null): Collection
    {
        return Story::with(['category', 'media'])
            ->where('status', 'published')
            ->where('language', $language)
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->latest('published_at')
            ->limit($limit)
            ->get();
    }

    public function exportQuery(StoryFilter $f): Collection
    {
        return $this->sorted($this->filterService()->filter(Story::query(), $f), $f)
            ->with(['category', 'subCategory', 'owner'])
            ->get();
    }

    // ─── Wire Feed Methods ─────────────────────────────────────

    public function heroStory(string $language, string $search = '', string $activeCategory = 'all'): ?Story
    {
        $query = Story::with(['category', 'media'])
            ->where('status', 'published')
            ->where('language', $language);

        if (! empty($search)) {
            $term = '%'.$search.'%';
            $query->where(function ($q) use ($term) {
                $q->where('headline', 'like', $term)
                    ->orWhere('body_text', 'like', $term);
            });
        }

        if ($activeCategory !== 'all') {
            $query->where(function ($q) use ($activeCategory) {
                if (is_numeric($activeCategory)) {
                    $q->where('category_id', (int) $activeCategory);
                } else {
                    $q->whereHas('category', fn ($c) => $c->where('slug', $activeCategory));
                }
            });
        } else {
            $breaking = (clone $query)->where('is_breaking', true)->latest('published_at')->first();
            if ($breaking) {
                return $breaking;
            }
        }

        return $query->latest('published_at')->first();
    }

    public function publishedByCategory(string $language, int $categoryId, ?int $excludeId = null, int $limit = 8): Collection
    {
        return Story::with(['category', 'media'])
            ->where('status', 'published')
            ->where('language', $language)
            ->where('category_id', $categoryId)
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->latest('published_at')
            ->limit($limit)
            ->get();
    }

    public function publishedByCategorySlug(string $language, string $categorySlug, ?int $excludeId = null, int $limit = 8): Collection
    {
        $category = Category::where('slug', $categorySlug)->first();
        if (! $category) {
            return collect();
        }

        return $this->publishedByCategory($language, $category->id, $excludeId, $limit);
    }

    public function publishedFeed(string $language, ?int $excludeId = null, int $limit = 8): Collection
    {
        return Story::with(['category', 'media'])
            ->where('status', 'published')
            ->where('language', $language)
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->latest('published_at')
            ->limit($limit)
            ->get();
    }

    // ─── Write Methods ─────────────────────────────────────────

    public function create(array $data): Story
    {
        return Story::create($data);
    }

    public function update(Story $story, array $data): Story
    {
        $story->update($data);

        return $story->refresh();
    }

    public function delete(int $id): bool
    {
        return Story::findOrFail($id)->delete();
    }

    public function deleteMany(array $ids): int
    {
        return Story::whereIn('id', $ids)->delete();
    }

    public function createVersion(Story $story, array $snapshot, int $actorId): StoryVersion
    {
        return $story->versions()->create([
            'version' => $story->version,
            'snapshot' => $snapshot,
            'created_by' => $actorId,
            'created_at' => now(),
        ]);
    }

    public function createEvent(Story $story, array $eventData): StoryEvent
    {
        return $story->events()->create($eventData);
    }

    public function createNote(Story $story, array $noteData): StoryNote
    {
        return $story->notes()->create($noteData);
    }

    public function syncTags(Story $story, array $tagNames): void
    {
        if (empty($tagNames)) {
            $story->tags()->sync([]);

            return;
        }

        $tagIds = [];
        foreach ($tagNames as $tName) {
            $slug = Str::slug($tName);
            $tagObj = Tag::firstOrCreate(['name' => $tName], ['slug' => $slug ?: Str::random(8)]);
            $tagIds[] = $tagObj->id;
        }
        $story->tags()->sync($tagIds);
    }

    public function syncMedia(int $storyId, ?int $featuredMediaId, ?string $featuredCaption, array $attachedMedia): void
    {
        DB::table('story_media')->where('story_id', $storyId)->delete();

        if ($featuredMediaId) {
            DB::table('story_media')->insert([
                'story_id' => $storyId,
                'asset_id' => $featuredMediaId,
                'role' => 'featured',
                'sort_order' => 0,
                'caption_override' => $featuredCaption ?: null,
            ]);
        }

        foreach ($attachedMedia as $idx => $att) {
            if ($att['id'] === $featuredMediaId) {
                continue;
            }
            DB::table('story_media')->insert([
                'story_id' => $storyId,
                'asset_id' => $att['id'],
                'role' => (($att['role'] ?? '') === 'body') ? 'body' : 'inline',
                'sort_order' => $idx + 1,
                'caption_override' => $att['cap'] ?: null,
            ]);
        }
    }

    public function getAttachedMedia(int $storyId): Collection
    {
        // Eloquent models (not stdClass rows) so consumers can call model
        // helpers like MediaAsset::staffUrl() (COS-74 regression fix).
        // withTrashed: attached media stays visible even if later soft-deleted.
        return MediaAsset::withTrashed()
            ->join('story_media', 'story_media.asset_id', '=', 'media_assets.id')
            ->where('story_media.story_id', $storyId)
            ->orderBy('story_media.sort_order')
            ->select('media_assets.*', 'story_media.role', 'story_media.caption_override')
            ->get();
    }

    // ─── Private Helpers ───────────────────────────────────────

    private function sorted(Builder $query, StoryFilter $f): Builder
    {
        $dir = $f->sortDir;
        switch ($f->sortField) {
            case 'title':
                $query->orderBy('headline', $dir);
                break;
            case 'category':
                $query->orderBy(
                    Category::query()->select('name_en')->whereColumn('categories.id', 'stories.category_id'),
                    $dir
                );
                break;
            case 'published':
                $query->orderByRaw('published_at IS NULL asc')->orderBy('published_at', $dir);
                break;
            case 'views':
                $query->orderBy('view_count', $dir);
                break;
            case 'status':
                $query->orderBy('status', $dir);
                break;
            default:
                $query->orderByDesc('updated_at');
        }

        return $query->orderByDesc('id');
    }
}
