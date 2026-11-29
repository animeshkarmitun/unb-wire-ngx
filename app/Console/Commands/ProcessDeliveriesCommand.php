<?php

namespace App\Console\Commands;

use App\Models\ClientPackage;
use App\Models\Delivery;
use App\Models\Setting;
use App\Models\Story;
use App\Repositories\ClientRepository;
use App\Services\Delivery\MediaEntitlementService;
use App\Services\Delivery\WebhookDispatcher;
use Illuminate\Console\Command;

class ProcessDeliveriesCommand extends Command
{
    protected $signature = 'delivery:process {--limit=50}';

    protected $description = 'Process queued and failed deliveries';

    public function handle(ClientRepository $clients, ?WebhookDispatcher $dispatcher = null, ?MediaEntitlementService $mediaEntitlement = null)
    {
        $dispatcher ??= app(WebhookDispatcher::class);
        $mediaEntitlement ??= app(MediaEntitlementService::class);
        $limit = $this->option('limit');
        $settings = Setting::where('key', 'delivery')->first()->value ?? [];
        $maxRetries = (int) ($settings['retryAttempts'] ?? $settings['max_retries'] ?? 5);
        $backoffSeconds = (int) ($settings['backoffSeconds'] ?? $settings['backoff_seconds'] ?? 60);
        $autoPauseThreshold = (int) ($settings['autoPauseAfter'] ?? $settings['auto_pause_threshold'] ?? 5);

        $deliveries = Delivery::with(['channel', 'client'])
            ->whereIn('status', ['queued', 'failed'])
            ->where('attempt_count', '<', $maxRetries)
            ->limit($limit)
            ->get();

        $storyIds = $deliveries
            ->where('deliverable_type', 'story')
            ->pluck('deliverable_id')
            ->unique()
            ->values()
            ->all();

        $stories = $storyIds !== []
            ? Story::with(['category', 'tags', 'media', 'owner'])->whereIn('id', $storyIds)->get()->keyBy('id')
            : collect();

        $linkedPackageIds = $stories->isNotEmpty()
            ? $mediaEntitlement->linkedPackageIds($stories->flatMap->media->pluck('id')->unique()->all())
            : [];

        $priorSuccessPairs = $storyIds !== []
            ? Delivery::where('deliverable_type', 'story')
                ->whereIn('deliverable_id', $storyIds)
                ->whereIn('status', ['sent', 'delivered'])
                ->get(['id', 'deliverable_id', 'channel_id'])
            : collect();

        $activePkgRows = $deliveries->pluck('client_id')->unique()->filter()->isNotEmpty()
            ? ClientPackage::query()
                ->currentlyActiveJoined()
                ->whereIn('client_packages.client_id', $deliveries->pluck('client_id')->unique()->filter()->all())
                ->get(['client_packages.client_id', 'packages.id as package_id'])
                ->groupBy('client_id')
                ->map(fn ($rows) => $rows->pluck('package_id')->map(fn ($id) => (int) $id)->all())
                ->all()
            : [];

        foreach ($deliveries as $delivery) {
            if ($delivery->status === 'failed') {
                $waitSecs = $backoffSeconds * (pow(2, $delivery->attempt_count) - 1);
                if (now()->lessThan($delivery->created_at->addSeconds($waitSecs))) {
                    continue;
                }
            }

            $channel = $delivery->channel;
            if (! $channel || $channel->status !== 'active') {
                continue;
            }

            if ($channel->type === 'ftp') {
                continue;
            }

            if ($channel->type === 'webhook') {
                $config = is_string($channel->config) ? json_decode($channel->config, true) : $channel->config;
                if (empty($config['url'])) {
                    continue;
                }

                if ($delivery->deliverable_type === 'story') {
                    $story = $stories->get($delivery->deliverable_id);
                    if (! $story) {
                        $delivery->update([
                            'status' => 'failed',
                            'error' => 'Story not found',
                            'attempt_count' => $delivery->attempt_count + 1,
                        ]);

                        continue;
                    }

                    $hasPrior = $priorSuccessPairs->contains(
                        fn ($row) => (int) $row->deliverable_id === (int) $story->id
                            && (int) $row->channel_id === (int) $delivery->channel_id
                            && (int) $row->id !== (int) $delivery->id
                    );
                    $event = $story->status === 'killed'
                        ? 'story.killed'
                        : ($hasPrior ? 'story.updated' : 'story.published');

                    $activeIds = $delivery->client ? ($activePkgRows[$delivery->client->id] ?? []) : [];
                    $res = $dispatcher->send($story, $delivery->client, $channel, $event, $linkedPackageIds, $activeIds);

                    if ($res['ok']) {
                        $delivery->update([
                            'status' => 'sent',
                            'sent_at' => now(),
                            'response_code' => $res['status'],
                            'error' => null,
                        ]);
                        $clients->recordChannelSuccess($channel->id);
                    } else {
                        $this->handleFailure($delivery, $clients, $maxRetries, $autoPauseThreshold, $res['status'], (string) $res['error']);
                    }
                }
            }
        }
    }

    private function handleFailure(Delivery $delivery, ClientRepository $clients, int $maxRetries, int $autoPauseThreshold, ?int $code, string $error)
    {
        $newCount = $delivery->attempt_count + 1;

        $delivery->update([
            'status' => 'failed',
            'attempt_count' => $newCount,
            'response_code' => $code,
            'error' => substr($error, 0, 1000),
        ]);

        $clients->recordChannelFailure($delivery->channel_id, $autoPauseThreshold);
    }
}
