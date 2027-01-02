<?php

namespace App\Livewire\Admin;

use App\Models\Client;
use App\Repositories\ClientRepository;
use App\Repositories\SettingRepository;
use App\Services\ApiKeyService;
use App\Services\ClientChannelService;
use App\Services\ClientLicenseService;
use App\Services\RbacService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DeliverySettings extends Component
{
    // ---- Client Context ----
    public ?int $selectedClientId = null;

    // ---- Card 1: Auto-push (FTP / SFTP) ----
    public bool $pushMaster = true;

    public string $sftpHost = 'ftp.dailystar.com';

    public string $sftpPort = '22';

    public string $sftpUser = 'unb-delivery';

    public string $sftpAuth = 'SSH key (recommended)';

    public string $sftpPassword = '••••••••••••';

    public bool $showCreds = false;

    public bool $chanEnglishWire = true;

    public bool $chanUnbPhotos = true;

    public bool $chanUnbVideo = true;

    public bool $chanTigersPack = false;

    public bool $chanApWorld = false;

    public bool $canAccessAp = false;

    public string $wireFormat = 'NewsML-G2 (XML)';

    public string $pushSchedule = 'Instantly on publish';

    public string $connectionEndpoint = 'sftp://ftp.dailystar.com';

    public string $lastPushText = 'Last successful push: today, 9:14 AM · 0 failed in the last 7 days';

    public string $testBtnText = 'Test connection';

    // ---- Card 2: API Access ----
    public string $apiEndpoint = 'https://api.unbnews.org/v1';

    public string $rawApiKey = '';

    public string $maskedApiKey = 'unb_live_••••••••••••3f9a';

    public bool $isKeyRevealed = false;

    public string $rawSigningSecret = '';

    public string $maskedSigningSecret = '';

    public bool $isSecretRevealed = false;

    public int $regenStep = 0;

    public string $webhookUrl = 'https://cms.dailystar.com/hooks/unb';

    public bool $notifyBreaking = true;

    public bool $notifyMediaPack = true;

    public bool $notifyExclusive = true;

    public bool $notifyEmbargoed = false;

    // ---- Card 3: Email Alerts ----
    public array $emailRecipients = [
        'newsdesk@dailystar.com',
        'photo@dailystar.com',
        'sports@dailystar.com',
    ];

    public string $emailInput = '';

    public bool $alertBreaking = true;

    public bool $alertMediaPack = true;

    public bool $alertExclusive = true;

    public bool $alertSavedSearch = false;

    // ---- Card 5: Engine Dispatch Rules ----
    public int $retryAttempts = 3;

    public int $backoffSeconds = 60;

    public int $autoPauseAfter = 5;

    public bool $atLeastOnce = true;

    public function mount(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'distribution', 'view');

        $v = app(SettingRepository::class)->getDeliveryConfig();
        if ($v !== []) {
            $this->retryAttempts = $v['retryAttempts'] ?? 3;
            $this->backoffSeconds = $v['backoffSeconds'] ?? 60;
            $this->autoPauseAfter = $v['autoPauseAfter'] ?? 5;
            $this->atLeastOnce = $v['atLeastOnce'] ?? true;
        }

        $this->apiEndpoint = url('/api/v1');

        $initialClient = app(ClientRepository::class)->findDefaultAdminClient();
        if ($initialClient) {
            $this->selectedClientId = $initialClient->id;
            $this->loadClientSettings($initialClient);
        }
    }

    public function updatedSelectedClientId(int|string $clientId): void
    {
        $this->selectClient((int) $clientId);
    }

    public function selectClient(int $clientId): void
    {
        $client = app(ClientRepository::class)->findWithRelations($clientId, ['clientChannels']);
        if (! $client) {
            return;
        }

        $this->selectedClientId = $client->id;
        $this->loadClientSettings($client);
    }

    protected function loadClientSettings(Client $client): void
    {
        $snap = app(ClientChannelService::class)->loadDeliverySnapshot($client);
        foreach ($snap as $prop => $value) {
            $this->{$prop} = $value;
        }

        $this->rawApiKey = '';
        $this->isKeyRevealed = false;
        $this->isSecretRevealed = false;
        $this->regenStep = 0;
    }

    // ---- Auto-Push Actions ----
    public function togglePushMaster(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'distribution', 'edit');
        if (! config('unb.features.ftp_delivery', false)) {
            $this->dispatch('toast', message: 'FTP delivery is currently unavailable');

            return;
        }

        $this->pushMaster = ! $this->pushMaster;

        if ($this->selectedClientId) {
            app(ClientChannelService::class)->togglePushMaster($this->selectedClientId, $this->pushMaster);
        }

        $this->dispatch('toast', message: $this->pushMaster
            ? '✓ Auto-push enabled'
            : 'Auto-push paused — you can still download manually');
    }

    public function testConnection(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'distribution', 'edit');
        if (! config('unb.features.ftp_delivery', false)) {
            $this->dispatch('toast', message: 'FTP delivery is currently unavailable');

            return;
        }

        if (! $this->selectedClientId) {
            return;
        }

        $client = app(ClientRepository::class)->findWithRelations($this->selectedClientId, ['clientChannels']);
        if (! $client || ! $client->clientChannels->firstWhere('type', 'ftp')) {
            $this->dispatch('toast', message: 'Save FTP credentials before testing the connection');

            return;
        }

        try {
            $latency = app(ClientChannelService::class)->testFtpConnectionWithLatency($client);
            $this->testBtnText = '✓ Connection OK';
            $this->dispatch('toast', message: "SFTP connection successful ({$latency}ms)");
        } catch (InvalidArgumentException $e) {
            $this->testBtnText = '✗ Blocked';
            $this->dispatch('toast', message: $e->getMessage());
        } catch (\Throwable $e) {
            Log::warning('Admin FTP connection test failed', ['client_id' => $this->selectedClientId, 'error' => $e->getMessage()]);
            $this->testBtnText = '✗ Failed';
            $this->dispatch('toast', message: 'Connection failed. Check host, port, and credentials.');
        }
    }

    public function toggleCreds(): void
    {
        $this->showCreds = ! $this->showCreds;
    }

    public function saveCredentials(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'distribution', 'edit');
        if (! config('unb.features.ftp_delivery', false)) {
            $this->dispatch('toast', message: 'FTP delivery is currently unavailable');

            return;
        }

        if ($this->selectedClientId) {
            $client = app(ClientRepository::class)->findOrFail($this->selectedClientId);
            try {
                app(ClientChannelService::class)->saveSftpCredentials(
                    $client,
                    $this->sftpHost,
                    $this->sftpPort,
                    $this->sftpUser,
                    $this->sftpAuth,
                    $this->sftpPassword,
                    $this->pushMaster
                );
                $this->connectionEndpoint = 'sftp://'.$this->sftpHost;
            } catch (InvalidArgumentException $e) {
                $this->dispatch('toast', message: $e->getMessage());

                return;
            }
        }

        $this->showCreds = false;
        $this->dispatch('toast', message: '✓ Credentials saved — reconnecting…');
    }

    public function savePushSettings(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'distribution', 'edit');
        if (! config('unb.features.ftp_delivery', false)) {
            $this->dispatch('toast', message: 'FTP delivery is currently unavailable');

            return;
        }

        if ($this->selectedClientId) {
            $client = app(ClientRepository::class)->findOrFail($this->selectedClientId);
            app(ClientChannelService::class)->savePushSettings($client, $this->wireFormat, $this->pushSchedule, [
                'english_wire' => $this->chanEnglishWire,
                'unb_photos' => $this->chanUnbPhotos,
                'unb_video' => $this->chanUnbVideo,
                'tigers_pack' => $this->chanTigersPack,
                'ap_world' => $this->canAccessAp && $this->chanApWorld,
            ]);
        }

        $this->dispatch('toast', message: '✓ Push settings saved — '.$this->wireFormat);
    }

    // ---- API Access Actions ----
    public function toggleRevealKey(): void
    {
        if ($this->isKeyRevealed) {
            $this->isKeyRevealed = false;
            $this->rawApiKey = '';

            return;
        }
        $this->isKeyRevealed = $this->rawApiKey !== '';
    }

    public function toggleRevealSecret(): void
    {
        $this->isSecretRevealed = ! $this->isSecretRevealed;
    }

    public function requestRegenerateKey(): void
    {
        $this->regenStep = 1;
    }

    public function cancelRegenerateKey(): void
    {
        $this->regenStep = 0;
    }

    public function confirmRegenerateKey(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'distribution', 'edit');

        $clients = app(ClientRepository::class);
        $client = $this->selectedClientId ? $clients->findWithRelations($this->selectedClientId) : null;
        if ($client) {
            $oldKey = $clients->findActiveKeyForClient($client->id);
            $apiKeyService = app(ApiKeyService::class);
            [, $raw] = $oldKey
                ? $apiKeyService->rotate($oldKey)
                : $apiKeyService->issue($client, 'Regenerated Wire API Key');

            $this->maskedApiKey = 'unb_live_••••••••••••'.substr($raw, -4);
            $this->rawApiKey = $raw;
            $this->isKeyRevealed = true;
        } else {
            $this->maskedApiKey = 'unb_live_••••••••••••b71c';
            $this->rawApiKey = '';
        }

        $this->regenStep = 0;
        $this->dispatch('toast', message: '✓ Old key revoked — update your CMS plugin with the new key');
    }

    public function saveApiSettings(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'distribution', 'edit');

        if ($this->selectedClientId) {
            $client = app(ClientRepository::class)->findOrFail($this->selectedClientId);
            try {
                app(ClientChannelService::class)->saveWebhookSettings($client, $this->webhookUrl, [
                    'breaking' => $this->notifyBreaking,
                    'media_pack' => $this->notifyMediaPack,
                    'exclusive' => $this->notifyExclusive,
                    'embargoed' => $this->notifyEmbargoed,
                ]);
            } catch (InvalidArgumentException $e) {
                $this->dispatch('toast', message: $e->getMessage());

                return;
            }
        }

        $this->dispatch('toast', message: '✓ API settings saved');
    }

    // ---- Email Alert Actions ----
    public function addEmailRecipient(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'distribution', 'edit');

        $email = trim($this->emailInput);
        if (empty($email) || ! str_contains($email, '@') || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->dispatch('toast', message: 'Enter a valid email address');

            return;
        }

        if (! in_array($email, $this->emailRecipients, true)) {
            $this->emailRecipients[] = $email;
        }

        $this->emailInput = '';
        $this->dispatch('toast', message: '✓ '.$email.' added to alerts');
    }

    public function removeEmailRecipient(int $index): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'distribution', 'edit');

        if (isset($this->emailRecipients[$index])) {
            array_splice($this->emailRecipients, $index, 1);
            $this->dispatch('toast', message: 'Recipient removed');
        }
    }

    public function saveAlertSettings(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'distribution', 'edit');

        if ($this->selectedClientId) {
            $client = app(ClientRepository::class)->findWithRelations($this->selectedClientId, ['clientChannels']);
            if ($client) {
                app(ClientChannelService::class)->saveEmailAlertsConfig($client, $this->emailRecipients, [
                    'breaking' => $this->alertBreaking,
                    'media_pack' => $this->alertMediaPack,
                    'exclusive' => $this->alertExclusive,
                    'saved_search' => $this->alertSavedSearch,
                ]);
            }
        }

        $this->dispatch('toast', message: '✓ Alert settings saved');
    }

    // ---- Download & License History CSV Export ----
    public function exportCsv(): StreamedResponse
    {
        app(RbacService::class)->assertCan(auth()->user(), 'distribution', 'view');

        return app(ClientLicenseService::class)->exportLicenseHistoryCsv((int) $this->selectedClientId);
    }

    // ---- Global Engine Rules (NFR §6) ----
    public function saveEngineRules(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'distribution', 'edit');

        app(SettingRepository::class)->set('delivery', [
            'retryAttempts' => $this->retryAttempts,
            'backoffSeconds' => $this->backoffSeconds,
            'autoPauseAfter' => $this->autoPauseAfter,
            'atLeastOnce' => $this->atLeastOnce,
        ]);

        $this->dispatch('toast', message: 'Delivery settings saved');
    }

    public function save(): void
    {
        $this->saveEngineRules();
    }

    // ---- Computed Properties ----
    public function getSelectedClientProperty(): ?Client
    {
        return $this->selectedClientId ? app(ClientRepository::class)->findWithRelations($this->selectedClientId) : null;
    }

    public function getClientsProperty(): Collection
    {
        return app(ClientRepository::class)->allOrdered();
    }

    public function getDownloadsProperty(): array
    {
        return $this->selectedClientId
            ? app(ClientLicenseService::class)->licenseHistoryRows($this->selectedClientId, 10)
            : [];
    }

    public function render(): View
    {
        return view('livewire.admin.delivery-settings', [
            'client' => $this->selectedClient,
            'clients' => $this->clients,
            'downloads' => $this->downloads,
        ]);
    }
}
