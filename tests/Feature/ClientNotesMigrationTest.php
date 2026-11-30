<?php

namespace Tests\Feature;

use App\Jobs\FanoutStory;
use App\Jobs\SendStoryEmail;
use App\Mail\StoryAlert;
use App\Models\Client;
use App\Models\ClientChannel;
use App\Models\ClientPackage;
use App\Models\Package;
use App\Models\Story;
use App\Models\User;
use App\Repositories\ClientRepository;
use App\Services\ClientService;
use App\Services\Delivery\FtpDiskFactory;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class ClientNotesMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_channel_allows_email_type(): void
    {
        $client = Client::factory()->create(['status' => 'active']);

        $channel = ClientChannel::create([
            'client_id' => $client->id,
            'type' => 'email',
            'config' => [
                'list' => ['desk@example.com'],
                'alerts' => ['breaking' => true],
                'health' => 'ok',
            ],
            'status' => 'active',
        ]);

        $this->assertDatabaseHas('client_channels', [
            'id' => $channel->id,
            'client_id' => $client->id,
            'type' => 'email',
            'status' => 'active',
        ]);
    }

    public function test_fanout_and_send_story_email_prefer_email_channel_and_fail_closed_over_stale_notes(): void
    {
        Queue::fake();
        Mail::fake();

        $pkg = Package::factory()->create([
            'status' => 'active',
            'entitlement_filter' => ['languages' => ['en'], 'category_ids' => null, 'media_kinds' => ['photo']],
        ]);

        // Client has stale notes saying email is ON, but explicit email ClientChannel is DISABLED.
        $clientDisabled = Client::factory()->create([
            'status' => 'active',
            'notes' => json_encode([
                'channels' => [
                    'email' => ['on' => true, 'list' => ['stale@example.com']],
                ],
            ]),
        ]);
        ClientChannel::create([
            'client_id' => $clientDisabled->id,
            'type' => 'email',
            'config' => ['list' => ['stale@example.com'], 'alerts' => []],
            'status' => 'disabled',
        ]);

        // Client has active email ClientChannel AND legacy notes (must not double-dispatch).
        $clientActive = Client::factory()->create([
            'status' => 'active',
            'notes' => json_encode([
                'channels' => [
                    'email' => ['on' => true, 'list' => ['legacy@example.com']],
                ],
            ]),
        ]);
        ClientChannel::create([
            'client_id' => $clientActive->id,
            'type' => 'email',
            'config' => ['list' => ['channel-primary@example.com'], 'alerts' => ['breaking' => true]],
            'status' => 'active',
        ]);

        foreach ([$clientDisabled, $clientActive] as $client) {
            ClientPackage::create([
                'client_id' => $client->id,
                'package_id' => $pkg->id,
                'status' => 'active',
                'starts_at' => now()->subDay(),
            ]);
        }

        $story = Story::factory()->create([
            'status' => 'published',
            'language' => 'en',
            'is_breaking' => true,
        ]);

        (new FanoutStory($story->id))->handle();

        Queue::assertNotPushed(SendStoryEmail::class, fn ($job) => $job->clientId === $clientDisabled->id);
        Queue::assertPushed(SendStoryEmail::class, 1);
        Queue::assertPushed(SendStoryEmail::class, fn ($job) => $job->clientId === $clientActive->id);

        // Run SendStoryEmail directly for both: disabled stays silent; active uses channel config list.
        (new SendStoryEmail($story->id, $clientDisabled->id))->handle();
        Mail::assertNothingQueued();

        (new SendStoryEmail($story->id, $clientActive->id))->handle();
        Mail::assertQueued(StoryAlert::class, 1);
        Mail::assertQueued(StoryAlert::class, fn ($mail) => $mail->hasTo('channel-primary@example.com'));
    }

    public function test_migration_backfills_notes_email_config_to_client_channels(): void
    {
        $client = Client::factory()->create([
            'status' => 'active',
            'notes' => json_encode([
                'ini' => 'TB',
                'channels' => [
                    'email' => [
                        'on' => true,
                        'list' => ['editor@banglatribune.com'],
                        'alerts' => ['breaking' => true, 'saved_search' => true],
                        'health' => 'ok',
                    ],
                ],
            ]),
        ]);

        $migration = require database_path('migrations/2026_11_30_000001_add_email_channel_type_and_backfill_client_notes.php');
        $migration->up();

        $channel = app(ClientRepository::class)->emailChannelFor($client->id);
        $this->assertNotNull($channel);
        $this->assertSame('active', $channel->status);
        $this->assertSame(['editor@banglatribune.com'], $channel->config['list']);
        $this->assertTrue($channel->config['alerts']['saved_search']);

        // Safe when called twice (idempotent).
        $migration->up();
        $this->assertSame(1, ClientChannel::where('client_id', $client->id)->where('type', 'email')->count());
    }

    public function test_channel_and_ftp_mutations_write_audit_logs_and_client_channels_not_notes(): void
    {
        $admin = User::factory()->create(['status' => 'active']);
        $this->actingAs($admin);

        $client = Client::factory()->create([
            'status' => 'active',
            'notes' => json_encode(['ini' => 'TD', 'note_text' => 'VIP']),
        ]);
        $ftp = ClientChannel::create([
            'client_id' => $client->id,
            'type' => 'ftp',
            'config' => ['host' => 'ftp.example.com', 'username' => 'u', 'port' => '21', 'password' => '', 'health' => 'ok'],
            'status' => 'active',
        ]);

        $service = app(ClientService::class);
        $service->toggleChannel($client->fresh(['clientChannels']), 'email');
        $service->addEmailRecipient($client->fresh(['clientChannels']), 'alerts@dailystar.net');

        $mockDisk = Mockery::mock(FilesystemAdapter::class);
        $mockDisk->shouldReceive('write')->once()->andReturn(true);
        $mockDisk->shouldReceive('delete')->once()->andReturn(true);
        $mockFactory = Mockery::mock(FtpDiskFactory::class);
        $mockFactory->shouldReceive('make')->once()->andReturn($mockDisk);
        $this->app->instance(FtpDiskFactory::class, $mockFactory);

        $service->testFtpConnection($client->fresh(['clientChannels']));

        $emailChannel = ClientChannel::where('client_id', $client->id)->where('type', 'email')->first();
        $this->assertNotNull($emailChannel);
        $this->assertContains('alerts@dailystar.net', $emailChannel->config['list'] ?? []);

        $freshNotes = json_decode((string) $client->fresh()->notes, true);
        $this->assertArrayNotHasKey('channels', $freshNotes);
        $this->assertArrayNotHasKey('activity', $freshNotes);

        $this->assertTrue(
            DB::table('audit_logs')
                ->where('entity_type', 'client')
                ->where('entity_id', $client->id)
                ->where('action', 'client.ftp_tested')
                ->exists()
        );

        $meta = $service->getClientMeta($client->fresh(['clientChannels', 'clientPackages.package']));
        $this->assertNotEmpty($meta['activity']);
        $this->assertSame('FTP connection test passed', $meta['activity'][0]['t']);
    }
}
