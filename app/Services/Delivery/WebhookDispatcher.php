<?php

namespace App\Services\Delivery;

use App\Models\Client;
use App\Models\ClientChannel;
use App\Models\Story;
use Illuminate\Support\Facades\Http;

class WebhookDispatcher
{
    public function __construct(
        private WebhookPayloadBuilder $payloadBuilder,
        private MediaEntitlementService $mediaEntitlement,
        private WebhookSigner $signer,
    ) {}

    /**
     * Dispatch a single signed webhook payload with client-entitled media filtering.
     *
     * @param  array<int, array<int, int>>|null  $linkedPackageIds
     * @param  array<int, int>|null  $activePackageIds
     * @param  array<string, mixed>|null  $entitlement
     * @return array{ok: bool, status: ?int, error: ?string}
     */
    public function send(
        Story $story,
        ?Client $client,
        ClientChannel $channel,
        string $event = 'story.published',
        ?array $linkedPackageIds = null,
        ?array $activePackageIds = null,
        ?array $entitlement = null,
    ): array {
        $config = is_string($channel->config)
            ? json_decode($channel->config, true)
            : (array) ($channel->config ?? []);

        if (empty($config['url'])) {
            return ['ok' => false, 'status' => null, 'error' => 'Webhook URL missing'];
        }

        $visibleMedia = [];
        if ($client !== null) {
            $visibleMedia = ($linkedPackageIds !== null && $activePackageIds !== null)
                ? $this->mediaEntitlement->visibleMediaForWithLinks(
                    $client,
                    $story->media,
                    $linkedPackageIds,
                    $activePackageIds,
                    $entitlement
                )
                : $this->mediaEntitlement->visibleMediaFor($client, $story->media);
        }

        $payload = $this->payloadBuilder->build($story, $event, $visibleMedia);
        $jsonPayload = (string) json_encode($payload);
        $secret = (string) ($config['signing_secret'] ?? '');
        $headers = $this->signer->headers($jsonPayload, $secret, $event);

        try {
            $response = Http::withHeaders($headers)
                ->timeout(5)
                ->withBody($jsonPayload, 'application/json')
                ->post((string) $config['url']);

            if ($response->successful()) {
                return ['ok' => true, 'status' => $response->status(), 'error' => null];
            }

            return ['ok' => false, 'status' => $response->status(), 'error' => (string) $response->body()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => null, 'error' => $e->getMessage()];
        }
    }
}
