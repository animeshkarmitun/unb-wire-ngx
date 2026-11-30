<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Client;
use App\Models\ClientPackage;
use App\Models\MediaAsset;
use App\Models\Package;
use App\Models\Story;
use App\Models\User;
use App\Repositories\PackageRepository;
use App\Services\ApiKeyService;
use App\Services\Search\EntitlementResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EntitlementResolverTest extends TestCase
{
    use RefreshDatabase;

    private EntitlementResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = app(EntitlementResolver::class);
    }

    public function test_single_package_entitlement(): void
    {
        $c = Client::factory()->create();
        $p = Package::factory()->create(['entitlement_filter' => ['languages' => ['en'], 'category_ids' => [1], 'media_kinds' => ['photo']]]);
        DB::table('client_packages')->insert(['client_id' => $c->id, 'package_id' => $p->id, 'status' => 'active', 'starts_at' => now()->subDay()]);
        $e = $this->resolver->forClient($c);
        $this->assertEquals(['en'], $e['languages']);
        $this->assertEquals([1], $e['category_ids']);
        $this->assertEquals(['photo'], $e['media_kinds']);
    }

    public function test_union_two_packages(): void
    {
        $c = Client::factory()->create();
        $p1 = Package::factory()->create(['entitlement_filter' => ['languages' => ['en'], 'category_ids' => [5]]]);
        $p2 = Package::factory()->create(['entitlement_filter' => ['languages' => ['bn'], 'category_ids' => [7], 'media_kinds' => ['video']]]);
        DB::table('client_packages')->insert(['client_id' => $c->id, 'package_id' => $p1->id, 'status' => 'active', 'starts_at' => now()]);
        DB::table('client_packages')->insert(['client_id' => $c->id, 'package_id' => $p2->id, 'status' => 'active', 'starts_at' => now()]);
        $e = $this->resolver->forClient($c);
        $this->assertEqualsCanonicalizing(['en', 'bn'], $e['languages']);
        $this->assertEqualsCanonicalizing([5, 7], $e['category_ids']);
        $filter = $this->resolver->compileMeiliFilter($c);
        $this->assertStringContainsString('language IN [en, bn]', $filter);
        $this->assertStringContainsString('category_id IN [5, 7]', $filter);
    }

    public function test_expired_package_excluded(): void
    {
        $c = Client::factory()->create();
        $p = Package::factory()->create(['entitlement_filter' => ['languages' => ['en']]]);
        DB::table('client_packages')->insert(['client_id' => $c->id, 'package_id' => $p->id, 'status' => 'active', 'starts_at' => now()->subMonth(), 'ends_at' => now()->subDay()]);
        $e = $this->resolver->forClient($c);
        $this->assertSame([], $e['languages']);
        $this->assertSame([], $e['category_ids']);
        $this->assertSame('id = "__none__"', $this->resolver->compileMeiliFilter($c));
    }

    public function test_no_packages_defaults(): void
    {
        $c = Client::factory()->create();
        $e = $this->resolver->forClient($c);
        $this->assertSame([], $e['languages']);
        $this->assertSame([], $e['category_ids']);
        $this->assertSame([], $e['media_kinds']);
    }

    public function test_compile_from_entitlement(): void
    {
        $f = $this->resolver->compileMeiliFilterFromEntitlement(['languages' => ['en'], 'category_ids' => [10, 20]]);
        $this->assertEquals('language IN [en] AND category_id IN [10, 20]', $f);
        $f2 = $this->resolver->compileMeiliFilterFromEntitlement(['languages' => ['bn']]);
        $this->assertEquals('language IN [bn]', $f2);
    }

    // ─── COS-75: media_kinds must not block media-less stories ──────

    public function test_client_allowed_allows_media_less_story_for_photo_package(): void
    {
        $c = Client::factory()->create(['status' => 'active']);
        $p = Package::factory()->create(['entitlement_filter' => ['languages' => ['en'], 'media_kinds' => ['photo']]]);
        DB::table('client_packages')->insert(['client_id' => $c->id, 'package_id' => $p->id, 'status' => 'active', 'starts_at' => now()]);
        $owner = User::factory()->create();
        $story = Story::factory()->create(['status' => 'published', 'language' => 'en', 'category_id' => Category::factory()->create()->id, 'owner_id' => $owner->id, 'created_by' => $owner->id, 'published_at' => now()]);

        $this->assertTrue($this->resolver->clientAllowed($c, $story));
    }

    public function test_client_allowed_denies_story_with_only_excluded_media_kinds(): void
    {
        $c = Client::factory()->create(['status' => 'active']);
        $p = Package::factory()->create(['entitlement_filter' => ['languages' => ['en'], 'media_kinds' => ['photo']]]);
        DB::table('client_packages')->insert(['client_id' => $c->id, 'package_id' => $p->id, 'status' => 'active', 'starts_at' => now()]);

        $cat = Category::factory()->create();
        $video = Story::factory()->create(['status' => 'published', 'language' => 'en', 'category_id' => $cat->id]);
        $asset = MediaAsset::factory()->create(['kind' => 'video']);
        $video->media()->attach($asset->id, ['role' => 'featured']);
        $this->assertFalse($this->resolver->clientAllowed($c, $video));

        $photo = Story::factory()->create(['status' => 'published', 'language' => 'en', 'category_id' => $cat->id]);
        $asset2 = MediaAsset::factory()->create(['kind' => 'photo']);
        $photo->media()->attach($asset2->id, ['role' => 'featured']);
        $this->assertTrue($this->resolver->clientAllowed($c, $photo));
    }

    public function test_client_package_currently_active_scope_and_package_repository_convergence(): void
    {
        $c = Client::factory()->create(['status' => 'active']);
        $activePkg = Package::factory()->create(['status' => 'active', 'entitlement_filter' => ['languages' => ['en']]]);
        $futurePkg = Package::factory()->create(['status' => 'active', 'entitlement_filter' => ['languages' => ['en']]]);
        $expiredPkg = Package::factory()->create(['status' => 'active', 'entitlement_filter' => ['languages' => ['en']]]);
        $archivedPkg = Package::factory()->create(['status' => 'archived', 'entitlement_filter' => ['languages' => ['en']]]);

        DB::table('client_packages')->insert([
            ['client_id' => $c->id, 'package_id' => $activePkg->id, 'status' => 'active', 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth()],
            ['client_id' => $c->id, 'package_id' => $futurePkg->id, 'status' => 'active', 'starts_at' => now()->addDay(), 'ends_at' => now()->addMonth()],
            ['client_id' => $c->id, 'package_id' => $expiredPkg->id, 'status' => 'active', 'starts_at' => now()->subMonth(), 'ends_at' => now()->subHour()],
            ['client_id' => $c->id, 'package_id' => $archivedPkg->id, 'status' => 'active', 'starts_at' => now()->subDay(), 'ends_at' => null],
        ]);

        $this->assertSame(1, ClientPackage::currentlyActive()->where('client_id', $c->id)->count());

        $repo = app(PackageRepository::class);
        $this->assertSame(1, $repo->getActiveEntitlements()->where('client_id', $c->id)->count());
        $this->assertSame(1, $repo->subscriberCount($activePkg->id));
        $this->assertSame(0, $repo->subscriberCount($futurePkg->id));
        $this->assertSame(0, $repo->subscriberCount($expiredPkg->id));
    }

    public function test_portal_context_prefers_base_package_over_addon_and_feed_batches_entitlement(): void
    {
        $c = Client::factory()->create(['status' => 'active']);
        $addon = Package::factory()->create([
            'name' => 'AP Addon',
            'status' => 'active',
            'entitlement_filter' => ['languages' => ['en'], 'media_kinds' => ['photo'], 'is_addon' => true],
        ]);
        $base = Package::factory()->create([
            'name' => 'Standard Wire',
            'status' => 'active',
            'entitlement_filter' => ['languages' => ['en'], 'media_kinds' => ['photo']],
        ]);
        DB::table('client_packages')->insert([
            ['client_id' => $c->id, 'package_id' => $addon->id, 'status' => 'active', 'starts_at' => now()->subDay()],
            ['client_id' => $c->id, 'package_id' => $base->id, 'status' => 'active', 'starts_at' => now()->subDay()],
        ]);

        [, $raw] = app(ApiKeyService::class)->issue($c, 'portal', ['feed:read']);
        $headers = ['Authorization' => 'Bearer '.$raw];

        $this->getJson('/api/v1/portal/context', $headers)
            ->assertOk()
            ->assertJsonPath('client.tier', 'Standard Wire');

        $cat = Category::factory()->create();
        $owner = User::factory()->create();
        foreach (range(1, 5) as $i) {
            $s = Story::factory()->create([
                'status' => 'published',
                'language' => 'en',
                'category_id' => $cat->id,
                'owner_id' => $owner->id,
                'created_by' => $owner->id,
                'published_at' => now()->subMinutes($i),
            ]);
            $m = MediaAsset::factory()->create(['kind' => 'photo']);
            $s->media()->attach($m->id, ['role' => 'featured']);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/portal/feed', $headers)->assertOk();
        $pkgQueries = collect(DB::getQueryLog())
            ->filter(fn ($q) => str_contains($q['query'], 'client_packages'))
            ->count();
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(2, $pkgQueries);
    }
}
