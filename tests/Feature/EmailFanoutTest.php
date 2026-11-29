<?php

namespace Tests\Feature;

use App\Jobs\FanoutStory;
use App\Jobs\SendStoryEmail;
use App\Models\Client;
use App\Models\ClientPackage;
use App\Models\Package;
use App\Models\Story;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class EmailFanoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_fanout_story_dispatches_send_story_email_for_email_enabled_clients()
    {
        Queue::fake();

        $pkg = Package::factory()->create([
            'status' => 'active',
            'entitlement_filter' => ['languages' => ['en', 'bn'], 'category_ids' => null, 'media_kinds' => ['photo', 'video']],
        ]);

        $clientWithEmail = Client::factory()->create([
            'status' => 'active',
            'notes' => json_encode([
                'channels' => [
                    'email' => ['on' => true, 'list' => ['test@example.com']],
                ],
            ]),
        ]);

        $clientWithoutEmail = Client::factory()->create([
            'status' => 'active',
            'notes' => json_encode([
                'channels' => [
                    'email' => ['on' => false],
                ],
            ]),
        ]);

        $clientNoNotes = Client::factory()->create([
            'status' => 'active',
            'notes' => null,
        ]);

        foreach ([$clientWithEmail, $clientWithoutEmail, $clientNoNotes] as $client) {
            ClientPackage::create([
                'client_id' => $client->id,
                'package_id' => $pkg->id,
                'status' => 'active',
                'starts_at' => now()->subDay(),
            ]);
        }

        $story = Story::factory()->create(['status' => 'published', 'language' => 'en']);

        (new FanoutStory($story->id))->handle();

        Queue::assertPushed(SendStoryEmail::class, function ($job) use ($clientWithEmail, $story) {
            return $job->clientId === $clientWithEmail->id && $job->storyId === $story->id;
        });

        Queue::assertNotPushed(SendStoryEmail::class, function ($job) use ($clientWithoutEmail) {
            return $job->clientId === $clientWithoutEmail->id;
        });

        Queue::assertNotPushed(SendStoryEmail::class, function ($job) use ($clientNoNotes) {
            return $job->clientId === $clientNoNotes->id;
        });
    }
}
