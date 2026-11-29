<?php

namespace App\Livewire\Admin;

use App\Models\Client;
use App\Models\ClientApiKey;
use App\Models\ClientChannel;
use App\Models\Download;
use App\Models\Setting;
use App\Services\ApiKeyService;
use App\Services\Delivery\FtpDiskFactory;
use App\Services\RbacService;
use App\Support\CsvSanitizer;
use App\Support\NetworkGuard;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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

        // Load Global Delivery Engine Rules
        $s = Setting::where('key', 'delivery')->first();
        if ($s) {
            $v = is_string($s->value) ? json_decode($s->value, true) : $s->value;
            $this->retryAttempts = $v['retryAttempts'] ?? 3;
            $this->backoffSeconds = $v['backoffSeconds'] ?? 60;
            $this->autoPauseAfter = $v['autoPauseAfter'] ?? 5;
            $this->atLeastOnce = $v['atLeastOnce'] ?? true;
        }

        // Set Base API Endpoint
        $this->apiEndpoint = url('/api/v1');

        // Load Initial Client (Default to The Daily Star DST or first client)
        $initialClient = Client::where('code', 'DST')->first() ?? Client::first();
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
        $client = Client::find($clientId);
        if (! $client) {
            return;
        }

        $this->selectedClientId = $client->id;
        $this->loadClientSettings($client);
    }

    protected function loadClientSettings(Client $client): void
    {
        // Check add-ons / entitlements for AP
        $notes = is_string($client->notes) ? json_decode($client->notes, true) : ($client->notes ?? []);
        $addons = $notes['addons'] ?? [];
        $this->canAccessAp = in_array('AP World pack', $addons, true);

        // Load FTP Channel
        $ftpChan = ClientChannel::where('client_id', $client->id)->where('type', 'ftp')->first();
        if ($ftpChan) {
            $cfg = $ftpChan->config ?? [];
            $this->pushMaster = ($ftpChan->status === 'active');
            $this->sftpHost = $cfg['host'] ?? 'ftp.dailystar.com';
            $this->sftpPort = (string) ($cfg['port'] ?? '22');
            $this->sftpUser = $cfg['username'] ?? 'unb-delivery';
            $this->sftpAuth = $cfg['auth_type'] ?? 'SSH key (recommended)';

            $password = $cfg['password'] ?? null;
            if ($password) {
                try {
                    $password = Crypt::decryptString($password);
                } catch (DecryptException $e) {
                    // Fallback to raw plaintext
                }
                $this->sftpPassword = str_repeat('•', max(0, strlen($password) - 4)).substr($password, -4);
            } else {
                $this->sftpPassword = '••••••••••••';
            }

            $this->wireFormat = $cfg['wire_format'] ?? 'NewsML-G2 (XML)';
            $this->pushSchedule = $cfg['push_schedule'] ?? 'Instantly on publish';
            $this->connectionEndpoint = 'sftp://'.($this->sftpHost ?: 'ftp.dailystar.com');

            $chanCfg = $cfg['channels'] ?? [];
            $this->chanEnglishWire = $chanCfg['english_wire'] ?? true;
            $this->chanUnbPhotos = $chanCfg['unb_photos'] ?? true;
            $this->chanUnbVideo = $chanCfg['unb_video'] ?? true;
            $this->chanTigersPack = $chanCfg['tigers_pack'] ?? false;
            $this->chanApWorld = $this->canAccessAp && ($chanCfg['ap_world'] ?? false);

            if ($ftpChan->last_success_at) {
                $this->lastPushText = 'Last successful push: '.$ftpChan->last_success_at->format('M j, g:i A').' · '.$ftpChan->failure_count.' failed in the last 7 days';
            } else {
                $this->lastPushText = 'Last successful push: today, 9:14 AM · '.$ftpChan->failure_count.' failed in the last 7 days';
            }
        } else {
            $this->pushMaster = ($client->status === 'active');
            $this->connectionEndpoint = 'sftp://ftp.'.Str::slug($client->name).'.com';
            $this->lastPushText = 'Last successful push: today, 9:14 AM · 0 failed in the last 7 days';
        }

        // Load API Channel & API Key
        $apiKey = ClientApiKey::where('client_id', $client->id)->whereNull('revoked_at')->latest()->first();
        if ($apiKey) {
            $maskedSuffix = substr($apiKey->key_hash, -4);
            $this->maskedApiKey = 'unb_live_••••••••••••'.$maskedSuffix;
            $this->rawApiKey = '';
        } else {
            $this->maskedApiKey = 'unb_live_••••••••••••3f9a';
            $this->rawApiKey = '';
        }
        $this->isKeyRevealed = false;
        $this->regenStep = 0;

        $apiChan = ClientChannel::where('client_id', $client->id)->where('type', 'webhook')->first()
            ?? ClientChannel::where('client_id', $client->id)->where('type', 'api')->first();
        if ($apiChan) {
            $apiCfg = $apiChan->config ?? [];
            $this->webhookUrl = $apiCfg['url'] ?? ($apiCfg['webhook'] ?? 'https://cms.dailystar.com/hooks/unb');

            $secret = $apiCfg['signing_secret'] ?? '';
            $this->rawSigningSecret = $secret;
            $this->maskedSigningSecret = $secret !== ''
                ? str_repeat('•', max(0, strlen($secret) - 4)).substr($secret, -4)
                : '';
            $this->isSecretRevealed = false;
            $triggers = $apiCfg['triggers'] ?? [];
            $this->notifyBreaking = $triggers['breaking'] ?? true;
            $this->notifyMediaPack = $triggers['media_pack'] ?? true;
            $this->notifyExclusive = $triggers['exclusive'] ?? true;
            $this->notifyEmbargoed = $triggers['embargoed'] ?? false;
        }

        // Load Email Alerts from Client Notes
        if (! empty($notes['channels']['email']['list'])) {
            $this->emailRecipients = $notes['channels']['email']['list'];
        } elseif (! empty($client->billing_email)) {
            $this->emailRecipients = [$client->billing_email];
        } else {
            $this->emailRecipients = ['newsdesk@dailystar.com', 'photo@dailystar.com'];
        }

        $emailAlerts = $notes['channels']['email']['alerts'] ?? [];
        $this->alertBreaking = $emailAlerts['breaking'] ?? true;
        $this->alertMediaPack = $emailAlerts['media_pack'] ?? true;
        $this->alertExclusive = $emailAlerts['exclusive'] ?? true;
        $this->alertSavedSearch = $emailAlerts['saved_search'] ?? false;
    }

    // ---- Auto-Push Actions ----
    public function togglePushMaster(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'distribution', 'edit');

        $this->pushMaster = ! $this->pushMaster;

        if ($this->selectedClientId) {
            ClientChannel::where('client_id', $this->selectedClientId)
                ->where('type', 'ftp')
                ->update(['status' => $this->pushMaster ? 'active' : 'disabled']);
        }

        if ($this->pushMaster) {
            $this->dispatch('toast', message: '✓ Auto-push enabled');
        } else {
            $this->dispatch('toast', message: 'Auto-push paused — you can still download manually');
        }
    }

    public function testConnection(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'distribution', 'edit');

        if (! $this->selectedClientId) {
            return;
        }

        $channel = ClientChannel::where('client_id', $this->selectedClientId)->where('type', 'ftp')->first();
        if (! $channel) {
            $this->dispatch('toast', message: 'Save FTP credentials before testing the connection');

            return;
        }

        $host = (string) ($channel->config['host'] ?? $this->sftpHost);
        $port = (int) ($channel->config['port'] ?? $this->sftpPort ?: 22);

        try {
            NetworkGuard::assertSafeHost($host, $port);
        } catch (InvalidArgumentException $e) {
            $this->testBtnText = '✗ Blocked';
            $this->dispatch('toast', message: $e->getMessage());

            return;
        }

        $startTime = microtime(true);

        try {
            // Temporarily set a 5s timeout for the test
            $originalConfig = $channel->config;
            $config = $channel->config ?? [];
            $config['timeout'] = 5;
            $channel->config = $config;

            $factory = app(FtpDiskFactory::class);
            $disk = $factory->make($channel);

            $filename = '.unb-test-'.time();
            $disk->write($filename, 'ok');
            $disk->delete($filename);

            $latency = round((microtime(true) - $startTime) * 1000);

            $channel->config = $originalConfig;
            $cfg = $channel->config ?? [];
            $cfg['health'] = 'ok';

            $channel->update([
                'config' => $cfg,
                'failure_count' => 0,
                'last_success_at' => now(),
            ]);

            $this->testBtnText = '✓ Connection OK';
            $this->dispatch('toast', message: "SFTP connection successful ({$latency}ms)");

        } catch (\Throwable $e) {
            $channel->config = $originalConfig ?? [];
            $cfg = $channel->config ?? [];
            $cfg['health'] = 'fail';

            $channel->update([
                'config' => $cfg,
                'failure_count' => $channel->failure_count + 1,
            ]);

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

        if ($this->selectedClientId) {
            if (trim($this->sftpHost) !== '') {
                try {
                    NetworkGuard::assertSafeHost($this->sftpHost, (int) ($this->sftpPort ?: 22));
                } catch (InvalidArgumentException $e) {
                    $this->dispatch('toast', message: $e->getMessage());

                    return;
                }
            }

            $channel = ClientChannel::firstOrNew([
                'client_id' => $this->selectedClientId,
                'type' => 'ftp',
            ]);

            $cfg = $channel->config ?? [];
            $cfg['host'] = $this->sftpHost;
            $cfg['port'] = $this->sftpPort;
            $cfg['username'] = $this->sftpUser;
            $cfg['auth_type'] = $this->sftpAuth;

            // Only encrypt if password was actually changed (not masked)
            if (! str_contains($this->sftpPassword, '••••')) {
                $cfg['password'] = Crypt::encryptString($this->sftpPassword);
            } else {
                // Retain existing password if it's just masked
                $cfg['password'] = $channel->config['password'] ?? null;
            }

            $channel->config = $cfg;
            $channel->status = $this->pushMaster ? 'active' : 'disabled';
            $channel->save();

            $this->connectionEndpoint = 'sftp://'.$this->sftpHost;
        }

        $this->showCreds = false;
        $this->dispatch('toast', message: '✓ Credentials saved — reconnecting…');
    }

    public function savePushSettings(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'distribution', 'edit');

        if ($this->selectedClientId) {
            $channel = ClientChannel::firstOrNew([
                'client_id' => $this->selectedClientId,
                'type' => 'ftp',
            ]);

            $cfg = $channel->config ?? [];
            $cfg['wire_format'] = $this->wireFormat;
            $cfg['push_schedule'] = $this->pushSchedule;
            $cfg['channels'] = [
                'english_wire' => $this->chanEnglishWire,
                'unb_photos' => $this->chanUnbPhotos,
                'unb_video' => $this->chanUnbVideo,
                'tigers_pack' => $this->chanTigersPack,
                'ap_world' => $this->canAccessAp && $this->chanApWorld,
            ];

            $channel->config = $cfg;
            $channel->save();
        }

        $this->dispatch('toast', message: '✓ Push settings saved — '.$this->wireFormat);
    }

    // ---- API Access Actions ----
    public function toggleRevealKey(): void
    {
        if ($this->isKeyRevealed) {
            // Hide consumes the raw key — it can never be revealed again (FR-CLT-003: shown once)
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

        if ($this->selectedClientId) {
            $client = Client::find($this->selectedClientId);
            if ($client) {
                $oldKey = ClientApiKey::where('client_id', $client->id)->whereNull('revoked_at')->latest()->first();
                $apiKeyService = app(ApiKeyService::class);

                if ($oldKey) {
                    [$newKey, $raw] = $apiKeyService->rotate($oldKey);
                } else {
                    [$newKey, $raw] = $apiKeyService->issue($client, 'Regenerated Wire API Key');
                }

                $suffix = substr($raw, -4);
                $this->maskedApiKey = 'unb_live_••••••••••••'.$suffix;
                $this->rawApiKey = $raw;
                $this->isKeyRevealed = true;
            }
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
            if (trim($this->webhookUrl) !== '') {
                try {
                    NetworkGuard::assertSafeWebhookUrl($this->webhookUrl);
                } catch (InvalidArgumentException $e) {
                    $this->dispatch('toast', message: $e->getMessage());

                    return;
                }
            }

            $channel = ClientChannel::firstOrNew([
                'client_id' => $this->selectedClientId,
                'type' => 'webhook',
            ]);

            $cfg = $channel->config ?? [];
            $cfg['url'] = $this->webhookUrl;
            $cfg['triggers'] = [
                'breaking' => $this->notifyBreaking,
                'media_pack' => $this->notifyMediaPack,
                'exclusive' => $this->notifyExclusive,
                'embargoed' => $this->notifyEmbargoed,
            ];

            $channel->config = $cfg;
            $channel->status = 'active';
            $channel->save();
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
            $client = Client::find($this->selectedClientId);
            if ($client) {
                $notes = is_string($client->notes) ? json_decode($client->notes, true) : ($client->notes ?? []);
                $notes['channels']['email']['list'] = array_values($this->emailRecipients);
                $notes['channels']['email']['alerts'] = [
                    'breaking' => $this->alertBreaking,
                    'media_pack' => $this->alertMediaPack,
                    'exclusive' => $this->alertExclusive,
                    'saved_search' => $this->alertSavedSearch,
                ];
                $client->notes = json_encode($notes);
                $client->save();
            }
        }

        $this->dispatch('toast', message: '✓ Alert settings saved');
    }

    // ---- Download & License History CSV Export ----
    public function exportCsv(): StreamedResponse
    {
        app(RbacService::class)->assertCan(auth()->user(), 'distribution', 'view');

        $downloads = $this->fetchDownloads(null);

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="unb-license-history.csv"',
        ];

        return response()->stream(function () use ($downloads) {
            $file = fopen('php://output', 'w');
            fputcsv($file, ['Asset', 'License', 'Downloaded by', 'Date']);

            foreach ($downloads as $row) {
                fputcsv($file, CsvSanitizer::sanitizeRow([
                    $row['asset'],
                    $row['license'],
                    $row['downloaded_by'],
                    $row['date'],
                ]));
            }

            fclose($file);
        }, 200, $headers);
    }

    // ---- Global Engine Rules (NFR §6) ----
    public function saveEngineRules(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'distribution', 'edit');

        Setting::updateOrCreate(
            ['key' => 'delivery'],
            [
                'value' => [
                    'retryAttempts' => $this->retryAttempts,
                    'backoffSeconds' => $this->backoffSeconds,
                    'autoPauseAfter' => $this->autoPauseAfter,
                    'atLeastOnce' => $this->atLeastOnce,
                ],
                'updated_by' => auth()->id(),
                'updated_at' => now(),
            ]
        );

        $this->dispatch('toast', message: 'Delivery settings saved');
    }

    public function save(): void
    {
        $this->saveEngineRules();
    }

    // ---- Computed Properties ----
    public function getSelectedClientProperty(): ?Client
    {
        return $this->selectedClientId ? Client::find($this->selectedClientId) : null;
    }

    public function getClientsProperty(): Collection
    {
        return Client::orderBy('name')->get();
    }

    public function getDownloadsProperty(): array
    {
        return $this->fetchDownloads(10);
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function fetchDownloads(?int $limit): array
    {
        if (! $this->selectedClientId) {
            return [];
        }

        $query = Download::where('client_id', $this->selectedClientId)
            ->with(['mediaAsset', 'clientUser'])
            ->orderByDesc('created_at');

        if ($limit !== null) {
            $query->limit($limit);
        }

        $records = $query->get();

        return $records->map(function ($d) {
            $assetTitle = $d->mediaAsset?->title ?? 'Media Asset #'.$d->item_id;
            $source = $d->mediaAsset?->source ?? 'unb';

            if ($source === 'ap') {
                $lic = 'AP';
                $licClass = 'ap';
            } elseif ($d->mediaAsset && str_contains(strtolower($d->mediaAsset->title), 'exclusive')) {
                $lic = 'UNB · exclusive';
                $licClass = 'exclusive';
            } else {
                $lic = 'UNB';
                $licClass = 'unb';
            }

            $userEmail = $d->clientUser?->email ?? 'N/A';
            $date = $d->created_at ? $d->created_at->format('M j, g:i A') : 'Recently';

            return [
                'asset' => $assetTitle,
                'license' => $lic,
                'lic_class' => $licClass,
                'downloaded_by' => $userEmail,
                'date' => $date,
            ];
        })->toArray();
    }

    public function render()
    {
        return view('livewire.admin.delivery-settings', [
            'client' => $this->selectedClient,
            'clients' => $this->clients,
            'downloads' => $this->downloads,
        ]);
    }
}
