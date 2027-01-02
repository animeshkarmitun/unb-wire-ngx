<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientChannel;
use App\Models\MediaAsset;
use App\Models\Story;
use App\Services\Delivery\WebhookPayloadBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegisterWireClientCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_registers_unb_project_client_idempotently(): void
    {
        $this->artisan('wire:register-client', [
            '--webhook-url' => 'http://127.0.0.1:8000/api/v1/webhooks/unb-wire',
            '--secret' => 'test-secret-123456',
        ])->assertSuccessful();

        $client = Client::where('code', 'UNB-PROJECT')->first();
        $this->assertNotNull($client);
        $this->assertSame('UNB Project', $client->name);
        $this->assertSame('active', $client->status);
        $this->assertSame(1, $client->clientPackages()->where('status', 'active')->count());
        $this->assertSame(1, $client->apiKeys()->count());

        $channel = ClientChannel::where('client_id', $client->id)->where('type', 'webhook')->first();
        $this->assertNotNull($channel);
        $this->assertSame('active', $channel->status);
        $this->assertSame('http://127.0.0.1:8000/api/v1/webhooks/unb-wire', $channel->config['url']);
        $this->assertSame('test-secret-123456', $channel->config['signing_secret']);

        // Re-running updates webhook URL without duplicating client, package sub, channel, or API key
        $this->artisan('wire:register-client', [
            '--webhook-url' => 'http://127.0.0.1:8080/api/v1/webhooks/unb-wire',
        ])->assertSuccessful();

        $this->assertSame(1, Client::where('code', 'UNB-PROJECT')->count());
        $this->assertSame(1, ClientChannel::where('client_id', $client->id)->where('type', 'webhook')->count());
        $this->assertSame(1, $client->clientPackages()->where('status', 'active')->count());
        $this->assertSame(1, $client->apiKeys()->count());

        $channel->refresh();
        $this->assertSame('http://127.0.0.1:8080/api/v1/webhooks/unb-wire', $channel->config['url']);
        $this->assertSame('test-secret-123456', $channel->config['signing_secret']);
    }

    public function test_webhook_payload_includes_credit_line_on_media(): void
    {
        $story = Story::factory()->create();
        $media = MediaAsset::factory()->create([
            'kind' => 'photo',
            'credit_line' => 'Mahmud Hossain / UNB',
            'derivatives' => [],
        ]);
        $story->media()->attach($media, ['caption_override' => null]);

        $payload = app(WebhookPayloadBuilder::class)->build($story, 'story.published');

        $this->assertSame('Mahmud Hossain / UNB', $payload['data']['media'][0]['credit_line']);
    }
}
