<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ClientApiKey;
use App\Models\ClientChannel;
use App\Repositories\AuditLogRepository;
use App\Repositories\ClientRepository;
use App\Services\Delivery\FtpDiskFactory;
use App\Support\NetworkGuard;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

class ClientChannelService
{
    public function resolveEmailConfig(Client $client, bool $defaultOnWhenMissing = false): array
    {
        $emailChan = $client->relationLoaded('clientChannels')
            ? $client->clientChannels->firstWhere('type', 'email')
            : app(ClientRepository::class)->emailChannelFor($client->id);

        if ($emailChan !== null) {
            $cfg = is_array($emailChan->config) ? $emailChan->config : [];
            $on = $emailChan->status === 'active';

            return [
                'on' => $on,
                'health' => (string) ($cfg['health'] ?? ($on ? 'ok' : 'off')),
                'list' => array_values((array) ($cfg['list'] ?? [])),
                'alerts' => is_array($cfg['alerts'] ?? null) ? $cfg['alerts'] : [],
                'explicit' => true,
            ];
        }

        $notes = $this->rawNotes($client);
        $legacy = $notes['channels']['email'] ?? null;
        if (is_array($legacy)) {
            $on = (bool) ($legacy['on'] ?? false);

            return [
                'on' => $on,
                'health' => (string) ($legacy['health'] ?? ($on ? 'ok' : 'off')),
                'list' => array_values((array) ($legacy['list'] ?? [])),
                'alerts' => is_array($legacy['alerts'] ?? null) ? $legacy['alerts'] : [],
                'explicit' => true,
            ];
        }

        return [
            'on' => $defaultOnWhenMissing,
            'health' => 'off',
            'list' => [],
            'alerts' => [],
            'explicit' => false,
        ];
    }

    public function toggleChannel(Client $client, string $type): void
    {
        if ($type === 'email') {
            $resolved = $this->resolveEmailConfig($client, defaultOnWhenMissing: true);
            $emOn = ! $resolved['on'];

            app(ClientRepository::class)->upsertEmailChannel(
                $client->id,
                [
                    'list' => $resolved['list'],
                    'alerts' => $resolved['alerts'],
                    'health' => $emOn ? 'ok' : 'off',
                ],
                $emOn ? 'active' : 'disabled'
            );

            $this->recordClientAudit(
                $client->id,
                'client.channel_toggled',
                'Email channel '.($emOn ? 'enabled' : 'disabled'),
                $emOn ? '#16a34a' : '#7c7f8c'
            );

            return;
        }

        $channel = $client->clientChannels->firstWhere('type', $type);
        if ($channel) {
            $newStatus = $channel->status === 'active' ? 'disabled' : 'active';
            $channel->update([
                'status' => $newStatus,
                'failure_count' => $newStatus === 'active' ? 0 : $channel->failure_count,
            ]);

            $isNowOn = $newStatus === 'active';
            $chanName = strtoupper($type);
            $this->recordClientAudit(
                $client->id,
                'client.channel_toggled',
                "{$chanName} channel ".($isNowOn ? 'enabled' : 'disabled'),
                $isNowOn ? '#16a34a' : '#7c7f8c'
            );
        } else {
            $config = [];
            if ($type === 'ftp') {
                $config = ['host' => 'ftp.'.strtolower($client->code).'.com', 'username' => strtolower($client->code).'_unb', 'port' => '21', 'password' => Crypt::encryptString('Unb@'.rand(1000, 9999)), 'health' => 'ok'];
            } elseif ($type === 'api') {
                $key = 'unb_live_'.Str::random(16);
                $config = ['endpoint' => 'https://api.'.strtolower($client->code).'.com/unb', 'key' => $key, 'url' => '', 'health' => 'ok', 'signing_secret' => Str::random(40)];
            } elseif ($type === 'webhook') {
                $config = ['url' => '', 'health' => 'ok', 'signing_secret' => Str::random(40)];
            }

            ClientChannel::create([
                'client_id' => $client->id,
                'type' => $type,
                'config' => $config,
                'status' => 'active',
                'failure_count' => 0,
            ]);

            $chanName = strtoupper($type);
            $this->recordClientAudit($client->id, 'client.channel_toggled', "{$chanName} channel enabled", '#16a34a');
        }
    }

    public function addEmailRecipient(Client $client, string $email): void
    {
        $resolved = $this->resolveEmailConfig($client, defaultOnWhenMissing: true);
        $list = $resolved['list'];

        if (! in_array($email, $list, true)) {
            $list[] = $email;
            app(ClientRepository::class)->upsertEmailChannel(
                $client->id,
                [
                    'list' => array_values($list),
                    'alerts' => $resolved['alerts'],
                    'health' => $resolved['health'],
                ],
                $resolved['on'] ? 'active' : 'disabled'
            );
        }
    }

    public function removeEmailRecipient(Client $client, string $email): void
    {
        $resolved = $this->resolveEmailConfig($client, defaultOnWhenMissing: true);
        $list = array_values(array_diff($resolved['list'], [$email]));

        app(ClientRepository::class)->upsertEmailChannel(
            $client->id,
            [
                'list' => $list,
                'alerts' => $resolved['alerts'],
                'health' => $resolved['health'],
            ],
            $resolved['on'] ? 'active' : 'disabled'
        );
    }

    public function saveEmailAlertsConfig(Client $client, array $recipients, array $alerts): void
    {
        $resolved = $this->resolveEmailConfig($client, defaultOnWhenMissing: true);

        app(ClientRepository::class)->upsertEmailChannel(
            $client->id,
            [
                'list' => array_values($recipients),
                'alerts' => $alerts,
                'health' => $resolved['health'],
            ],
            $resolved['on'] ? 'active' : 'disabled'
        );
    }

    public function testFtpConnection(Client $client): void
    {
        $this->testFtpConnectionWithLatency($client);
    }

    public function testFtpConnectionWithLatency(Client $client): int
    {
        $ftpChan = $client->clientChannels->firstWhere('type', 'ftp');
        if (! $ftpChan) {
            throw new \InvalidArgumentException('Save FTP credentials before testing the connection');
        }

        $host = (string) ($ftpChan->config['host'] ?? '');
        $port = (int) ($ftpChan->config['port'] ?? 21);
        if ($host !== '') {
            NetworkGuard::assertSafeHost($host, $port);
        }

        $startTime = microtime(true);

        try {
            $originalConfig = $ftpChan->config;
            $config = $ftpChan->config ?? [];
            $config['timeout'] = 5;
            $ftpChan->config = $config;

            $factory = app(FtpDiskFactory::class);
            $disk = $factory->make($ftpChan);

            $filename = '.unb-test-'.time();
            $disk->write($filename, 'ok');
            $disk->delete($filename);

            $latency = (int) round((microtime(true) - $startTime) * 1000);

            $ftpChan->config = $originalConfig;
            $cfg = $ftpChan->config ?? [];
            $cfg['health'] = 'ok';

            $ftpChan->update([
                'config' => $cfg,
                'failure_count' => 0,
                'last_success_at' => now(),
            ]);

            $this->recordClientAudit($client->id, 'client.ftp_tested', 'FTP connection test passed', '#16a34a');

            return $latency;
        } catch (\Throwable $e) {
            $ftpChan->config = $originalConfig ?? [];
            $cfg = $ftpChan->config ?? [];
            $cfg['health'] = 'fail';

            $ftpChan->update([
                'config' => $cfg,
                'failure_count' => $ftpChan->failure_count + 1,
            ]);

            $this->recordClientAudit(
                $client->id,
                'client.ftp_failed',
                'FTP connection failed: '.Str::limit($e->getMessage(), 60),
                '#dc2626'
            );

            throw $e;
        }
    }

    public function togglePushMaster(int $clientId, bool $enabled): void
    {
        ClientChannel::where('client_id', $clientId)
            ->where('type', 'ftp')
            ->update(['status' => $enabled ? 'active' : 'disabled']);
    }

    public function loadDeliverySnapshot(Client $client): array
    {
        $notes = $this->rawNotes($client);
        $addons = is_array($notes['addons'] ?? null) ? $notes['addons'] : [];
        $canAccessAp = in_array('AP World pack', $addons, true);

        $repo = app(ClientRepository::class);
        $ftpChan = $repo->findChannel($client->id, 'ftp');

        $pushMaster = $client->status === 'active';
        $sftpHost = 'ftp.dailystar.com';
        $sftpPort = '22';
        $sftpUser = 'unb-delivery';
        $sftpAuth = 'SSH key (recommended)';
        $sftpPassword = '••••••••••••';
        $wireFormat = 'NewsML-G2 (XML)';
        $pushSchedule = 'Instantly on publish';
        $connectionEndpoint = 'sftp://ftp.'.Str::slug($client->name).'.com';
        $lastPushText = 'Last successful push: today, 9:14 AM · 0 failed in the last 7 days';
        $chanEnglishWire = true;
        $chanUnbPhotos = true;
        $chanUnbVideo = true;
        $chanTigersPack = false;
        $chanApWorld = false;

        if ($ftpChan) {
            $cfg = $ftpChan->config ?? [];
            $pushMaster = ($ftpChan->status === 'active');
            $sftpHost = (string) ($cfg['host'] ?? 'ftp.dailystar.com');
            $sftpPort = (string) ($cfg['port'] ?? '22');
            $sftpUser = (string) ($cfg['username'] ?? 'unb-delivery');
            $sftpAuth = (string) ($cfg['auth_type'] ?? 'SSH key (recommended)');

            $password = $cfg['password'] ?? null;
            if ($password) {
                try {
                    $password = Crypt::decryptString($password);
                } catch (DecryptException) {
                    // Fallback to raw plaintext
                }
                $sftpPassword = str_repeat('•', max(0, strlen($password) - 4)).substr($password, -4);
            }

            $wireFormat = (string) ($cfg['wire_format'] ?? 'NewsML-G2 (XML)');
            $pushSchedule = (string) ($cfg['push_schedule'] ?? 'Instantly on publish');
            $connectionEndpoint = 'sftp://'.($sftpHost ?: 'ftp.dailystar.com');

            $chanCfg = $cfg['channels'] ?? [];
            $chanEnglishWire = (bool) ($chanCfg['english_wire'] ?? true);
            $chanUnbPhotos = (bool) ($chanCfg['unb_photos'] ?? true);
            $chanUnbVideo = (bool) ($chanCfg['unb_video'] ?? true);
            $chanTigersPack = (bool) ($chanCfg['tigers_pack'] ?? false);
            $chanApWorld = $canAccessAp && ($chanCfg['ap_world'] ?? false);

            $lastPushText = $ftpChan->last_success_at
                ? 'Last successful push: '.$ftpChan->last_success_at->format('M j, g:i A').' · '.$ftpChan->failure_count.' failed in the last 7 days'
                : 'Last successful push: today, 9:14 AM · '.$ftpChan->failure_count.' failed in the last 7 days';
        }

        $apiKey = $repo->findActiveKeyForClient($client->id);
        $maskedApiKey = $apiKey
            ? 'unb_live_••••••••••••'.substr($apiKey->key_hash, -4)
            : 'unb_live_••••••••••••3f9a';

        $apiChan = $repo->findChannel($client->id, 'webhook') ?? $repo->findChannel($client->id, 'api');
        $webhookUrl = 'https://cms.dailystar.com/hooks/unb';
        $rawSigningSecret = '';
        $maskedSigningSecret = '';
        $notifyBreaking = true;
        $notifyMediaPack = true;
        $notifyExclusive = true;
        $notifyEmbargoed = false;

        if ($apiChan) {
            $apiCfg = $apiChan->config ?? [];
            $webhookUrl = (string) ($apiCfg['url'] ?? ($apiCfg['webhook'] ?? $webhookUrl));
            $rawSigningSecret = (string) ($apiCfg['signing_secret'] ?? '');
            $maskedSigningSecret = $rawSigningSecret !== ''
                ? str_repeat('•', max(0, strlen($rawSigningSecret) - 4)).substr($rawSigningSecret, -4)
                : '';
            $triggers = $apiCfg['triggers'] ?? [];
            $notifyBreaking = (bool) ($triggers['breaking'] ?? true);
            $notifyMediaPack = (bool) ($triggers['media_pack'] ?? true);
            $notifyExclusive = (bool) ($triggers['exclusive'] ?? true);
            $notifyEmbargoed = (bool) ($triggers['embargoed'] ?? false);
        }

        $emailConfig = $this->resolveEmailConfig($client);
        $emailRecipients = ! empty($emailConfig['list'])
            ? $emailConfig['list']
            : (! empty($client->billing_email) ? [$client->billing_email] : ['newsdesk@dailystar.com', 'photo@dailystar.com']);
        $emailAlerts = $emailConfig['alerts'] ?? [];

        return [
            'canAccessAp' => $canAccessAp,
            'pushMaster' => $pushMaster,
            'sftpHost' => $sftpHost,
            'sftpPort' => $sftpPort,
            'sftpUser' => $sftpUser,
            'sftpAuth' => $sftpAuth,
            'sftpPassword' => $sftpPassword,
            'wireFormat' => $wireFormat,
            'pushSchedule' => $pushSchedule,
            'connectionEndpoint' => $connectionEndpoint,
            'lastPushText' => $lastPushText,
            'chanEnglishWire' => $chanEnglishWire,
            'chanUnbPhotos' => $chanUnbPhotos,
            'chanUnbVideo' => $chanUnbVideo,
            'chanTigersPack' => $chanTigersPack,
            'chanApWorld' => $chanApWorld,
            'maskedApiKey' => $maskedApiKey,
            'webhookUrl' => $webhookUrl,
            'rawSigningSecret' => $rawSigningSecret,
            'maskedSigningSecret' => $maskedSigningSecret,
            'notifyBreaking' => $notifyBreaking,
            'notifyMediaPack' => $notifyMediaPack,
            'notifyExclusive' => $notifyExclusive,
            'notifyEmbargoed' => $notifyEmbargoed,
            'emailRecipients' => $emailRecipients,
            'alertBreaking' => (bool) ($emailAlerts['breaking'] ?? true),
            'alertMediaPack' => (bool) ($emailAlerts['media_pack'] ?? true),
            'alertExclusive' => (bool) ($emailAlerts['exclusive'] ?? true),
            'alertSavedSearch' => (bool) ($emailAlerts['saved_search'] ?? false),
        ];
    }

    public function saveSftpCredentials(
        Client $client,
        string $host,
        string $port,
        string $user,
        string $authType,
        string $rawPasswordInput,
        bool $pushMaster,
    ): void {
        if (trim($host) !== '') {
            NetworkGuard::assertSafeHost($host, (int) ($port ?: 22));
        }

        $channel = ClientChannel::firstOrNew([
            'client_id' => $client->id,
            'type' => 'ftp',
        ]);

        $cfg = $channel->config ?? [];
        $cfg['host'] = $host;
        $cfg['port'] = $port;
        $cfg['username'] = $user;
        $cfg['auth_type'] = $authType;

        if (! str_contains($rawPasswordInput, '••••')) {
            $cfg['password'] = Crypt::encryptString($rawPasswordInput);
        } else {
            $cfg['password'] = $channel->config['password'] ?? null;
        }

        $channel->config = $cfg;
        $channel->status = $pushMaster ? 'active' : 'disabled';
        $channel->save();
    }

    public function savePushSettings(Client $client, string $wireFormat, string $pushSchedule, array $channels): void
    {
        $channel = ClientChannel::firstOrNew([
            'client_id' => $client->id,
            'type' => 'ftp',
        ]);

        $cfg = $channel->config ?? [];
        $cfg['wire_format'] = $wireFormat;
        $cfg['push_schedule'] = $pushSchedule;
        $cfg['channels'] = $channels;

        $channel->config = $cfg;
        $channel->save();
    }

    public function saveWebhookSettings(Client $client, string $webhookUrl, array $triggers): void
    {
        if (trim($webhookUrl) !== '') {
            NetworkGuard::assertSafeWebhookUrl($webhookUrl);
        }

        $channel = ClientChannel::firstOrNew([
            'client_id' => $client->id,
            'type' => 'webhook',
        ]);

        $cfg = $channel->config ?? [];
        $cfg['url'] = $webhookUrl;
        $cfg['triggers'] = $triggers;

        $channel->config = $cfg;
        $channel->status = 'active';
        $channel->save();
    }

    public function saveFtpCredentials(Client $client, string $host, string $user, string $port, string $pass): void
    {
        $cleanHost = trim($host);
        $cleanPort = (int) (trim($port) ?: 21);
        if ($cleanHost !== '') {
            NetworkGuard::assertSafeHost($cleanHost, $cleanPort);
        }

        $ftpChan = $client->clientChannels->firstWhere('type', 'ftp');
        $config = [
            'host' => $cleanHost,
            'username' => trim($user),
            'port' => (string) $cleanPort,
            'password' => Crypt::encryptString($pass),
            'health' => 'ok',
        ];

        if ($ftpChan) {
            $ftpChan->update(['config' => $config, 'failure_count' => 0]);
        } else {
            ClientChannel::create([
                'client_id' => $client->id,
                'type' => 'ftp',
                'config' => $config,
                'status' => 'active',
                'failure_count' => 0,
            ]);
        }

        $this->recordClientAudit($client->id, 'client.ftp_credentials_updated', 'FTP credentials updated', '#3b6fe0');
    }

    public function regenerateApiKey(Client $client): string
    {
        $newKey = 'unb_live_'.Str::random(40);

        $apiChan = $client->clientChannels->firstWhere('type', 'api');
        $config = $apiChan?->config ?? [];
        unset($config['key']);
        $config['key_hint'] = substr($newKey, -4);

        if ($apiChan) {
            $apiChan->update(['config' => $config]);
        } else {
            ClientChannel::create([
                'client_id' => $client->id,
                'type' => 'api',
                'config' => $config,
                'status' => 'active',
                'failure_count' => 0,
            ]);
        }

        $key = ClientApiKey::updateOrCreate(
            ['client_id' => $client->id, 'name' => 'Default Wire API Key'],
            ['key_hash' => hash('sha256', $newKey), 'scopes' => ['feed:read', 'media:read'], 'rate_limit_rpm' => 60]
        );
        app(AuditLogRepository::class)->log('api_key.regenerated', 'ClientApiKey', (int) $key->id, ['client_id' => $client->id]);
        $this->recordClientAudit($client->id, 'client.api_key_regenerated', 'API key regenerated — old key invalidated', '#f0a832');

        return $newKey;
    }

    public function saveWebhookUrl(Client $client, string $webhookUrl): void
    {
        $cleanUrl = trim($webhookUrl);
        if ($cleanUrl !== '') {
            NetworkGuard::assertSafeWebhookUrl($cleanUrl);
        }

        $apiChan = $client->clientChannels->firstWhere('type', 'api')
            ?? $client->clientChannels->firstWhere('type', 'webhook');
        if ($apiChan) {
            $config = $apiChan->config;
            $config['url'] = $cleanUrl;
            $apiChan->update(['config' => $config]);
        }
    }

    private function rawNotes(Client $client): array
    {
        if (empty($client->notes) || ! str_starts_with((string) $client->notes, '{')) {
            return [];
        }

        $decoded = json_decode((string) $client->notes, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function recordClientAudit(int $clientId, string $action, string $message, string $color = '#3b6fe0', array $extra = []): void
    {
        app(AuditLogRepository::class)->log(
            $action,
            'client',
            $clientId,
            array_merge(['message' => $message, 'color' => $color], $extra)
        );
    }
}
