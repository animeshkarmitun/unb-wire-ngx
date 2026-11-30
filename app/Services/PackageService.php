<?php

namespace App\Services;

use App\Models\Package;
use App\Repositories\PackageRepository;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class PackageService
{
    public function __construct(private ?PackageRepository $packages = null) {}

    private function repo(): PackageRepository
    {
        return $this->packages ??= app(PackageRepository::class);
    }

    public function findOrFail(int $id): Package
    {
        return $this->repo()->findOrFail($id);
    }

    public function savePackage(?int $id, array $payload, string $status): Package
    {
        $filter = [
            'is_addon' => false,
            'grad' => $payload['grad'],
            'wire' => $payload['wire'],
            'video' => (bool) $payload['video'],
            'excl' => (bool) $payload['excl'],
            'api' => (bool) $payload['api'],
            'support' => (bool) $payload['support'],
            'ui_status' => $status === 'live' ? 'live' : 'draft',
            'languages' => ['en', 'bn'],
            'media_kinds' => array_values(array_filter([
                ! empty($payload['photos']) ? 'photo' : null,
                ! empty($payload['video']) ? 'video' : null,
            ])),
        ];

        $attributes = [
            'name' => $payload['name'],
            'price_monthly' => $payload['price'],
            'description' => ($payload['desc'] ?? '') !== '' ? $payload['desc'] : null,
            'entitlement_filter' => $filter,
            'stories_quota' => $payload['stories_quota'],
            'media_quota' => $payload['media_quota'],
            'status' => $status === 'live' ? 'active' : 'archived',
        ];

        if ($id) {
            return $this->repo()->update($this->repo()->findOrFail($id), $attributes);
        }

        return $this->repo()->create(array_merge($attributes, [
            'code' => $this->uniqueCode(substr(strtoupper(Str::slug($payload['name'])), 0, 28)),
            'kind' => 'bundle',
        ]));
    }

    public function duplicatePackage(int $id): Package
    {
        $orig = $this->repo()->findOrFail($id);
        $filter = (array) ($orig->entitlement_filter ?? []);
        $filter['ui_status'] = 'draft';
        $newName = $orig->name.' (copy)';

        return $this->repo()->create([
            'code' => $this->uniqueCode(substr(strtoupper(Str::slug($newName)), 0, 28)),
            'name' => $newName,
            'kind' => $orig->kind,
            'description' => $orig->description,
            'stories_quota' => $orig->stories_quota,
            'media_quota' => $orig->media_quota,
            'price_monthly' => $orig->price_monthly,
            'entitlement_filter' => $filter,
            'status' => 'archived',
        ]);
    }

    /**
     * @return array{pkg: Package, moved: int, targetName: ?string}
     */
    public function archivePackage(int $id, ?int $reassignPkgId): array
    {
        $repo = $this->repo();
        $pkg = $repo->findOrFail($id);
        $activeCount = $repo->subscriberCount($pkg->id);
        $moved = 0;
        $targetName = null;

        if ($activeCount > 0 && $reassignPkgId) {
            $target = $repo->findOrFail($reassignPkgId);
            $repo->reassignSubscribers($pkg->id, $target->id);
            $moved = $activeCount;
            $targetName = $target->name;
        }

        $filter = (array) ($pkg->entitlement_filter ?? []);
        $filter['ui_status'] = 'archived';

        $updated = $repo->update($pkg, [
            'status' => 'archived',
            'entitlement_filter' => $filter,
        ]);

        return ['pkg' => $updated, 'moved' => $moved, 'targetName' => $targetName];
    }

    public function restorePackage(int $id): Package
    {
        $repo = $this->repo();
        $pkg = $repo->findOrFail($id);
        $filter = (array) ($pkg->entitlement_filter ?? []);
        $filter['ui_status'] = 'live';

        return $repo->update($pkg, [
            'status' => 'active',
            'entitlement_filter' => $filter,
        ]);
    }

    /**
     * @return array{deleted: bool, refs: int}
     */
    public function deletePackage(int $id): array
    {
        $repo = $this->repo();
        $pkg = $repo->findOrFail($id);
        $refs = $repo->totalClientCount($pkg->id);

        if ($refs > 0) {
            return ['deleted' => false, 'refs' => $refs];
        }

        $repo->delete($pkg);

        return ['deleted' => true, 'refs' => 0];
    }

    public function saveAddon(?int $id, array $payload): Package
    {
        $repo = $this->repo();

        if ($id) {
            $ao = $repo->findOrFail($id);
            $filter = (array) ($ao->entitlement_filter ?? []);
            $filter['tiers'] = $payload['tiers'];

            return $repo->update($ao, [
                'name' => $payload['name'],
                'price_monthly' => $payload['price'],
                'description' => ($payload['desc'] ?? '') !== '' ? $payload['desc'] : null,
                'entitlement_filter' => $filter,
            ]);
        }

        $countExisting = $repo->all()->filter(fn ($p) => ! empty(((array) ($p->entitlement_filter ?? []))['is_addon']))->count();
        $grads = ['g1', 'g2', 'g3', 'g4', 'g5', 'g6', 'g7', 'g8'];

        return $repo->create([
            'code' => $this->uniqueCode(substr('ADDON-'.strtoupper(Str::slug($payload['name'])), 0, 28)),
            'name' => $payload['name'],
            'kind' => 'news',
            'description' => ($payload['desc'] ?? '') !== '' ? $payload['desc'] : null,
            'price_monthly' => $payload['price'],
            'entitlement_filter' => [
                'is_addon' => true,
                'tiers' => $payload['tiers'],
                'grad' => $grads[($countExisting + 1) % 8],
                'ui_status' => 'draft',
                'languages' => ['en', 'bn'],
                'media_kinds' => ['photo'],
            ],
            'status' => 'archived',
        ]);
    }

    /**
     * @return array{addon: Package, live: bool}
     */
    public function toggleAddonStatus(int $id): array
    {
        $repo = $this->repo();
        $ao = $repo->findOrFail($id);
        $filter = (array) ($ao->entitlement_filter ?? []);
        $newLive = $ao->status !== 'active';
        $filter['ui_status'] = $newLive ? 'live' : 'draft';

        $updated = $repo->update($ao, [
            'status' => $newLive ? 'active' : 'archived',
            'entitlement_filter' => $filter,
        ]);

        return ['addon' => $updated, 'live' => $newLive];
    }

    /**
     * Build packages, add-ons, subscriber lists, and MRR stats for PackagesManager.
     *
     * @return array{packages: Collection, addOns: Collection, stats: array<string, mixed>}
     */
    public function dashboardData(): array
    {
        $repo = $this->repo();
        $allPackages = $repo->all();
        $clientPackages = $repo->activeSubscribersWithClients();

        $subPackages = $allPackages->filter(fn ($p) => empty(((array) ($p->entitlement_filter ?? []))['is_addon']));
        $addOns = $allPackages->filter(fn ($p) => ! empty(((array) ($p->entitlement_filter ?? []))['is_addon']));

        $formattedPkgs = $subPackages->map(function ($p) use ($clientPackages) {
            $filter = (array) ($p->entitlement_filter ?? []);
            $clientList = $clientPackages->where('package_id', $p->id)->map(function ($cp) {
                $c = $cp->client;
                if (! $c) {
                    return null;
                }
                $notes = is_array($c->notes) ? $c->notes : json_decode($c->notes ?? '[]', true);
                $nameWords = preg_split('/\s+/', trim($c->name));
                $ini = count($nameWords) >= 2
                    ? strtoupper(substr($nameWords[0], 0, 1).substr($nameWords[1], 0, 1))
                    : strtoupper(substr($c->name, 0, 2));

                return [
                    'id' => $c->id,
                    'name' => $c->name,
                    'ini' => $notes['ini'] ?? $ini,
                    'grad' => $notes['grad'] ?? 'g1',
                ];
            })->filter()->values();

            $uiStatus = $p->status === 'active' ? 'live' : ($filter['ui_status'] ?? 'archived');

            return (object) [
                'id' => $p->id,
                'code' => $p->code,
                'name' => $p->name,
                'price' => (float) $p->price_monthly,
                'desc' => $p->description ?? '',
                'grad' => $filter['grad'] ?? 'g1',
                'status' => $uiStatus,
                'wire' => $filter['wire'] ?? 'Full wire — all categories',
                'stories_quota' => $p->stories_quota,
                'media_quota' => $p->media_quota,
                'photos' => in_array('photo', (array) ($filter['media_kinds'] ?? []), true),
                'video' => (bool) ($filter['video'] ?? in_array('video', (array) ($filter['media_kinds'] ?? []), true)),
                'excl' => (bool) ($filter['excl'] ?? false),
                'api' => (bool) ($filter['api'] ?? true),
                'support' => (bool) ($filter['support'] ?? false),
                'clients' => $clientList,
            ];
        });

        $formattedAddOns = $addOns->map(function ($a) use ($clientPackages) {
            $filter = (array) ($a->entitlement_filter ?? []);
            $clientNames = $clientPackages->where('package_id', $a->id)->map(fn ($cp) => $cp->client?->name)->filter()->values();
            $uiStatus = $a->status === 'active' ? 'live' : ($filter['ui_status'] ?? 'draft');

            return (object) [
                'id' => $a->id,
                'code' => $a->code,
                'name' => $a->name,
                'price' => (float) $a->price_monthly,
                'desc' => $a->description ?? '',
                'grad' => $filter['grad'] ?? 'g2',
                'status' => $uiStatus,
                'tiers' => (array) ($filter['tiers'] ?? ['Premium', 'Standard']),
                'clients' => $clientNames,
            ];
        });

        $mrr = 0;
        foreach ($formattedPkgs->where('status', 'live') as $p) {
            $mrr += $p->price * count($p->clients);
        }
        foreach ($formattedAddOns->where('status', 'live') as $a) {
            $mrr += $a->price * count($a->clients);
        }

        $formattedMrr = $mrr >= 100000
            ? '৳'.rtrim(rtrim(number_format($mrr / 100000, 1), '0'), '.').' lakh'
            : '৳'.number_format($mrr);

        return [
            'packages' => $formattedPkgs,
            'addOns' => $formattedAddOns,
            'stats' => [
                'live_packages' => $formattedPkgs->where('status', 'live')->count(),
                'live_addons' => $formattedAddOns->where('status', 'live')->count(),
                'clients_covered' => $clientPackages->pluck('client_id')->unique()->count(),
                'mrr' => $formattedMrr,
            ],
        ];
    }

    private function uniqueCode(string $baseCode): string
    {
        $code = $baseCode;
        $counter = 1;
        while ($this->repo()->codeExists($code)) {
            $code = $baseCode.'-'.$counter++;
        }

        return $code;
    }
}
