<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ClientPackage;
use App\Models\MediaAsset;
use App\Models\Story;
use App\Repositories\StoryRepository;
use App\Services\Billing\QuotaService;
use App\Services\Delivery\MediaEntitlementService;
use App\Services\Download\DownloadGateService;
use App\Services\Media\PresignedUrlService;
use App\Services\Search\EntitlementResolver;
use App\Services\Search\TenantTokenIssuer;
use App\Support\FeedCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class PortalController extends Controller
{
    public function __construct(
        private StoryRepository $stories,
        private EntitlementResolver $entitlementResolver,
    ) {}

    public function searchToken(Request $request, TenantTokenIssuer $issuer): JsonResponse
    {
        $client = $request->attributes->get('client');
        $data = $issuer->issueFor($client);

        return response()->json($data);
    }

    public function feed(Request $request): JsonResponse
    {
        $client = $request->attributes->get('client');
        $key = FeedCache::portalKey($client->id, md5($request->fullUrl()));

        $result = Cache::flexible($key, [FeedCache::FRESH, FeedCache::STALE], function () use ($request, $client) {
            $q = Story::with(['category', 'tags', 'media'])->where('status', 'published');

            $ent = $this->entitlementResolver->forClient($client);
            if (empty($ent['languages'])) {
                $q->whereRaw('1 = 0');
            } else {
                $q->whereIn('language', $ent['languages']);
                if (! empty($ent['category_ids'])) {
                    $q->whereIn('category_id', $ent['category_ids']);
                }
            }

            if ($request->filled('category') && $request->query('category') !== 'All') {
                $cat = (string) $request->query('category');
                $q->whereHas('category', fn ($c) => $c->where('name_en', $cat)->orWhere('slug', Str::slug($cat)));
            }
            if ($request->filled('language') && in_array($request->query('language'), ['en', 'bn'], true)) {
                $q->where('language', $request->query('language'));
            }
            if ($request->boolean('is_breaking')) {
                $q->where('is_breaking', true);
            }
            if ($request->filled('search')) {
                $term = '%'.$request->query('search').'%';
                $operator = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $q->where(fn ($sub) => $sub->where('headline', $operator, $term)
                    ->orWhere('brief', $operator, $term)
                    ->orWhere('body_text', $operator, $term));
            }
            if ($request->filled('since_minutes')) {
                $mins = max(1, min(10080, (int) $request->query('since_minutes')));
                $q->where('published_at', '>=', now()->subMinutes($mins));
            }
            if ($request->filled('media')) {
                $mediaFilter = (string) $request->query('media');
                if ($mediaFilter === 'photo') {
                    $q->whereHas('media', fn ($m) => $m->whereIn('kind', ['photo', 'image']));
                } elseif ($mediaFilter === 'video') {
                    $q->whereHas('media', fn ($m) => $m->where('kind', 'video'));
                } elseif ($mediaFilter === 'text') {
                    $q->whereDoesntHave('media');
                }
            }

            $sortDir = $request->query('sort') === 'old' ? 'asc' : 'desc';

            $page = max(1, (int) $request->query('page', 1));
            $limit = min(100, max(1, (int) $request->query('limit', $request->query('per_page', 20))));

            $total = (clone $q)->count();
            $lastPage = max(1, (int) ceil($total / $limit));

            // COS-79: batch-resolve per-asset media entitlements for this page.
            $mediaSvc = app(MediaEntitlementService::class);
            $presigned = app(PresignedUrlService::class);
            $stories = $q->orderBy('published_at', $sortDir)
                ->orderBy('id', $sortDir)
                ->forPage($page, $limit)
                ->get();

            $linked = $mediaSvc->linkedPackageIds($stories->flatMap->media->pluck('id')->unique()->all());
            $activeIds = $mediaSvc->activePackageIds($client);

            $stories = $stories->map(fn ($s) => self::formatStoryList($s, $mediaSvc, $linked, $activeIds, $ent, $client, $presigned));

            return [
                'data' => $stories,
                'meta' => [
                    'current_page' => $page,
                    'last_page' => $lastPage,
                    'per_page' => $limit,
                    'total' => $total,
                ],
            ];
        });

        return response()->json([
            'data' => $result['data'],
            'meta' => $result['meta'],
        ])->header('Cache-Control', 'private, max-age=60');
    }

    public function context(Request $request, QuotaService $quotaSvc): JsonResponse
    {
        $client = $request->attributes->get('client');

        $activeSubs = ClientPackage::currentlyActive()
            ->where('client_id', $client->id)
            ->with('package')
            ->get();
        $activeSub = $activeSubs->first(fn (ClientPackage $cp) => ! ($cp->package?->isAddon() ?? false))
            ?? $activeSubs->first();

        $notes = is_string($client->notes) ? json_decode($client->notes, true) : (is_array($client->notes) ? $client->notes : []);
        $usage = $quotaSvc->getUsage($client);

        $initials = collect(explode(' ', $client->name))
            ->map(fn ($w) => strtoupper(substr($w, 0, 1)))
            ->take(2)
            ->implode('');

        return response()->json([
            'client' => [
                'name' => $client->name,
                'initials' => $initials,
                'tier' => $activeSub?->package?->name,
                'renews_at' => $activeSub?->ends_at?->format('Y-m-d'),
                'stories_quota' => $usage['stories_quota'],
                'stories_used' => $usage['stories_used'],
                'media_quota' => $usage['media_quota'],
                'media_used' => $usage['media_used'],
            ],
            'saved_searches' => $notes['saved_searches'] ?? [],
            'features' => [
                'ftp_delivery' => (bool) config('unb.features.ftp_delivery', false),
            ],
        ]);
    }

    public function show(Request $request, string $publicId): JsonResponse
    {
        $client = $request->attributes->get('client');
        $key = 'portal:story:'.FeedCache::epoch().':'.$client->id.':'.$publicId;

        $payload = Cache::flexible($key, [FeedCache::FRESH, FeedCache::STALE], function () use ($publicId, $client) {
            $s = $this->stories->findPublishedByPublicId($publicId);

            if (! $s) {
                return ['error' => 'Story not found', 'status' => 404];
            }

            $ent = $this->entitlementResolver->forClient($client);
            if (empty($ent['languages']) || ! in_array($s->language, $ent['languages'], true)) {
                return ['error' => 'Story not found', 'status' => 404];
            }
            if (! empty($ent['category_ids']) && ! in_array($s->category_id, $ent['category_ids'])) {
                return ['error' => 'Story not found', 'status' => 404];
            }

            // COS-79: filter per-asset media entitlements for this client.
            $mediaSvc = app(MediaEntitlementService::class);
            $presigned = app(PresignedUrlService::class);
            $linked = $mediaSvc->linkedPackageIds($s->media->pluck('id')->unique()->all());
            $activeIds = $mediaSvc->activePackageIds($client);

            return ['data' => self::formatStoryDetail($s, $mediaSvc, $linked, $activeIds, $ent, $client, $presigned), 'status' => 200];
        });

        return response()->json(
            isset($payload['data']) ? ['data' => $payload['data']] : ['error' => $payload['error'] ?? 'Story not found'],
            $payload['status'] ?? 404
        )->header('Cache-Control', 'private, max-age=60');
    }

    public function download(Request $request, string $publicId, DownloadGateService $gateService): Response
    {
        $story = $this->stories->findPublishedByPublicId($publicId);

        if (! $story) {
            return response()->json(['error' => 'Story not found'], 404);
        }

        $client = $request->attributes->get('client');
        if (! $client) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $clientUser = $request->attributes->get('clientUser');
        $format = (string) $request->query('format', 'json');

        try {
            $output = $gateService->downloadStory($story, $client, $clientUser?->id, $format);

            return response($output->content, 200, [
                'Content-Type' => $output->contentType,
                'Content-Disposition' => "attachment; filename=\"{$output->filename}\"",
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (AccessDeniedHttpException $e) {
            return response()->json(['error' => $e->getMessage()], 403);
        }
    }

    public function media(Request $request, PresignedUrlService $presigned): JsonResponse
    {
        $client = $request->attributes->get('client');
        $page = max(1, (int) $request->query('page', 1));
        $limit = min(100, max(1, (int) $request->query('limit', $request->query('per_page', 24))));

        $ent = $this->entitlementResolver->forClient($client);
        $mediaSvc = app(MediaEntitlementService::class);
        $activeIds = $mediaSvc->activePackageIds($client);

        if ($activeIds === [] || (is_array($ent['media_kinds']) && $ent['media_kinds'] === [])) {
            return response()->json([
                'data' => [],
                'meta' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => $limit,
                    'total' => 0,
                ],
            ])->header('Cache-Control', 'private, max-age=30');
        }

        $q = MediaAsset::clientVisible()->with([
            'category',
            'photographer',
            'stories' => fn ($sq) => $sq->where('status', 'published')
                ->select('stories.id', 'stories.public_id', 'stories.headline'),
        ]);

        if (is_array($ent['media_kinds'])) {
            $q->whereIn('kind', $ent['media_kinds']);
        }
        if (! empty($ent['category_ids'])) {
            $q->where(fn ($sub) => $sub->whereNull('category_id')->orWhereIn('category_id', $ent['category_ids']));
        }

        // Enforce package add-on gating in the query so pagination totals remain accurate.
        $q->where(function ($sub) use ($activeIds) {
            $sub->whereDoesntHave('packages')
                ->orWhereHas('packages', fn ($pq) => $pq->whereIn('packages.id', $activeIds));
        });

        $source = strtolower((string) $request->query('source', ''));
        if ($source === 'ap') {
            $q->whereRaw("(LOWER(COALESCE(source, '')) LIKE '%ap%' OR LOWER(COALESCE(credit_line, '')) LIKE '%ap%')");
        } elseif ($source === 'unb') {
            $q->whereRaw("NOT (LOWER(COALESCE(source, '')) LIKE '%ap%' OR LOWER(COALESCE(credit_line, '')) LIKE '%ap%')");
        }

        $kind = strtolower((string) $request->query('kind', ''));
        if ($kind === 'photo') {
            $q->whereIn('kind', ['photo', 'image']);
        } elseif ($kind === 'video') {
            $q->where('kind', 'video');
        }

        if ($request->filled('category') && $request->query('category') !== 'All') {
            $cat = (string) $request->query('category');
            $q->whereHas('category', fn ($c) => $c->where('name_en', $cat)->orWhere('slug', Str::slug($cat)));
        }

        if ($request->filled('since_days')) {
            $days = max(1, min(365, (int) $request->query('since_days')));
            $q->where('created_at', '>=', now()->subDays($days));
        }

        if ($request->filled('search')) {
            $term = '%'.$request->query('search').'%';
            $operator = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $q->where(fn ($sub) => $sub->where('caption', $operator, $term)
                ->orWhere('title', $operator, $term)
                ->orWhere('credit_line', $operator, $term)
                ->orWhere('location_city', $operator, $term)
                ->orWhere('location_country', $operator, $term));
        }

        $sort = (string) $request->query('sort', 'new');
        if ($sort === 'popular') {
            $q->orderByDesc('download_count')->orderByDesc('created_at');
        } elseif ($sort === 'old') {
            $q->orderBy('created_at', 'asc')->orderBy('id', 'asc');
        } else {
            $q->orderByDesc('created_at')->orderByDesc('id');
        }

        $total = (clone $q)->count();
        $lastPage = max(1, (int) ceil($total / $limit));

        $assets = $q->forPage($page, $limit)->get();
        $linked = $mediaSvc->linkedPackageIds($assets->pluck('id')->all());
        $visibleAssets = $mediaSvc->visibleMediaForWithLinks($client, $assets, $linked, $activeIds, $ent);

        $data = collect($visibleAssets)->map(function (MediaAsset $m) use ($presigned) {
            $sourceStr = strtolower((string) ($m->source ?? ''));
            $creditStr = strtolower((string) ($m->credit_line ?? ''));
            $src = (str_contains($sourceStr, 'ap') || str_contains($creditStr, 'ap')) ? 'ap' : 'unb';
            $urls = self::signedMediaUrls($m, $presigned);
            $story = $m->stories->first();
            $loc = trim(implode(', ', array_filter([$m->location_city, $m->location_country])));
            $dim = ($m->width && $m->height)
                ? "{$m->width} × {$m->height}"
                : (($m->kind === 'video' && $m->duration_ms) ? gmdate('i:s', (int) round($m->duration_ms / 1000)) : 'Original');

            return [
                'public_id' => $m->public_id,
                'src' => $src,
                'type' => $m->kind === 'video' ? 'video' : 'photo',
                'cap' => $m->caption ?: ($m->title ?: 'UNB Media'),
                'credit' => $m->credit_line ?: ($src === 'ap' ? 'Photo: AP' : 'Photo: UNB'),
                'by' => $m->photographer?->name ?: ($m->credit_line ?: 'UNB'),
                'date' => ($m->captured_at ?? $m->created_at)?->toIso8601String(),
                'loc' => $loc,
                'dim' => $dim,
                'cat' => $m->category?->name_en ?? 'Bangladesh',
                'ent' => 'inc',
                'download_count' => (int) $m->download_count,
                'thumb_url' => $urls['thumb_url'],
                'preview_url' => $urls['preview_url'],
                'story_public_id' => $story?->public_id,
                'story_headline' => $story?->headline,
            ];
        })->values()->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $limit,
                'total' => $total,
            ],
        ])->header('Cache-Control', 'private, max-age=30');
    }

    /**
     * @return array{thumb_url: ?string, preview_url: ?string}
     */
    private static function signedMediaUrls(MediaAsset $m, PresignedUrlService $presigned): array
    {
        $derivatives = is_array($m->derivatives) ? $m->derivatives : [];

        $thumbVariant = null;
        if (! empty($derivatives['thumb'])) {
            $thumbVariant = 'thumb';
        } elseif (! empty($derivatives['small'])) {
            $thumbVariant = 'small';
        } elseif (! empty($derivatives['medium'])) {
            $thumbVariant = 'medium';
        } elseif ($m->kind !== 'video' && ! empty($m->original_path)) {
            $thumbVariant = 'original';
        }

        $previewVariant = null;
        if ($m->kind === 'video') {
            $previewVariant = ! empty($derivatives['thumb']) ? 'thumb' : null;
        } elseif (! empty($derivatives['large'])) {
            $previewVariant = 'large';
        } elseif (! empty($derivatives['medium'])) {
            $previewVariant = 'medium';
        } elseif (! empty($m->original_path)) {
            $previewVariant = 'original';
        }

        $sign = static function (?string $variant) use ($m, $presigned): ?string {
            if ($variant === null) {
                return null;
            }
            try {
                return $presigned->forAsset($m, $variant, 15);
            } catch (\Throwable) {
                return null;
            }
        };

        $thumbUrl = $sign($thumbVariant);
        $previewUrl = $previewVariant === $thumbVariant ? $thumbUrl : $sign($previewVariant);

        return [
            'thumb_url' => $thumbUrl,
            'preview_url' => $previewUrl,
        ];
    }

    private static function formatStoryList(
        $s,
        ?MediaEntitlementService $mediaSvc = null,
        array $linked = [],
        array $activeIds = [],
        ?array $entitlement = null,
        ?Client $client = null,
        ?PresignedUrlService $presigned = null,
    ): array {
        $media = collect($s->media);
        if ($mediaSvc !== null && $client !== null) {
            // COS-79: per-asset entitlements — package-linked assets require an
            // active linked package; embargo/body-role rules remain. Batched
            // link and entitlement data avoid per-story queries across feed pages.
            $allowed = collect($mediaSvc->visibleMediaForWithLinks(
                $client,
                $media,
                $linked,
                $activeIds,
                $entitlement
            ))->pluck('id')->all();

            $media = $media->filter(fn ($m) => in_array($m->id, $allowed, true) || $m->pivot?->role === 'body');
        }

        $presigned ??= app(PresignedUrlService::class);

        return [
            'public_id' => $s->public_id,
            'headline' => $s->headline,
            'sub_head' => $s->sub_head,
            'brief' => $s->brief,
            'category' => $s->category->name_en ?? 'General',
            'language' => $s->language,
            'published_at' => $s->published_at?->toIso8601String(),
            // COS-77: clients can tell a published story was corrected.
            'corrected_at' => $s->corrected_at?->toIso8601String(),
            'is_corrected' => $s->corrected_at !== null,
            'status' => $s->status,
            'is_breaking' => (bool) $s->is_breaking,
            'tags' => $s->tags->pluck('name')->values()->all(),
            'caps' => $media->reject(fn ($m) => $m->isEmbargoed() || $m->pivot?->role === 'body')->pluck('caption')->filter()->values()->all(),
            'media' => $media->reject(fn ($m) => $m->isEmbargoed() || $m->pivot?->role === 'body')->values()->map(function ($m) use ($presigned) {
                $urls = self::signedMediaUrls($m, $presigned);

                return [
                    'public_id' => $m->public_id,
                    'caption' => $m->caption ?: $m->title,
                    'kind' => $m->kind,
                    'credit' => $m->credit_line ?: 'UNB',
                    'thumb_url' => $urls['thumb_url'],
                    'preview_url' => $urls['preview_url'],
                ];
            })->values()->all(),
            'has_video' => $media->reject(fn ($m) => $m->isEmbargoed())->where('kind', 'video')->isNotEmpty(),
        ];
    }

    private static function formatStoryDetail(
        $s,
        ?MediaEntitlementService $mediaSvc = null,
        array $linked = [],
        array $activeIds = [],
        ?array $entitlement = null,
        ?Client $client = null,
        ?PresignedUrlService $presigned = null,
    ): array {
        return array_merge(self::formatStoryList($s, $mediaSvc, $linked, $activeIds, $entitlement, $client, $presigned), [
            'body_html' => $s->body_html,
        ]);
    }
}
