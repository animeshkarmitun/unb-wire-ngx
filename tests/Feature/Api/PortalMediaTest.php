<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Client;
use App\Models\ClientPackage;
use App\Models\MediaAsset;
use App\Models\Package;
use App\Models\Story;
use App\Models\User;
use App\Services\ApiKeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PortalMediaTest extends TestCase
{
    use RefreshDatabase;

    private function makeClientKey(array $entitlementFilter): array
    {
        $pkg = Package::factory()->create([
            'status' => 'active',
            'entitlement_filter' => $entitlementFilter,
        ]);
        $client = Client::factory()->create(['status' => 'active']);
        ClientPackage::create([
            'client_id' => $client->id,
            'package_id' => $pkg->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
        ]);
        [, $rawKey] = app(ApiKeyService::class)->issue($client, 'media-test', ['feed:read', 'media:read']);

        return [$client, $pkg, 'Bearer '.$rawKey];
    }

    public function test_portal_media_requires_authentication(): void
    {
        $this->getJson('/api/v1/portal/media')->assertStatus(401);
    }

    public function test_portal_media_returns_entitled_assets_with_signed_urls_and_no_numeric_ids(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('media/photo-1.jpg', 'img-bytes');
        Storage::disk('local')->put('media/photo-1-thumb.webp', 'thumb-bytes');

        [, , $auth] = $this->makeClientKey([
            'languages' => ['en'],
            'media_kinds' => ['photo'],
        ]);

        $addonPkg = Package::factory()->create([
            'status' => 'active',
            'kind' => 'photos',
            'entitlement_filter' => ['languages' => ['en'], 'media_kinds' => ['photo']],
        ]);

        $author = User::factory()->create();
        $cat = Category::factory()->create(['name_en' => 'Politics', 'slug' => 'politics']);

        $visible = MediaAsset::factory()->create([
            'kind' => 'photo',
            'status' => 'library',
            'category_id' => $cat->id,
            'uploaded_by' => $author->id,
            'caption' => 'Visible Dhaka photo',
            'storage_disk' => 'local',
            'original_path' => 'media/photo-1.jpg',
            'derivatives' => ['thumb' => ['path' => 'media/photo-1-thumb.webp']],
            'embargo_until' => null,
        ]);

        // Excluded: embargoed
        MediaAsset::factory()->create([
            'kind' => 'photo',
            'status' => 'library',
            'uploaded_by' => $author->id,
            'caption' => 'Embargoed photo',
            'embargo_until' => now()->addHours(2),
        ]);

        // Excluded: disallowed media kind
        MediaAsset::factory()->create([
            'kind' => 'video',
            'status' => 'library',
            'uploaded_by' => $author->id,
            'caption' => 'Excluded video',
            'embargo_until' => null,
        ]);

        // Excluded: requires unowned add-on package
        $addonAsset = MediaAsset::factory()->create([
            'kind' => 'photo',
            'status' => 'library',
            'uploaded_by' => $author->id,
            'caption' => 'Addon locked photo',
            'embargo_until' => null,
        ]);
        $addonAsset->packages()->attach($addonPkg->id);

        $resp = $this->getJson('/api/v1/portal/media', ['Authorization' => $auth])->assertOk();
        $resp->assertJsonCount(1, 'data');

        $item = $resp->json('data.0');
        $this->assertSame($visible->public_id, $item['public_id']);
        $this->assertArrayNotHasKey('id', $item);
        $this->assertNotEmpty($item['thumb_url']);
        $this->assertNotEmpty($item['preview_url']);
        $this->assertSame(1, $resp->json('meta.total'));
    }

    public function test_portal_media_filters_by_search_source_category_and_sorts_by_popular(): void
    {
        [, , $auth] = $this->makeClientKey([
            'languages' => ['en'],
            'media_kinds' => ['photo', 'video'],
        ]);

        $author = User::factory()->create();
        $catSports = Category::factory()->create(['name_en' => 'Sports', 'slug' => 'sports']);
        $catWorld = Category::factory()->create(['name_en' => 'World', 'slug' => 'world']);

        $low = MediaAsset::factory()->create([
            'kind' => 'photo',
            'status' => 'library',
            'category_id' => $catSports->id,
            'uploaded_by' => $author->id,
            'source' => 'staff',
            'credit_line' => 'Photo: UNB',
            'caption' => 'Cricket training at Mirpur',
            'download_count' => 5,
        ]);
        $high = MediaAsset::factory()->create([
            'kind' => 'photo',
            'status' => 'library',
            'category_id' => $catSports->id,
            'uploaded_by' => $author->id,
            'source' => 'staff',
            'credit_line' => 'Photo: UNB',
            'caption' => 'Tigers win match in Sylhet',
            'download_count' => 42,
        ]);
        MediaAsset::factory()->create([
            'kind' => 'photo',
            'status' => 'library',
            'category_id' => $catWorld->id,
            'uploaded_by' => $author->id,
            'source' => 'ap',
            'credit_line' => 'Photo: AP',
            'caption' => 'World summit in Geneva',
            'download_count' => 99,
        ]);

        $popular = $this->getJson('/api/v1/portal/media?source=unb&category=Sports&sort=popular', [
            'Authorization' => $auth,
        ])->assertOk();

        $popular->assertJsonCount(2, 'data');
        $this->assertSame($high->public_id, $popular->json('data.0.public_id'));
        $this->assertSame($low->public_id, $popular->json('data.1.public_id'));

        $apSearch = $this->getJson('/api/v1/portal/media?source=ap&search=Geneva', [
            'Authorization' => $auth,
        ])->assertOk();
        $apSearch->assertJsonCount(1, 'data');
        $this->assertSame('ap', $apSearch->json('data.0.src'));
    }

    public function test_portal_feed_includes_signed_thumb_and_preview_urls_on_media(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('media/feed-1.jpg', 'img-bytes');

        [, , $auth] = $this->makeClientKey([
            'languages' => ['en'],
            'media_kinds' => ['photo'],
        ]);

        $author = User::factory()->create();
        $cat = Category::factory()->create();
        $story = Story::factory()->create([
            'status' => 'published',
            'language' => 'en',
            'category_id' => $cat->id,
            'owner_id' => $author->id,
            'created_by' => $author->id,
            'published_at' => now(),
        ]);
        $asset = MediaAsset::factory()->create([
            'kind' => 'photo',
            'status' => 'library',
            'uploaded_by' => $author->id,
            'storage_disk' => 'local',
            'original_path' => 'media/feed-1.jpg',
        ]);
        $story->media()->attach($asset->id, ['role' => 'featured']);

        $resp = $this->getJson('/api/v1/portal/feed', ['Authorization' => $auth])->assertOk();
        $mediaItem = $resp->json('data.0.media.0');

        $this->assertArrayHasKey('thumb_url', $mediaItem);
        $this->assertArrayHasKey('preview_url', $mediaItem);
        $this->assertArrayNotHasKey('id', $mediaItem);
        $this->assertNotEmpty($mediaItem['thumb_url']);
        $this->assertNotEmpty($mediaItem['preview_url']);
    }
}
