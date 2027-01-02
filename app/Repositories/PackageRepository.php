<?php

namespace App\Repositories;

use App\Models\ClientPackage;
use App\Models\Package;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;

class PackageRepository
{
    // ─── Read Methods ───────────────────────────────────────────

    public function findOrFail(int $id): Package
    {
        return Package::findOrFail($id);
    }

    public function findByCode(string $code): ?Package
    {
        return Package::where('code', $code)->first();
    }

    public function codeExists(string $code, ?int $excludeId = null): bool
    {
        return Package::where('code', $code)
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->exists();
    }

    public function all(): Collection
    {
        return Package::all();
    }

    public function activePackages(): Collection
    {
        return Package::where('status', 'active')->get();
    }

    public function distributionPreviewTiers(): Collection
    {
        return Package::whereIn('code', ['PREMIUM-BUNDLE', 'STANDARD-NEWS', 'BASIC-NEWS'])
            ->where('status', 'active')
            ->orderByRaw("CASE WHEN code = 'PREMIUM-BUNDLE' THEN 1 WHEN code = 'STANDARD-NEWS' THEN 2 ELSE 3 END")
            ->get(['id', 'code', 'name', 'stories_quota', 'media_quota', 'entitlement_filter']);
    }

    public function subscriberCount(int $packageId): int
    {
        return ClientPackage::currentlyActive()
            ->where('package_id', $packageId)
            ->count();
    }

    public function totalClientCount(int $packageId): int
    {
        return ClientPackage::where('package_id', $packageId)->count();
    }

    public function activeSubscribersWithClients(): Collection
    {
        return ClientPackage::with('client')
            ->currentlyActive()
            ->get();
    }

    public function getActiveEntitlements(): SupportCollection
    {
        return ClientPackage::query()
            ->currentlyActiveJoined()
            ->select('client_packages.client_id', 'packages.entitlement_filter')
            ->get();
    }

    public function activeSubscriptionsForClient(int $clientId, bool $excludeAddons = false): Collection
    {
        $subs = ClientPackage::with('package')
            ->currentlyActive()
            ->where('client_id', $clientId)
            ->get();

        if (! $excludeAddons) {
            return $subs;
        }

        return $subs->filter(fn (ClientPackage $cp) => ! ($cp->package?->isAddon() ?? false))->values();
    }

    // ─── Write Methods ─────────────────────────────────────────

    public function create(array $data): Package
    {
        return Package::create($data);
    }

    public function update(Package $package, array $data): Package
    {
        $package->update($data);

        return $package->refresh();
    }

    public function delete(Package $package): bool
    {
        return $package->delete();
    }

    public function reassignSubscribers(int $fromPackageId, int $toPackageId): int
    {
        return ClientPackage::where('package_id', $fromPackageId)
            ->where('status', 'active')
            ->update(['package_id' => $toPackageId]);
    }
}
