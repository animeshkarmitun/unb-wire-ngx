<?php

namespace App\Jobs;

use App\Models\Client;
use App\Models\ClientChannel;
use App\Models\ClientPackage;
use App\Models\ClientUser;
use App\Models\Story;
use App\Notifications\ClientStoryNotification;
use App\Repositories\ClientRepository;
use App\Repositories\DeliveryRepository;
use App\Services\Delivery\MediaEntitlementService;
use App\Services\Delivery\TriggerMatcher;
use App\Services\Delivery\WebhookDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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

        $mediaEntitlement = app(MediaEntitlementService::class);
        $dispatcher = app(WebhookDispatcher::class);

        $activeClients = Client::query()
            ->where('status', 'active')
            ->with([
                'clientChannels' => fn ($q) => $q->where('status', 'active'),
                'clientUsers' => fn ($q) => $q->where('status', 'active'),
            ])
            ->get();

        // Batch-load currently active packages per client in a single query.
        $subRows = ClientPackage::query()
            ->currentlyActiveJoined()
            ->whereIn('client_packages.client_id', $activeClients->pluck('id')->all())
            ->get(['client_packages.client_id', 'packages.id as package_id', 'packages.entitlement_filter'])
            ->groupBy('client_id');

        $storyMediaKinds = $story->media->pluck('kind')->unique()->values()->all();
        $linkedMediaIds = $mediaEntitlement->linkedPackageIds($story->media->pluck('id')->unique()->all());

        $clientPackageIds = [];
        $clientEntitlements = [];
        $matchedClients = $activeClients->filter(function (Client $client) use ($story, $subRows, $storyMediaKinds, &$clientPackageIds, &$clientEntitlements) {
            $rows = $subRows->get($client->id, collect());
            if ($rows->isEmpty()) {
                return false;
            }

            $langs = [];
            $cats = [];
            $mediaKinds = [];
            $hasUnrestrictedCats = false;
            $hasUnrestrictedMedia = false;

            foreach ($rows as $r) {
                $f = is_string($r->entitlement_filter) ? json_decode($r->entitlement_filter, true) : (array) $r->entitlement_filter;
                if (! is_array($f)) {
                    continue;
                }
                if (! empty($f['languages'])) {
                    $langs = array_merge($langs, (array) $f['languages']);
                }
                if (array_key_exists('category_ids', $f) && $f['category_ids'] !== null && $f['category_ids'] !== []) {
                    $cats = array_merge($cats, (array) $f['category_ids']);
                } else {
                    $hasUnrestrictedCats = true;
                }
                if (array_key_exists('media_kinds', $f) && $f['media_kinds'] !== null && $f['media_kinds'] !== []) {
                    $mediaKinds = array_merge($mediaKinds, (array) $f['media_kinds']);
                } else {
                    $hasUnrestrictedMedia = true;
                }
            }

            $strictLangs = array_values(array_unique($langs));
            $strictCats = $cats !== [] ? array_values(array_unique($cats)) : [];
            $strictMedia = $mediaKinds !== [] ? array_values(array_unique($mediaKinds)) : [];

            if ($strictLangs === [] || ! in_array($story->language, $strictLangs, true)) {
                return false;
            }
            if ($strictCats !== [] && ! in_array($story->category_id, $strictCats, true)) {
                return false;
            }
            if ($strictMedia !== [] && $storyMediaKinds !== [] && empty(array_intersect($strictMedia, $storyMediaKinds))) {
                return false;
            }

            $clientPackageIds[$client->id] = $rows->pluck('package_id')->map(fn ($id) => (int) $id)->all();
            $clientEntitlements[$client->id] = [
                'languages' => $strictLangs,
                'category_ids' => ($hasUnrestrictedCats || $cats === []) ? null : array_values(array_unique($cats)),
                'media_kinds' => $hasUnrestrictedMedia ? null : $strictMedia,
            ];

            return true;
        })->values();

        $matchedChannelIds = $matchedClients->flatMap(fn (Client $c) => $c->clientChannels->pluck('id'))->unique()->values()->all();
        $priorSuccessChannelIds = $matchedChannelIds !== []
            ? DB::table('deliveries')
                ->where('deliverable_type', 'story')
                ->where('deliverable_id', $story->id)
                ->whereIn('channel_id', $matchedChannelIds)
                ->whereIn('status', ['sent', 'delivered'])
                ->distinct()
                ->pluck('channel_id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        $existingKeys = $matchedClients->flatMap(
            fn (Client $c) => $c->clientChannels->map(fn ($ch) => hash('sha256', $story->id.'-'.$ch->id.'-'.$story->version))
        )->values()->all();

        $presentKeys = $existingKeys !== []
            ? DB::table('deliveries')
                ->whereIn('idempotency_key', $existingKeys)
                ->pluck('idempotency_key')
                ->all()
            : [];
        $presentKeySet = array_flip($presentKeys);

        $clientsWithExplicitEmailChannel = $matchedClients->isNotEmpty()
            ? ClientChannel::query()
                ->whereIn('client_id', $matchedClients->pluck('id')->all())
                ->where('type', 'email')
                ->pluck('client_id')
                ->map(fn ($id) => (int) $id)
                ->flip()
                ->all()
            : [];

        foreach ($matchedClients as $client) {
            $this->notifyClientUsers($client->id, $story, 'published', $client->clientUsers);
            $activeIds = $clientPackageIds[$client->id] ?? [];
            $ent = $clientEntitlements[$client->id] ?? null;

            foreach ($client->clientChannels as $ch) {
                if ($ch->type === 'ftp' && ! config('unb.features.ftp_delivery', false)) {
                    continue;
                }

                $key = hash('sha256', $story->id.'-'.$ch->id.'-'.$story->version);
                $payloadHash = hash('sha256', $story->body_text ?? '');

                if (isset($presentKeySet[$key])) {
                    continue;
                }

                try {
                    $event = in_array((int) $ch->id, $priorSuccessChannelIds, true) ? 'story.updated' : 'story.published';
                    $deliveryId = DB::table('deliveries')->insertGetId([
                        'deliverable_type' => 'story', 'deliverable_id' => $story->id, 'client_id' => $client->id, 'channel_id' => $ch->id, 'status' => 'queued', 'attempt_count' => 0, 'idempotency_key' => $key, 'payload_hash' => $payloadHash, 'created_at' => now(),
                    ]);
                    $config = is_string($ch->config) ? json_decode($ch->config, true) : $ch->config;
                    if ($ch->type === 'webhook' && ! empty($config['url'])) {
                        $triggers = $config['triggers'] ?? [];
                        if (! app(TriggerMatcher::class)->shouldFire($story, $triggers)) {
                            DB::table('deliveries')->where('idempotency_key', $key)->update(['status' => 'skipped_entitlement']);

                            continue;
                        }

                        $this->sendWebhook($story, $client, $ch, $event, $key, $clients, $dispatcher, $linkedMediaIds, $activeIds, $ent);
                    } elseif ($ch->type === 'ftp') {
                        PushFtpDelivery::dispatch($deliveryId);
                    } elseif ($ch->type === 'api') {
                        // Pull-based channel: the client pulls via /api/v1/feed with
                        // its scoped key — ledger the availability immediately.
                        DB::table('deliveries')->where('idempotency_key', $key)->update([
                            'status' => 'sent',
                            'sent_at' => now(),
                        ]);
                        $clients->recordChannelSuccess($ch->id);
                    } elseif ($ch->type === 'email') {
                        SendStoryEmail::dispatch($story->id, $client->id);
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
                    Log::warning('fanout failed', ['client' => $client->id, 'channel' => $ch->id, 'error' => $e->getMessage()]);
                    $clients->recordChannelFailure($ch->id);
                }
            }

            // Email delivery legacy fallback only when client has no explicit email channel row.
            if (! isset($clientsWithExplicitEmailChannel[$client->id]) && ! empty($client->notes)) {
                $notes = is_string($client->notes) ? json_decode($client->notes, true) : ($client->notes ?? []);
                if (! empty($notes['channels']['email']['on'])) {
                    SendStoryEmail::dispatch($story->id, $client->id);
                }
            }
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

        $distinctClientIds = $recipients->pluck('client_id')->unique()->values()->all();
        $clientsMap = Client::whereIn('id', $distinctClientIds)
            ->with(['clientUsers' => fn ($q) => $q->where('status', 'active')])
            ->get()
            ->keyBy('id');

        foreach ($distinctClientIds as $cid) {
            $client = $clientsMap->get((int) $cid);
            $this->notifyClientUsers((int) $cid, $story, 'killed', $client?->clientUsers);
        }

        $channels = ClientChannel::whereIn('id', $recipients->pluck('channel_id')->unique())->get()->keyBy('id');
        $dispatcher = app(WebhookDispatcher::class);

        foreach ($recipients as $r) {
            $ch = $channels->get($r->channel_id);
            if (! $ch) {
                continue;
            }
            if ($ch->type === 'ftp' && ! config('unb.features.ftp_delivery', false)) {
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
                    $this->sendWebhook($story, $clientsMap->get((int) $r->client_id), $ch, 'story.killed', $key, $clients, $dispatcher);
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

    private function sendWebhook(
        Story $story,
        ?Client $client,
        ClientChannel $ch,
        string $event,
        string $idempotencyKey,
        ClientRepository $clients,
        WebhookDispatcher $dispatcher,
        ?array $linkedMediaIds = null,
        ?array $activePackageIds = null,
        ?array $entitlement = null,
    ): void {
        $res = $dispatcher->send($story, $client, $ch, $event, $linkedMediaIds, $activePackageIds, $entitlement);

        if ($res['ok']) {
            DB::table('deliveries')->where('idempotency_key', $idempotencyKey)->update([
                'status' => 'sent',
                'sent_at' => now(),
                'response_code' => $res['status'],
                'error' => null,
            ]);
            $clients->recordChannelSuccess($ch->id);
        } else {
            $this->markDeliveryFailed($idempotencyKey, $res['status'], (string) $res['error']);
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

    private function notifyClientUsers(int $clientId, Story $story, string $action, ?Collection $preloadedUsers = null): void
    {
        try {
            $clientUsers = $preloadedUsers ?? ClientUser::where('client_id', $clientId)->where('status', 'active')->get();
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
