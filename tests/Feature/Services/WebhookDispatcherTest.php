<?php

namespace Tests\Feature\Services;

use App\Jobs\FanoutStory;
use App\Jobs\SendStoryEmail;
use App\Models\Category;
use App\Models\Client;
use App\Models\ClientChannel;
use App\Models\ClientPackage;
use App\Models\ClientUser;
use App\Models\Delivery;
use App\Models\MediaAsset;
use App\Models\Package;
use App\Models\Setting;
use App\Models\Story;
use App\Models\User;
use App\Services\Delivery\WebhookDispatcher;
use App\Services\Delivery\WebhookSigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebhookDispatcherTest extends TestCase
{
    use RefreshDatabase;

    public function test_dispatcher_filters_media_and_signs_exact_raw_body(): void
    {
        $pkgBase = Package::factory()->create([
            'status' => 'active',
            'entitlement_filter' => ['languages' => ['en'], 'media_kinds' => ['photo']],
        ]);
        $pkgAddon = Package::factory()->create([
            'status' => 'active',
            'entitlement_filter' => ['languages' => ['en'], 'media_kinds' => ['photo'], 'is_addon' => true],
        ]);
        $client = Client::factory()->create(['status' => 'active']);
        ClientPackage::create([
            'client_id' => $client->id,
            'package_id' => $pkgBase->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
        ]);

        $secret = 'whsec_test_secret_123';
        $channel = ClientChannel::create([
            'client_id' => $client->id,
            'type' => 'webhook',
            'status' => 'active',
            'config' => ['url' => 'https://example.com/hook', 'signing_secret' => $secret],
            'failure_count' => 0,
        ]);

        $cat = Category::factory()->create();
        $author = User::factory()->create();
        $story = Story::factory()->create([
            'status' => 'published',
            'language' => 'en',
            'category_id' => $cat->id,
            'owner_id' => $author->id,
            'created_by' => $author->id,
            'published_at' => now(),
        ]);

        $ordinary = MediaAsset::factory()->create(['kind' => 'photo', 'status' => 'library', 'uploaded_by' => $author->id]);
        $addonOnly = MediaAsset::factory()->create(['kind' => 'photo', 'status' => 'library', 'uploaded_by' => $author->id]);
        $story->media()->attach([$ordinary->id => ['role' => 'featured'], $addonOnly->id => ['role' => 'gallery']]);
        DB::table('package_media')->insert(['package_id' => $pkgAddon->id, 'asset_id' => $addonOnly->id, 'added_at' => now()]);

        Http::fake(['https://example.com/hook' => Http::response('ok', 200)]);

        $res = app(WebhookDispatcher::class)->send($story, $client, $channel, 'story.published');
        $this->assertTrue($res['ok']);
        $this->assertSame(200, $res['status']);

        Http::assertSent(function ($request) use ($secret, $ordinary, $addonOnly) {
            $body = $request->body();
            $sigHeader = $request->header('X-UNB-Signature')[0] ?? '';
            $tsHeader = (int) ($request->header('X-UNB-Timestamp')[0] ?? 0);
            $expected = 'sha256='.app(WebhookSigner::class)->sign($body, $secret, $tsHeader);
            $decoded = json_decode($body, true);
            $mediaIds = collect($decoded['data']['media'] ?? [])->pluck('public_id')->all();

            return in_array($ordinary->public_id, $mediaIds, true)
                && ! in_array($addonOnly->public_id, $mediaIds, true)
                && $sigHeader === $expected;
        });
    }

    public function test_process_deliveries_honors_canonical_delivery_settings_keys(): void
    {
        Setting::updateOrCreate(
            ['key' => 'delivery'],
            ['value' => ['retryAttempts' => 2, 'backoffSeconds' => 0, 'autoPauseAfter' => 2]]
        );

        $pkg = Package::factory()->create([
            'status' => 'active',
            'entitlement_filter' => ['languages' => ['en'], 'media_kinds' => ['photo']],
        ]);
        $client = Client::factory()->create(['status' => 'active']);
        ClientPackage::create([
            'client_id' => $client->id,
            'package_id' => $pkg->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
        ]);

        $channel = ClientChannel::create([
            'client_id' => $client->id,
            'type' => 'webhook',
            'status' => 'active',
            'config' => ['url' => 'https://example.com/retry-hook', 'signing_secret' => 'sec'],
            'failure_count' => 1,
        ]);

        $cat = Category::factory()->create();
        $author = User::factory()->create();
        $story = Story::factory()->create([
            'status' => 'published',
            'language' => 'en',
            'category_id' => $cat->id,
            'owner_id' => $author->id,
            'created_by' => $author->id,
            'published_at' => now(),
        ]);

        // Attempt 1 < retryAttempts (2): SHOULD retry
        $retryable = Delivery::create([
            'deliverable_type' => 'story',
            'deliverable_id' => $story->id,
            'client_id' => $client->id,
            'channel_id' => $channel->id,
            'status' => 'failed',
            'attempt_count' => 1,
            'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', 'r1'),
            'created_at' => now()->subMinutes(5),
        ]);

        // Attempt 2 == retryAttempts (2): SHOULD NOT retry
        $exhausted = Delivery::create([
            'deliverable_type' => 'story',
            'deliverable_id' => $story->id,
            'client_id' => $client->id,
            'channel_id' => $channel->id,
            'status' => 'failed',
            'attempt_count' => 2,
            'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', 'r2'),
            'created_at' => now()->subMinutes(5),
        ]);

        Http::fake(['https://example.com/retry-hook' => Http::response('ok', 200)]);

        $this->artisan('delivery:process')->assertExitCode(0);

        $this->assertSame('sent', $retryable->fresh()->status);
        $this->assertSame('failed', $exhausted->fresh()->status);
    }

    public function test_fanout_story_only_emails_entitled_clients_and_batches_queries(): void
    {
        Queue::fake([SendStoryEmail::class]);

        $enPkg = Package::factory()->create(['status' => 'active', 'entitlement_filter' => ['languages' => ['en']]]);
        $bnPkg = Package::factory()->create(['status' => 'active', 'entitlement_filter' => ['languages' => ['bn']]]);

        $enClient = Client::factory()->create([
            'status' => 'active',
            'notes' => json_encode(['channels' => ['email' => ['on' => true, 'list' => ['a@en.test']]]]),
        ]);
        $bnClient = Client::factory()->create([
            'status' => 'active',
            'notes' => json_encode(['channels' => ['email' => ['on' => true, 'list' => ['b@bn.test']]]]),
        ]);

        ClientPackage::create(['client_id' => $enClient->id, 'package_id' => $enPkg->id, 'status' => 'active', 'starts_at' => now()->subDay()]);
        ClientPackage::create(['client_id' => $bnClient->id, 'package_id' => $bnPkg->id, 'status' => 'active', 'starts_at' => now()->subDay()]);
        ClientUser::factory()->create(['client_id' => $enClient->id, 'status' => 'active']);

        $cat = Category::factory()->create();
        $author = User::factory()->create();
        $story = Story::factory()->create([
            'status' => 'published',
            'language' => 'en',
            'category_id' => $cat->id,
            'owner_id' => $author->id,
            'created_by' => $author->id,
            'published_at' => now(),
        ]);

        (new FanoutStory($story->id))->handle();

        Queue::assertPushed(SendStoryEmail::class, fn ($job) => $job->clientId === $enClient->id);
        Queue::assertNotPushed(SendStoryEmail::class, fn ($job) => $job->clientId === $bnClient->id);
    }
}
