<?php

namespace App\Livewire\Admin;

use App\Services\PackageService;
use App\Services\RbacService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Log;
use Livewire\Component;

class PackagesManager extends Component
{
    // Modals visibility
    public bool $showPkgModal = false;

    public bool $showAoModal = false;

    public bool $showArchiveModal = false;

    // Package editor state
    public ?int $editingPkgId = null;

    public string $pkgName = '';

    public string $pkgPrice = '';

    public string $pkgGrad = 'g1';

    public string $pkgDesc = '';

    public string $pkgWire = 'Full wire — all categories';

    public string $pkgStoriesQuota = '';

    public string $pkgMediaQuota = '';

    public bool $pkgPhotos = true;

    public bool $pkgVideo = true;

    public bool $pkgExcl = false;

    public bool $pkgApi = true;

    public bool $pkgSupport = false;

    // Add-on editor state
    public ?int $editingAoId = null;

    public string $aoName = '';

    public string $aoPrice = '';

    public string $aoDesc = '';

    public array $aoTiers = ['Premium', 'Standard'];

    // Archive / Reassign state
    public ?int $archiveTargetId = null;

    public ?int $reassignPkgId = null;

    // Public stats array for state assertion
    public array $stats = [];

    public function mount(RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'packages', 'view');
    }

    private function assertSystemAdmin(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403, 'Only a System Admin can change package entitlements.');
    }

    private function isSystemAdmin(): bool
    {
        return (bool) auth()->user()?->isSuperAdmin();
    }

    public function openPkgModal(?int $id = null): void
    {
        $this->assertSystemAdmin();
        $this->resetValidation();
        $this->editingPkgId = $id;

        if ($id) {
            $p = app(PackageService::class)->findOrFail($id);
            $filter = (array) ($p->entitlement_filter ?? []);

            $this->pkgName = $p->name;
            $this->pkgPrice = (string) (int) $p->price_monthly;
            $this->pkgDesc = $p->description ?? '';
            $this->pkgGrad = $filter['grad'] ?? 'g1';
            $this->pkgWire = $filter['wire'] ?? 'Full wire — all categories';
            $this->pkgStoriesQuota = $p->stories_quota === null ? '' : (string) $p->stories_quota;
            $this->pkgMediaQuota = $p->media_quota === null ? '' : (string) $p->media_quota;
            $this->pkgPhotos = in_array('photo', (array) ($filter['media_kinds'] ?? []), true);
            $this->pkgVideo = (bool) ($filter['video'] ?? true);
            $this->pkgExcl = (bool) ($filter['excl'] ?? false);
            $this->pkgApi = (bool) ($filter['api'] ?? true);
            $this->pkgSupport = (bool) ($filter['support'] ?? false);
        } else {
            $this->pkgName = '';
            $this->pkgPrice = '';
            $this->pkgDesc = '';
            $this->pkgGrad = 'g1';
            $this->pkgWire = 'Full wire — all categories';
            $this->pkgStoriesQuota = '';
            $this->pkgMediaQuota = '';
            $this->pkgPhotos = true;
            $this->pkgVideo = true;
            $this->pkgExcl = false;
            $this->pkgApi = true;
            $this->pkgSupport = false;
        }

        $this->showPkgModal = true;
    }

    public function closePkgModal(): void
    {
        $this->showPkgModal = false;
        $this->editingPkgId = null;
    }

    public function setPkgGrad(string $grad): void
    {
        if (in_array($grad, ['g1', 'g2', 'g3', 'g4', 'g5', 'g6', 'g7', 'g8'], true)) {
            $this->pkgGrad = $grad;
        }
    }

    public function savePkg(string $status, RbacService $rbac): void
    {
        $this->assertSystemAdmin();
        $rbac->assertCan(auth()->user(), 'packages', $this->editingPkgId ? 'edit' : 'create');

        $this->validate([
            'pkgName' => 'required|string|max:120',
            'pkgPrice' => 'required|numeric|min:0',
            'pkgStoriesQuota' => 'nullable|integer|min:0|max:100000000',
            'pkgMediaQuota' => 'nullable|integer|min:0|max:100000000',
        ], [
            'pkgName.required' => 'Package name is required',
            'pkgPrice.required' => 'Set a monthly price',
            'pkgPrice.numeric' => 'Price must be a valid number',
        ]);

        $isEdit = (bool) $this->editingPkgId;
        app(PackageService::class)->savePackage($this->editingPkgId, [
            'name' => $this->pkgName,
            'price' => $this->pkgPrice,
            'desc' => $this->pkgDesc,
            'grad' => $this->pkgGrad,
            'wire' => $this->pkgWire,
            'stories_quota' => $this->pkgStoriesQuota === '' ? null : (int) $this->pkgStoriesQuota,
            'media_quota' => $this->pkgMediaQuota === '' ? null : (int) $this->pkgMediaQuota,
            'photos' => $this->pkgPhotos,
            'video' => $this->pkgVideo,
            'excl' => $this->pkgExcl,
            'api' => $this->pkgApi,
            'support' => $this->pkgSupport,
        ], $status);

        $this->dispatch('toast', message: $isEdit
            ? '<b>'.e($this->pkgName).'</b> updated'
            : '<b>'.e($this->pkgName).'</b> created as '.($status === 'live' ? 'live' : 'draft'));

        $this->closePkgModal();
    }

    public function duplicatePkg(int $id, RbacService $rbac): void
    {
        $this->assertSystemAdmin();
        $rbac->assertCan(auth()->user(), 'packages', 'create');

        $copy = app(PackageService::class)->duplicatePackage($id);
        $this->dispatch('toast', message: 'Duplicated as draft — <b>'.e($copy->name).'</b>');
    }

    public function openArchiveModal(int $id, RbacService $rbac): void
    {
        $this->assertSystemAdmin();
        $rbac->assertCan(auth()->user(), 'packages', 'edit');

        $this->archiveTargetId = $id;
        $this->reassignPkgId = null;
        $this->showArchiveModal = true;
    }

    public function closeArchiveModal(): void
    {
        $this->showArchiveModal = false;
        $this->archiveTargetId = null;
        $this->reassignPkgId = null;
    }

    public function confirmArchive(RbacService $rbac): void
    {
        $this->assertSystemAdmin();
        $rbac->assertCan(auth()->user(), 'packages', 'edit');

        if (! $this->archiveTargetId) {
            return;
        }

        $res = app(PackageService::class)->archivePackage($this->archiveTargetId, $this->reassignPkgId);
        if ($res['moved'] > 0 && $res['targetName'] !== null) {
            $this->dispatch('toast', message: '<b>'.$res['moved'].'</b> clients moved to <b>'.e($res['targetName']).'</b>');
        }

        $this->dispatch('toast', message: '<b>'.e($res['pkg']->name).'</b> archived');
        $this->closeArchiveModal();
    }

    public function restorePkg(int $id, RbacService $rbac): void
    {
        $this->assertSystemAdmin();
        $rbac->assertCan(auth()->user(), 'packages', 'edit');

        $pkg = app(PackageService::class)->restorePackage($id);
        $this->dispatch('toast', message: '<b>'.e($pkg->name).'</b> restored to live');
    }

    public function deletePkg(int $id, RbacService $rbac): void
    {
        try {
            $this->assertSystemAdmin();
            $rbac->assertCan(auth()->user(), 'packages', 'delete');

            $res = app(PackageService::class)->deletePackage($id);
            if (! $res['deleted']) {
                $this->dispatch('toast', message: 'This package has subscription history and cannot be deleted. Archive it instead.');

                return;
            }

            $this->dispatch('toast', message: 'Package deleted');
        } catch (\Throwable $e) {
            Log::warning('PackagesManager::deletePkg failed', ['package_id' => $id, 'error' => $e->getMessage()]);
            $this->dispatch('toast', message: 'Failed to delete package. Please try again.');
        }
    }

    public function openAoModal(?int $id = null): void
    {
        $this->assertSystemAdmin();
        $this->resetValidation();
        $this->editingAoId = $id;

        if ($id) {
            $ao = app(PackageService::class)->findOrFail($id);
            $filter = (array) ($ao->entitlement_filter ?? []);

            $this->aoName = $ao->name;
            $this->aoPrice = (string) (int) $ao->price_monthly;
            $this->aoDesc = $ao->description ?? '';
            $this->aoTiers = (array) ($filter['tiers'] ?? ['Premium', 'Standard']);
        } else {
            $this->aoName = '';
            $this->aoPrice = '';
            $this->aoDesc = '';
            $this->aoTiers = ['Premium', 'Standard'];
        }

        $this->showAoModal = true;
    }

    public function closeAoModal(): void
    {
        $this->showAoModal = false;
        $this->editingAoId = null;
    }

    public function toggleAoTier(string $tier): void
    {
        if (in_array($tier, $this->aoTiers, true)) {
            $this->aoTiers = array_values(array_diff($this->aoTiers, [$tier]));
        } else {
            $this->aoTiers[] = $tier;
        }
    }

    public function saveAo(RbacService $rbac): void
    {
        $this->assertSystemAdmin();
        $rbac->assertCan(auth()->user(), 'packages', $this->editingAoId ? 'edit' : 'create');

        $this->validate([
            'aoName' => 'required|string|max:120',
            'aoPrice' => 'required|numeric|min:0',
            'aoTiers' => 'required|array|min:1',
        ], [
            'aoName.required' => 'Add-on name is required',
            'aoPrice.required' => 'Set a monthly price',
            'aoTiers.min' => 'Pick at least one package tier',
        ]);

        $isEdit = (bool) $this->editingAoId;
        app(PackageService::class)->saveAddon($this->editingAoId, [
            'name' => $this->aoName,
            'price' => $this->aoPrice,
            'desc' => $this->aoDesc,
            'tiers' => $this->aoTiers,
        ]);

        $this->dispatch('toast', message: $isEdit
            ? '<b>'.e($this->aoName).'</b> updated'
            : '<b>'.e($this->aoName).'</b> created as draft — toggle it live when ready');

        $this->closeAoModal();
    }

    public function toggleAoStatus(int $id, RbacService $rbac): void
    {
        $this->assertSystemAdmin();
        $rbac->assertCan(auth()->user(), 'packages', 'edit');

        $res = app(PackageService::class)->toggleAddonStatus($id);
        $this->dispatch('toast', message: '<b>'.e($res['addon']->name).'</b> is now '.($res['live'] ? 'live' : 'draft'));
    }

    public function deleteAo(int $id, RbacService $rbac): void
    {
        try {
            $this->assertSystemAdmin();
            $rbac->assertCan(auth()->user(), 'packages', 'delete');

            $res = app(PackageService::class)->deletePackage($id);
            if (! $res['deleted']) {
                $this->dispatch('toast', message: '<b>'.$res['refs'].'</b> subscriptions reference this add-on — archive it instead');

                return;
            }

            $this->dispatch('toast', message: 'Add-on deleted');
        } catch (\Throwable $e) {
            Log::warning('PackagesManager::deleteAo failed', ['addon_id' => $id, 'error' => $e->getMessage()]);
            $this->dispatch('toast', message: 'Failed to delete add-on. Please try again.');
        }
    }

    public function render(): View
    {
        $data = app(PackageService::class)->dashboardData();
        $this->stats = $data['stats'];
        $formattedPkgs = $data['packages'];

        return view('livewire.admin.packages-manager', [
            'packages' => $formattedPkgs,
            'addOns' => $data['addOns'],
            'stats' => $data['stats'],
            'archiveTargetPkg' => $this->archiveTargetId ? $formattedPkgs->firstWhere('id', $this->archiveTargetId) : null,
            'reassignOptions' => $formattedPkgs->where('id', '!=', $this->archiveTargetId)->where('status', 'live'),
            'isSystemAdmin' => $this->isSystemAdmin(),
        ]);
    }
}
