<?php

namespace App\Services\Billing;

use App\Models\Client;
use App\Models\ClientEntitlementOverride;
use App\Models\ClientPackage;
use App\Models\Delivery;
use App\Models\Download;
use Symfony\Component\HttpKernel\Exception\HttpException;

class QuotaService
{
    /**
     * Returns quotas and current calendar-month usage for a client.
     */
    public function getUsage(Client $client): array
    {
        $limits = $this->getQuotaLimits($client);
        $storiesQuota = $limits['stories_quota'];
        $mediaQuota = $limits['media_quota'];

        $now = now();
        $monthStart = $now->copy()->startOfMonth();
        $monthEnd = $now->copy()->endOfMonth();

        $deliveriesCount = Delivery::where('client_id', $client->id)
            ->where('deliverable_type', 'story')
            ->where('status', 'sent')
            ->whereBetween('created_at', [$monthStart, $monthEnd])
            ->count();

        $storyDownloadsCount = Download::where('client_id', $client->id)
            ->where('item_type', 'story')
            ->whereBetween('created_at', [$monthStart, $monthEnd])
            ->count();

        $storiesUsed = $deliveriesCount + $storyDownloadsCount;

        $mediaUsed = Download::where('client_id', $client->id)
            ->where('item_type', 'media')
            ->whereBetween('created_at', [$monthStart, $monthEnd])
            ->count();

        return [
            'stories_quota' => $storiesQuota,
            'stories_used' => $storiesUsed,
            'media_quota' => $mediaQuota,
            'media_used' => $mediaUsed,
        ];
    }

    /**
     * Resolve package quota union + explicit per-client overrides.
     * Add-on packages grant access, but do not increase base quotas.
     *
     * @return array{stories_quota: int|null, media_quota: int|null}
     */
    public function getQuotaLimits(Client $client): array
    {
        $rows = ClientPackage::query()
            ->currentlyActiveJoined()
            ->where('client_packages.client_id', $client->id)
            ->get(['packages.stories_quota', 'packages.media_quota', 'packages.entitlement_filter']);

        $basePackages = $rows->filter(function ($row) {
            $filter = is_string($row->entitlement_filter)
                ? json_decode($row->entitlement_filter, true)
                : (array) $row->entitlement_filter;

            return empty($filter['is_addon']);
        });

        $storiesQuota = $this->unionQuota($basePackages->pluck('stories_quota')->all());
        $mediaQuota = $this->unionQuota($basePackages->pluck('media_quota')->all());

        $override = ClientEntitlementOverride::where('client_id', $client->id)->first();
        if ($override?->override_stories_quota) {
            $storiesQuota = $override->stories_quota;
        }
        if ($override?->override_media_quota) {
            $mediaQuota = $override->media_quota;
        }

        return [
            'stories_quota' => $storiesQuota,
            'media_quota' => $mediaQuota,
        ];
    }

    /**
     * Union quotas: any unlimited base package makes the union unlimited;
     * otherwise clients receive the highest numeric limit.
     *
     * @param  array<int, mixed>  $values
     */
    private function unionQuota(array $values): ?int
    {
        if ($values === []) {
            return 0;
        }

        if (in_array(null, $values, true)) {
            return null;
        }

        return max(array_map(static fn ($value) => (int) $value, $values));
    }

    public function canDownloadMedia(Client $client): bool
    {
        $usage = $this->getUsage($client);

        if ($usage['media_quota'] === null) {
            return true;
        }

        return $usage['media_used'] < $usage['media_quota'];
    }

    public function canDownloadStory(Client $client): bool
    {
        $usage = $this->getUsage($client);

        if ($usage['stories_quota'] === null) {
            return true;
        }

        return $usage['stories_used'] < $usage['stories_quota'];
    }

    /**
     * @throws HttpException
     */
    public function assertCanDownloadMedia(Client $client): void
    {
        if (! $this->canDownloadMedia($client)) {
            throw new HttpException(429, 'Monthly media download quota exceeded.');
        }
    }

    /**
     * @throws HttpException
     */
    public function assertCanDownloadStory(Client $client): void
    {
        if (! $this->canDownloadStory($client)) {
            throw new HttpException(429, 'Monthly story quota exceeded.');
        }
    }

    /**
     * Persist per-client quota overrides and return recalculated usage.
     */
    public function saveClientOverrides(Client $client, ?int $storiesQuota, ?int $mediaQuota, ?int $actorId = null): array
    {
        ClientEntitlementOverride::updateOrCreate(
            ['client_id' => $client->id],
            [
                'override_stories_quota' => $storiesQuota !== null,
                'stories_quota' => $storiesQuota,
                'override_media_quota' => $mediaQuota !== null,
                'media_quota' => $mediaQuota,
                'updated_by' => $actorId ?? auth()->id(),
            ]
        );

        return $this->getUsage($client->fresh());
    }

    public function clearClientOverrides(int $clientId): void
    {
        ClientEntitlementOverride::where('client_id', $clientId)->delete();
    }
}
