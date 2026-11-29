<?php

namespace App\Jobs;

use App\Models\Client;
use App\Models\ClientChannel;
use App\Models\ClientUser;
use App\Models\Story;
use App\Notifications\ClientStoryNotification;
use App\Repositories\ClientRepository;
use App\Repositories\DeliveryRepository;
use App\Services\Delivery\MediaEntitlementService;
use App\Services\Delivery\TriggerMatcher;
use App\Services\Delivery\WebhookPayloadBuilder;
use App\Services\Delivery\WebhookSigner;
use App\Services\Search\EntitlementResolver;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class FanoutStory implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $backoff = 60;

    public function __construct(public int $storyId)
    {
        $this->onQueue('fanout');
    }

    public function handle(?ClientRepository $clients = null, ?DeliveryRepository $deliveries = null): void
    {
        $clients = $clients ?? app(ClientRepository::class);
        $deliveries = $deliveries ?? app(DeliveryRepository::class);
        $story = Story::with(['media', 'category', 'tags', 'owner'])->find($this->storyId);
        if (! $story) {
            return;
        }

        if ($story->status === 'killed') {
            $this->sendKillNotices($story, $clients, $deliveries);

            return;
        }
        if ($story->status !== 'published') {
            return;
        }

        $resolver = app(EntitlementResolver::class);

        $activeClients = Client::query()->where('status', 'active')->get();
        $matchedClients = $activeClients->filter(function (Client $client) use ($story, $resolver) {
            return $resolver->clientAllowed($client, $story);
        })->map(fn (Client $c) => (object) ['client_id' => $c->id])->values();

        foreach ($matchedClients as $row) {
            $this->notifyClientUsers($row->client_id, $story, 'published');
            $channels = $clients->activeChannelsFor($row->client_id);
            foreach ($channels as $ch) {
                $key = hash('sha256', $story->id.'-'.$ch->id.'-'.$story->version);
                $payloadHash = hash('sha256', $story->body_text ?? '');

                if (DB::table('deliveries')->where('idempotency_key', $key)->exists()) {
                    continue;
                }

                try {
                    $event = $deliveries->hasPriorSuccess($story->id, $ch->id) ? 'story.updated' : 'story.published';
                    $deliveryId = DB::table('deliveries')->insertGetId([
                        'deliverable_type' => 'story', 'deliverable_id' => $story->id, 'client_id' => $row->client_id, 'channel_id' => $ch->id, 'status' => 'queued', 'attempt_count' => 0, 'idempotency_key' => $key, 'payload_hash' => $payloadHash, 'created_at' => now(),
                    ]);
                    $config = is_string($ch->config) ? json_decode($ch->config, true) : $ch->config;
                    if ($ch->type === 'webhook' && ! empty($config['url'])) {
                        $triggers = $config['triggers'] ?? [];
                        if (! app(TriggerMatcher::class)->shouldFire($story, $triggers)) {
                            DB::table('deliveries')->where('idempotency_key', $key)->update(['status' => 'skipped_entitlement']);

                            continue;
                        }

                        $this->sendWebhook($story, $ch, $config, $event, $key, $clients);
                    } elseif ($ch->type === 'ftp') {
                        PushFtpDelivery::dispatch($deliveryId);
                    } elseif ($ch->type === 'api') {
                        // Pull-based channel: the client pulls via /api/v1/feed with
                        // its scoped key â€” ledger the availability immediately.
                        DB::table('deliveries')->where('idempotency_key', $key)->update([
                            'status' => 'sent',
                            'sent_at' => now(),
                        ]);
                        $clients->recordChannelSuccess($ch->id);
                    }
                } catch (\Throwable $e) {
                    if (str_contains($e->getMessage(), 'duplicate') || str_contains($e->getMessage(), 'Unique')) {
                        continue;
                    }
                    Log::warning('fanout failed', ['client' => $row->client_id, 'channel' => $ch->id, 'error' => $e->getMessage()]);
                    $clients->recordChannelFailure($ch->id);
                }
            }
        }

        // Email delivery (via clients.notes, not client_channels)
        $emailClients = Client::whereNotNull('notes')
            ->where('status', 'active')
            ->get()
            ->filter(function ($c) {
                $notes = is_string($c->notes) ? json_decode($c->notes, true) : ($c->notes ?? []);

                return ! empty($notes['channels']['email']['on']);
            });

        foreach ($emailClients as $emailClient) {
            SendStoryEmail::dispatch($story->id, $emailClient->id);
        }
    }

    private function sendKillNotices(Story $story, ClientRepository $clients, DeliveryRepository $deliveries): void
    {
        $recipients = DB::table('deliveries')
            ->where('deliverable_type', 'story')
            ->where('deliverable_id', $story->id)
            ->whereIn('status', ['sent', 'delivered'])
            ->distinct()
            ->get(['client_id', 'channel_id']);

        if ($recipients->isEmpty()) {
            return;
        }

        $distinctClientIds = $recipients->pluck('client_id')->unique();
        foreach ($distinctClientIds as $cid) {
            $this->notifyClientUsers((int) $cid, $story, 'killed');
        }

        $channels = ClientChannel::whereIn('id', $recipients->pluck('channel_id')->unique())->get()->keyBy('id');

        foreach ($recipients as $r) {
            $ch = $channels->get($r->channel_id);
            if (! $ch) {
                continue;
            }

            $key = hash('sha256', $story->id.'-'.$ch->id.'-'.$story->version.'-killed');
            if (DB::table('deliveries')->where('idempotency_key', $key)->exists()) {
                continue;
            }

            try {
                $deliveryId = DB::table('deliveries')->insertGetId([
                    'deliverable_type' => 'story', 'deliverable_id' => $story->id, 'client_id' => $r->client_id, 'channel_id' => $ch->id, 'status' => 'queued', 'attempt_count' => 0, 'idempotency_key' => $key, 'payload_hash' => hash('sha256', 'killed:'.(string) $story->public_id), 'created_at' => now(),
                ]);
                $config = is_string($ch->config) ? json_decode($ch->config, true) : $ch->config;
                if ($ch->type === 'webhook' && ! empty($config['url'])) {
                    $this->sendWebhook($story, $ch, $config, 'story.killed', $key, $clients);
                } elseif ($ch->type === 'ftp') {
                    PushFtpDelivery::dispatch($deliveryId);
                }
            } catch (\Throwable $e) {
                if (str_contains($e->getMessage(), 'duplicate') || str_contains($e->getMessage(), 'Unique')) {
                    continue;
                }
                Log::warning('fanout kill notice failed', ['client' => $r->client_id, 'channel' => $ch->id, 'error' => $e->getMessage()]);
                $clients->recordChannelFailure($ch->id);
            }
        }
    }

    private function sendWebhook(Story $story, ClientChannel $ch, array $config, string $event, string $idempotencyKey, ClientRepository $clients): void
    {
        // COS-79: filter the payload media per receiving client's entitlements —
        // special/package-linked assets only ride to entitled subscribers.
        $client = Client::find($ch->client_id);
        $payload = app(WebhookPayloadBuilder::class)->build($story, $event, $client ? app(MediaEntitlementService::class)->visibleMediaFor($client, $story->media) : null);
        $jsonPayload = json_encode($payload);
        $secret = $config['signing_secret'] ?? '';
        $headers = app(WebhookSigner::class)->headers($jsonPayload, $secret, $event);

        try {
            $response = Http::withHeaders($headers)
                ->timeout(5)
                ->withBody($jsonPayload, 'application/json')
                ->post($config['url']);
            if ($response->successful()) {
                DB::table('deliveries')->where('idempotency_key', $idempotencyKey)->update([
                    'status' => 'sent',
                    'sent_at' => now(),
                    'response_code' => $response->status(),
                    'error' => null,
                ]);
                $clients->recordChannelSuccess($ch->id);
            } else {
                $this->markDeliveryFailed($idempotencyKey, $response->status(), $response->body());
                $clients->recordChannelFailure($ch->id);
            }
        } catch (\Throwable $e) {
            $this->markDeliveryFailed($idempotencyKey, null, $e->getMessage());
            $clients->recordChannelFailure($ch->id);
        }
    }

    private function markDeliveryFailed(string $idempotencyKey, ?int $code, string $error): void
    {
        $row = DB::table('deliveries')->where('idempotency_key', $idempotencyKey)->first();
        if (! $row) {
            return;
        }
        DB::table('deliveries')->where('idempotency_key', $idempotencyKey)->update([
            'status' => 'failed',
            'attempt_count' => $row->attempt_count + 1,
            'response_code' => $code,
            'error' => substr($error, 0, 1000),
        ]);
    }

    private function notifyClientUsers(int $clientId, Story $story, string $action): void
    {
        try {
            $clientUsers = ClientUser::where('client_id', $clientId)->where('status', 'active')->get();
            if ($clientUsers->isEmpty()) {
                return;
            }

            $isBreaking = ! empty($story->is_breaking) || in_array($story->priority, ['urgent', 'flash'], true);
            $event = match ($action) {
                'killed' => 'story.killed',
                default => $isBreaking ? 'story.breaking' : 'story.published',
            };

            $title = match ($action) {
                'killed' => '[KILLED] Advisory: '.($story->headline ?? 'Story Withdrawn'),
                default => ($isBreaking ? '🚨 [BREAKING] ' : '').($story->headline ?? 'New Story'),
            };

            $urgency = $story->is_breaking ? 'breaking' : ($story->priority ?? 'routine');

            $notificationData = [
                'title' => $title,
                'message' => $story->brief ?? '',
                'story_id' => $story->id,
                'public_id' => (string) $story->public_id,
                'category' => $story->category?->name_en ?? 'General',
                'urgency' => $urgency,
            ];

            Notification::sendNow($clientUsers, new ClientStoryNotification($event, $notificationData));
        } catch (\Throwable $e) {
            Log::warning('Failed to send client user in-app notification', ['client_id' => $clientId, 'error' => $e->getMessage()]);
        }
    }
}
