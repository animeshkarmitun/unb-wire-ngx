<?php

namespace App\Livewire\Admin;

use App\Models\Client;
use App\Repositories\ClientRepository;
use App\Repositories\PackageRepository;
use App\Services\Billing\QuotaService;
use App\Services\ClientChannelService;
use App\Services\ClientService;
use App\Services\PortalAccountService;
use App\Services\RbacService;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ClientsManager extends Component
{
    use WithPagination;

    // Filters and sorting
    public string $search = '';

    public string $statusFilter = 'all'; // all, active, paused, deactivated

    public string $tierFilter = 'all';   // all, Premium, Standard, Basic

    public string $sort = 'name';        // name, renewal, usage

    // Multi-selection for bulk actions
    public array $selectedIds = [];

    public string $bulkPackage = '';

    // KPI stats
    public array $stats = [];

    // Detail drawer state
    public ?int $selectedId = null;

    public string $drawerTab = 'overview'; // overview, channels, package, activity

    public string $clientNoteText = '';

    // Channels tab state
    public string $newEmailRecipient = '';

    public string $ftpHost = '';

    public string $ftpUser = '';

    public string $ftpPort = '21';

    public string $ftpPass = '';

    public string $apiKey = '';

    public bool $showApiKey = false;

    public bool $confirmRegen = false;

    public string $webhookUrl = '';

    // Package tab state
    public string $drawerPackageName = '';

    public array $drawerAddons = [];

    public string $drawerEffective = 'Immediately (prorated)';

    // COS-79: per-client quota overrides (System Admin only)
    public string $overrideStoriesQuota = '';

    public string $overrideMediaQuota = '';

    // Modals
    public bool $showPauseModal = false;

    public ?int $pauseClientId = null;

    public string $pauseReason = 'Payment hold';

    public string $pauseNote = '';

    public ?string $pauseResumeDate = null;

    public bool $showDeactModal = false;

    public ?int $deactClientId = null;

    public bool $deactConfirmed = false;

    // 3-step Onboard Wizard
    public bool $showOnboardModal = false;

    public int $wizStep = 1;

    public string $wName = '';

    public string $wType = 'National daily';

    public string $wCity = 'Dhaka';

    public string $wContact = '';

    public string $wEmail = '';

    public string $wPackage = 'Premium Wire + Media';

    public array $wAddons = [];

    public array $wChannels = ['email'];

    // Portal User Invite Modal
    public bool $showPortalInviteModal = false;

    public string $portalInviteName = '';

    public string $portalInviteEmail = '';

    protected array $validationAttributes = [
        'wName' => 'organisation name',
        'wEmail' => 'contact email',
        'portalInviteName' => 'name',
        'portalInviteEmail' => 'email',
        'overrideStoriesQuota' => 'stories quota',
        'overrideMediaQuota' => 'media quota',
    ];

    public string $portalInviteRoleId = '';

    // ─── Filter Lifecycle ───────────────────────────────────────────

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedTierFilter(): void
    {
        $this->resetPage();
    }

    public function updatedSort(): void
    {
        $this->resetPage();
    }

    public function setStatusFilter(string $status): void
    {
        $this->statusFilter = $status;
        $this->resetPage();
    }

    // ─── Multi-selection ────────────────────────────────────────────

    public function toggleSelect(int $id): void
    {
        if (in_array($id, $this->selectedIds)) {
            $this->selectedIds = array_values(array_diff($this->selectedIds, [$id]));
        } else {
            $this->selectedIds[] = $id;
        }
    }

    public function toggleSelectAll(bool $checked, array $visibleIds = []): void
    {
        if ($checked) {
            $this->selectedIds = array_values(array_unique(array_merge($this->selectedIds, $visibleIds)));
        } else {
            $this->selectedIds = array_values(array_diff($this->selectedIds, $visibleIds));
        }
    }

    public function clearSelection(): void
    {
        $this->selectedIds = [];
    }

    // ─── Bulk Actions ───────────────────────────────────────────────

    public function bulkPause(RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'clients', 'edit');

        if (empty($this->selectedIds)) {
            $this->dispatch('toast', message: 'No clients selected');

            return;
        }

        $count = app(ClientService::class)->bulkPause($this->selectedIds);

        $this->clearSelection();
        $this->dispatch('toast', message: "<b>{$count}</b> client".($count === 1 ? '' : 's').' paused — deliveries held');
    }

    public function bulkApplyPackage(RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'clients', 'edit');

        if (empty($this->bulkPackage)) {
            $this->dispatch('toast', message: 'Choose a package first');

            return;
        }

        if (empty($this->selectedIds)) {
            $this->dispatch('toast', message: 'No clients selected');

            return;
        }

        $count = app(ClientService::class)->bulkApplyPackage($this->selectedIds, $this->bulkPackage);

        $this->clearSelection();
        $this->bulkPackage = '';
        $this->dispatch('toast', message: "Package updated for <b>{$count}</b> clients");
    }

    // ─── Drawer Management ──────────────────────────────────────────

    public function selectClient(int $id): void
    {
        $this->selectedId = $id;
        $this->drawerTab = 'overview';
        $this->initDrawerFields($id);
    }

    public function closeDrawer(): void
    {
        $this->selectedId = null;
        $this->showApiKey = false;
        $this->confirmRegen = false;
    }

    public function setDrawerTab(string $tab): void
    {
        $this->drawerTab = $tab;
        if ($this->selectedId) {
            $this->initDrawerFields($this->selectedId);
        }
    }

    private function initDrawerFields(int $id): void
    {
        $client = app(ClientRepository::class)->findWithAdminRelations($id);
        if (! $client) {
            return;
        }

        $service = app(ClientService::class);
        $meta = $service->getClientMeta($client);
        $this->clientNoteText = $meta['note_text'] ?? '';

        $ftpConfig = $client->clientChannels->firstWhere('type', 'ftp')?->config ?? [];
        $this->ftpHost = $ftpConfig['host'] ?? '';
        $this->ftpUser = $ftpConfig['username'] ?? ($ftpConfig['user'] ?? '');
        $this->ftpPort = (string) ($ftpConfig['port'] ?? '21');
        $this->ftpPass = $ftpConfig['password'] ?? ($ftpConfig['pass'] ?? '');

        // Raw API key is shown once on issuance/rotation, never loaded from DB
        $apiChan = $client->clientChannels->firstWhere('type', 'api') ?? $client->clientChannels->firstWhere('type', 'webhook');
        $apiConfig = $apiChan?->config ?? [];
        $this->apiKey = '';
        $this->webhookUrl = $apiConfig['url'] ?? ($apiConfig['webhook'] ?? ($apiConfig['endpoint'] ?? ''));
        $this->showApiKey = false;
        $this->confirmRegen = false;

        $baseSubscription = $client->clientPackages->first(function ($subscription) {
            $filter = (array) ($subscription->package?->entitlement_filter ?? []);

            return $subscription->package && empty($filter['is_addon']);
        });
        $this->drawerPackageName = $baseSubscription?->package?->name ?? ($meta['package_name'] ?? 'Standard Wire');
        $this->drawerAddons = $meta['addons'] ?? [];
        $this->drawerEffective = 'Immediately (prorated)';

        $override = $client->entitlementOverride;
        $this->overrideStoriesQuota = ($override && $override->override_stories_quota)
            ? ($override->stories_quota === null ? '' : (string) $override->stories_quota)
            : '';
        $this->overrideMediaQuota = ($override && $override->override_media_quota)
            ? ($override->media_quota === null ? '' : (string) $override->media_quota)
            : '';
    }

    public function saveQuotaOverrides(RbacService $rbac): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            $this->dispatch('toast', message: 'Only a System Admin can change quota overrides');

            return;
        }
        if (! $this->selectedId) {
            return;
        }

        $this->validate([
            'overrideStoriesQuota' => 'nullable|integer|min:0|max:100000000',
            'overrideMediaQuota' => 'nullable|integer|min:0|max:100000000',
        ]);

        $client = app(ClientRepository::class)->findWithRelations($this->selectedId);
        if (! $client) {
            return;
        }

        $usage = app(QuotaService::class)->saveClientOverrides(
            $client,
            $this->overrideStoriesQuota !== '' ? (int) $this->overrideStoriesQuota : null,
            $this->overrideMediaQuota !== '' ? (int) $this->overrideMediaQuota : null,
            auth()->id()
        );

        $this->dispatch('toast', message: 'Quota overrides saved — effective: '
            .($usage['stories_quota'] === null ? 'unlimited stories' : number_format($usage['stories_quota']).' stories')
            .' / '
            .($usage['media_quota'] === null ? 'unlimited media' : number_format($usage['media_quota']).' media'));
    }

    public function clearQuotaOverrides(RbacService $rbac): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            $this->dispatch('toast', message: 'Only a System Admin can change quota overrides');

            return;
        }
        if (! $this->selectedId) {
            return;
        }

        app(QuotaService::class)->clearClientOverrides($this->selectedId);
        $this->overrideStoriesQuota = '';
        $this->overrideMediaQuota = '';
        $this->dispatch('toast', message: 'Quota overrides cleared — inheriting package defaults');
    }

    // ─── Note & Channel Operations ──────────────────────────────────

    public function saveNote(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'clients', 'edit');
        $client = $this->selectedClient(['clientChannels']);
        if (! $client) {
            return;
        }

        app(ClientService::class)->saveNote($client, $this->clientNoteText);
        $this->dispatch('toast', message: 'Note saved');
    }

    public function toggleChannel(string $type, RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'clients', 'edit');
        if ($type === 'ftp' && ! config('unb.features.ftp_delivery', false)) {
            $this->dispatch('toast', message: 'FTP delivery is currently unavailable');

            return;
        }
        $client = $this->selectedClient(['clientChannels']);
        if (! $client) {
            return;
        }

        $service = app(ClientChannelService::class);
        $service->toggleChannel($client, $type);
        $client = app(ClientRepository::class)->findWithRelations($client->id, ['clientChannels']);

        if ($type === 'email') {
            $emOn = $service->resolveEmailConfig($client)['on'];
            $this->dispatch('toast', message: "<b>{$client->name}</b> — Email channel ".($emOn ? 'enabled' : 'disabled'));
        } else {
            $chanName = strtoupper($type);
            $channel = $client->clientChannels->firstWhere('type', $type);
            $isNowOn = ! $channel || $channel->status === 'active';
            $this->dispatch('toast', message: "<b>{$client->name}</b> — {$chanName} ".($isNowOn ? 'enabled' : 'disabled'));
        }

        $this->initDrawerFields($client->id);
    }

    public function addEmailRecipient(RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'clients', 'edit');
        $client = $this->selectedClient(['clientChannels']);
        if (! $client) {
            return;
        }

        $email = trim($this->newEmailRecipient);
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->dispatch('toast', message: 'Valid email required');

            return;
        }

        app(ClientChannelService::class)->addEmailRecipient($client, $email);

        $this->newEmailRecipient = '';
        $this->dispatch('toast', message: 'Recipient added');
    }

    public function removeEmailRecipient(string $email, RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'clients', 'edit');
        $client = $this->selectedClient(['clientChannels']);
        if (! $client) {
            return;
        }

        app(ClientChannelService::class)->removeEmailRecipient($client, $email);
        $this->dispatch('toast', message: 'Recipient removed');
    }

    public function testFtpConnection(RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'clients', 'edit');
        if (! config('unb.features.ftp_delivery', false)) {
            $this->dispatch('toast', message: 'FTP delivery is currently unavailable');

            return;
        }
        $client = $this->selectedClient(['clientChannels']);
        if (! $client) {
            return;
        }

        app(ClientChannelService::class)->testFtpConnection($client);
        $this->dispatch('toast', message: "FTP connection to <b>{$client->name}</b> is healthy");
    }

    public function saveFtpCredentials(RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'clients', 'edit');
        if (! config('unb.features.ftp_delivery', false)) {
            $this->dispatch('toast', message: 'FTP delivery is currently unavailable');

            return;
        }
        $client = $this->selectedClient(['clientChannels']);
        if (! $client) {
            return;
        }

        try {
            app(ClientChannelService::class)->saveFtpCredentials(
                $client, $this->ftpHost, $this->ftpUser, $this->ftpPort, $this->ftpPass
            );
            $this->dispatch('toast', message: 'FTP credentials saved');
        } catch (\InvalidArgumentException $e) {
            $this->dispatch('toast', message: $e->getMessage());
        }
    }

    public function toggleApiKeyReveal(): void
    {
        $this->showApiKey = ! $this->showApiKey;
    }

    public function regenerateApiKey(RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'clients', 'edit');
        if (! $this->selectedId) {
            return;
        }

        if (! $this->confirmRegen) {
            $this->confirmRegen = true;

            return;
        }

        $client = $this->selectedClient(['clientChannels']);
        if (! $client) {
            return;
        }

        $this->apiKey = app(ClientChannelService::class)->regenerateApiKey($client);
        $this->confirmRegen = false;

        $this->dispatch('toast', message: "New API key issued for <b>{$client->name}</b>");
    }

    public function saveWebhookUrl(RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'clients', 'edit');
        $client = $this->selectedClient(['clientChannels']);
        if (! $client) {
            return;
        }

        try {
            app(ClientChannelService::class)->saveWebhookUrl($client, $this->webhookUrl);
            $this->dispatch('toast', message: 'Webhook URL updated');
        } catch (\InvalidArgumentException $e) {
            $this->dispatch('toast', message: $e->getMessage());
        }
    }

    // ─── Package Tab ────────────────────────────────────────────────

    public function applyPackageChange(RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'clients', 'edit');
        $client = $this->selectedClient(['clientPackages.package']);
        if (! $client) {
            return;
        }

        app(ClientService::class)->updatePackage(
            $client, $this->drawerPackageName, $this->drawerAddons, $this->drawerEffective
        );

        $this->dispatch('toast', message: "<b>{$client->name}</b> package updated");
    }

    // ─── Status Modals ──────────────────────────────────────────────

    public function openPauseModal(int $id): void
    {
        $this->pauseClientId = $id;
        $this->pauseReason = 'Payment hold';
        $this->pauseNote = '';
        $this->pauseResumeDate = null;
        $this->showPauseModal = true;
    }

    public function confirmPause(RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'clients', 'edit');
        $client = $this->pauseClientId ? app(ClientRepository::class)->findWithRelations($this->pauseClientId) : null;
        if (! $client) {
            return;
        }

        app(ClientService::class)->pauseClient($client, $this->pauseReason, $this->pauseResumeDate, $this->pauseNote);

        $this->showPauseModal = false;
        $this->dispatch('toast', message: "<b>{$client->name}</b> paused — deliveries held, portal read-only");
    }

    public function resumeClient(int $id, RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'clients', 'edit');
        $client = app(ClientRepository::class)->findWithRelations($id);
        if (! $client) {
            return;
        }

        app(ClientService::class)->resumeClient($client);
        $this->dispatch('toast', message: "<b>{$client->name}</b> resumed — queued stories will now flow");
    }

    public function openDeactModal(int $id): void
    {
        $this->deactClientId = $id;
        $this->deactConfirmed = false;
        $this->showDeactModal = true;
    }

    public function confirmDeactivate(RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'clients', 'delete');
        if (! $this->deactClientId || ! $this->deactConfirmed) {
            return;
        }

        $client = app(ClientRepository::class)->findWithRelations($this->deactClientId, ['clientChannels']);
        if (! $client) {
            return;
        }

        app(ClientService::class)->deactivateClient($client);

        $this->showDeactModal = false;
        $this->dispatch('toast', message: "<b>{$client->name}</b> deactivated");
    }

    public function reactivateClient(int $id, RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'clients', 'edit');
        $client = app(ClientRepository::class)->findWithRelations($id, ['clientChannels']);
        if (! $client) {
            return;
        }

        app(ClientService::class)->reactivateClient($client);
        $this->dispatch('toast', message: "<b>{$client->name}</b> reactivated — portal + channels live again");
    }

    // ─── 3-step Onboard Wizard ──────────────────────────────────────

    public function openOnboard(): void
    {
        $this->wizStep = 1;
        $this->wName = '';
        $this->wType = 'National daily';
        $this->wCity = 'Dhaka';
        $this->wContact = '';
        $this->wEmail = '';
        $this->wPackage = 'Premium Wire + Media';
        $this->wAddons = [];
        $this->wChannels = ['email'];
        $this->showOnboardModal = true;
    }

    public function closeOnboard(): void
    {
        $this->showOnboardModal = false;
    }

    public function wizNext(): void
    {
        if ($this->wizStep === 1) {
            $this->validate([
                'wName' => 'required|string|max:160',
                'wEmail' => 'required|email',
            ]);
            $this->wizStep = 2;
        } elseif ($this->wizStep === 2) {
            $this->wizStep = 3;
        }
    }

    public function wizBack(): void
    {
        if ($this->wizStep > 1) {
            $this->wizStep--;
        }
    }

    public function activateClient(RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'clients', 'create');

        $this->validate([
            'wName' => 'required|string|max:160',
            'wEmail' => 'required|email',
        ]);

        app(ClientService::class)->onboardClient(
            $this->wName, $this->wEmail, $this->wType, $this->wCity,
            $this->wContact, $this->wPackage, $this->wAddons, $this->wChannels
        );

        $this->showOnboardModal = false;
        $this->dispatch('toast', message: "<b>{$this->wName}</b> onboarded — credentials emailed to client");
    }

    // ─── CSV Export ─────────────────────────────────────────────────

    public function exportCsv(bool $selectedOnly = false): StreamedResponse
    {
        $service = app(ClientService::class);
        $clients = $service->listClientsForAdmin(
            $this->search, $this->statusFilter, $this->tierFilter, $this->sort
        );

        if ($selectedOnly) {
            $clients = $clients->whereIn('id', $this->selectedIds);
        }

        return $service->exportCsv($clients, $selectedOnly);
    }

    // ─── View Proxy Methods ──────────────────────────────────────────

    public function getClientMeta(Client $client): array
    {
        return app(ClientService::class)->getClientMeta($client);
    }

    public function clientHasIssue(Client $client): bool
    {
        return app(ClientService::class)->clientHasIssue($client);
    }

    // ─── Portal User Management ─────────────────────────────────────

    public function getClientRolesProperty(): array
    {
        return app(PortalAccountService::class)->clientRoleOptions();
    }

    public function openPortalInviteModal(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'clients', 'edit');
        $this->portalInviteName = '';
        $this->portalInviteEmail = '';
        $this->portalInviteRoleId = '';
        $this->showPortalInviteModal = true;
    }

    public function closePortalInviteModal(): void
    {
        $this->showPortalInviteModal = false;
        $this->portalInviteName = '';
        $this->portalInviteEmail = '';
        $this->portalInviteRoleId = '';
    }

    public function invitePortalUser(PortalAccountService $svc): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'clients', 'edit');

        $client = $this->selectedClient();
        if (! $client) {
            return;
        }

        $this->validate([
            'portalInviteName' => 'required|string|max:160',
            'portalInviteEmail' => 'required|email|unique:client_users,email',
        ]);

        $svc->invite($client, [
            'name' => $this->portalInviteName,
            'email' => $this->portalInviteEmail,
            'client_role_id' => $this->portalInviteRoleId ?: null,
        ]);

        $this->closePortalInviteModal();
        $this->initDrawerFields($client->id);
        $this->dispatch('toast', message: 'Portal invite sent to <b>'.e($this->portalInviteEmail).'</b>');
    }

    public function deactivatePortalUser(int $userId, PortalAccountService $svc): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'clients', 'edit');

        $user = $svc->findUserOrFail($userId);
        $svc->deactivate($user);

        if ($this->selectedId) {
            $this->initDrawerFields($this->selectedId);
        }
        $this->dispatch('toast', message: '<b>'.e($user->name).'</b> deactivated');
    }

    public function reactivatePortalUser(int $userId, PortalAccountService $svc): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'clients', 'edit');

        $user = $svc->findUserOrFail($userId);
        $svc->reactivate($user);

        if ($this->selectedId) {
            $this->initDrawerFields($this->selectedId);
        }
        $this->dispatch('toast', message: '<b>'.e($user->name).'</b> reactivated');
    }

    public function resendPortalInvite(int $userId, PortalAccountService $svc): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'clients', 'edit');

        $user = $svc->findUserOrFail($userId);
        $svc->resendInvite($user);

        $this->dispatch('toast', message: 'Invite resent to <b>'.e($user->name).'</b>');
    }

    public function updatePortalUserRole(int $userId, string $roleId, PortalAccountService $svc): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'clients', 'edit');

        $user = $svc->findUserOrFail($userId);
        $svc->updateRole($user, (int) $roleId);

        if ($this->selectedId) {
            $this->initDrawerFields($this->selectedId);
        }
        $this->dispatch('toast', message: '<b>'.e($user->name).'</b> role updated');
    }

    public function toggleDeliveryManager(int $userId, PortalAccountService $svc): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'clients', 'edit');
        if (! config('unb.features.ftp_delivery', false)) {
            $this->dispatch('toast', message: 'FTP delivery is currently unavailable');

            return;
        }

        $user = $svc->toggleDeliveryManager($svc->findUserOrFail($userId));

        if ($this->selectedId) {
            $this->initDrawerFields($this->selectedId);
        }
        $state = $user->can_manage_delivery ? 'can now manage FTP delivery' : 'can no longer manage FTP delivery';
        $this->dispatch('toast', message: '<b>'.e($user->name).'</b> '.$state);
    }

    // ─── Render ─────────────────────────────────────────────────────

    public function render(): View
    {
        $service = app(ClientService::class);
        $this->stats = $service->computeStats();

        $clients = $service->listClientsForAdmin(
            $this->search, $this->statusFilter, $this->tierFilter, $this->sort
        );
        $packages = app(PackageRepository::class)->activePackages();
        $selected = $this->selectedId ? app(ClientRepository::class)->findWithAdminRelations($this->selectedId) : null;
        $selectedMeta = $selected ? $service->getClientMeta($selected) : [];
        $pauseClient = $this->pauseClientId
            ? ($clients->firstWhere('id', $this->pauseClientId) ?? app(ClientRepository::class)->findWithRelations($this->pauseClientId))
            : null;
        $deactivateClient = $this->deactClientId
            ? ($clients->firstWhere('id', $this->deactClientId) ?? app(ClientRepository::class)->findWithRelations($this->deactClientId))
            : null;

        return view('livewire.admin.clients-manager', compact('clients', 'packages', 'selected', 'selectedMeta', 'pauseClient', 'deactivateClient'));
    }

    private function selectedClient(array $relations = []): ?Client
    {
        return $this->selectedId ? app(ClientRepository::class)->findWithRelations($this->selectedId, $relations) : null;
    }
}
