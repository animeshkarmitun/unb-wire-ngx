<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ClientApiKey;
use App\Models\ClientChannel;
use App\Models\ClientPackage;
use App\Models\Package;
use App\Models\Role;
use App\Repositories\AuditLogRepository;
use App\Repositories\ClientRepository;
use App\Repositories\PackageRepository;
use App\Services\Billing\QuotaService;
use App\Services\Delivery\FtpDiskFactory;
use App\Support\CsvSanitizer;
use App\Support\NetworkGuard;
use Carbon\Carbon;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ClientService
{
    // ─── Query & Stats ──────────────────────────────────────────

    public function getFilteredClientsQuery(
        string $search = '',
        string $statusFilter = 'all',
        string $tierFilter = 'all',
        string $sort = 'name',
    ) {
        $query = Client::with(['clientChannels', 'clientPackages.package', 'clientUsers']);

        if ($search !== '') {
            $s = '%'.strtolower($search).'%';
            $query->where(function ($q) use ($s) {
                $q->whereRaw('LOWER(name) LIKE ?', [$s])
                    ->orWhereRaw('LOWER(code) LIKE ?', [$s])
                    ->orWhereRaw('LOWER(billing_email) LIKE ?', [$s])
                    ->orWhereRaw('LOWER(notes) LIKE ?', [$s]);
            });
        }

        if ($statusFilter !== 'all') {
            $map = ['active' => 'active', 'paused' => 'suspended', 'deactivated' => 'closed'];
            $dbStatus = $map[$statusFilter] ?? $statusFilter;
            $query->where('status', $dbStatus);
        }

        if ($tierFilter !== 'all') {
            $query->where(function ($q) use ($tierFilter) {
                $q->whereHas('clientPackages.package', fn ($p) => $p->where('name', 'like', '%'.$tierFilter.'%'))
                    ->orWhere('notes', 'like', '%"tier":"'.$tierFilter.'"%');
            });
        }

        if ($sort === 'renewal') {
            $query->leftJoin('client_packages', 'clients.id', '=', 'client_packages.client_id')
                ->orderByRaw('client_packages.ends_at ASC NULLS LAST')
                ->select('clients.*');
        } elseif ($sort === 'usage') {
            $query->orderBy('name');
        } else {
            $query->orderBy('name', 'asc');
        }

        return $query;
    }

    public function listClientsForAdmin(
        string $search = '',
        string $statusFilter = 'all',
        string $tierFilter = 'all',
        string $sort = 'name',
    ): Collection {
        $clients = $this->getFilteredClientsQuery($search, $statusFilter, $tierFilter, $sort)->get();

        if ($sort === 'usage') {
            $clients = $clients->sortByDesc(function (Client $c) {
                $meta = $this->getClientMeta($c);
                $dl = $meta['usage']['dl'] ?? 0;
                $quota = $meta['usage']['quota'] ?? 1;

                return $dl / max(1, $quota);
            })->values();
        }

        return $clients;
    }

    public function computeStats(): array
    {
        $allClients = Client::with(['clientChannels', 'clientPackages'])->get();

        $totalCount = $allClients->count();
        $activeCount = $allClients->where('status', 'active')->count();
        $pausedCount = $allClients->where('status', 'suspended')->count();

        $renewCount = $allClients->where('status', 'active')->filter(function ($c) {
            $endsAt = $c->clientPackages->first()?->ends_at;
            if (! $endsAt) {
                return false;
            }
            $days = Carbon::now()->diffInDays(Carbon::parse($endsAt), false);

            return $days >= 0 && $days <= 45;
        })->count();

        $issuesCount = $allClients->filter(fn ($c) => $this->clientHasIssue($c))->count();

        return [
            'total' => $totalCount,
            'active' => $activeCount,
            'paused' => $pausedCount,
            'renew' => $renewCount,
            'issues' => $issuesCount,
        ];
    }

    public function clientHasIssue(Client $client): bool
    {
        if ($client->status === 'closed') {
            return false;
        }

        return $client->clientChannels->contains(fn ($ch) => $ch->failure_count > 0 || ($ch->config['health'] ?? '') === 'fail');
    }

    public function rawNotes(Client $client): array
    {
        if (empty($client->notes) || ! str_starts_with((string) $client->notes, '{')) {
            return [];
        }

        $decoded = json_decode((string) $client->notes, true);

        return is_array($decoded) ? $decoded : [];
    }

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

    public function getClientMeta(Client $client): array
    {
        $meta = $this->rawNotes($client);
        $legacyActivity = is_array($meta['activity'] ?? null) ? $meta['activity'] : [];

        $client->loadMissing(['clientPackages.package', 'clientChannels']);
        $downloads = (int) DB::table('downloads')->where('client_id', $client->id)->count();
        $lastDownload = DB::table('downloads')->where('client_id', $client->id)->max('created_at');
        $lastKeyUsed = DB::table('client_api_keys')->where('client_id', $client->id)->max('last_used_at');
        $quota = app(QuotaService::class)->getUsage($client);
        $baseSubscription = $client->clientPackages->first(function ($subscription) {
            $filter = (array) ($subscription->package?->entitlement_filter ?? []);

            return $subscription->package && empty($filter['is_addon']);
        });
        $pkgName = (string) ($baseSubscription?->package?->name ?? '');
        $tier = str_contains(strtolower($pkgName), 'premium') ? 'Premium' : (str_contains(strtolower($pkgName), 'basic') ? 'Basic' : ($pkgName !== '' ? 'Standard' : '—'));

        $auditActivity = app(ClientRepository::class)->recentActivityFor($client->id);
        $resolvedEmail = $this->resolveEmailConfig($client, defaultOnWhenMissing: true);
        $channels = is_array($meta['channels'] ?? null) ? $meta['channels'] : [];
        if ($resolvedEmail['explicit']) {
            $channels['email'] = [
                'on' => $resolvedEmail['on'],
                'health' => $resolvedEmail['health'],
                'list' => $resolvedEmail['list'],
                'alerts' => $resolvedEmail['alerts'],
            ];
        }

        return array_merge([
            'ini' => strtoupper(substr($client->name, 0, 2)),
            'grad' => 'g'.(1 + ($client->id % 8)),
            'display_type' => $client->type,
            'city' => 'Dhaka',
            'tier' => 'Standard',
            'since' => $client->created_at->format('M Y'),
            'addons' => [],
            'note_text' => $client->notes ?: '',
        ], $meta, [
            'tier' => $tier,
            'channels' => $channels,
            'activity' => array_merge($auditActivity, $legacyActivity),
            // COS-79: the exact QuotaService numbers the client portal shows
            // (month usage; null quota = unlimited) — no fabricated fallbacks.
            'usage' => [
                'dl' => $downloads,
                'quota' => $quota['media_quota'] ?? ($quota['stories_quota'] ?? null),
                'media_used' => $quota['media_used'],
                'media_quota' => $quota['media_quota'],
                'stories_used' => $quota['stories_used'],
                'stories_quota' => $quota['stories_quota'],
                'api' => $lastKeyUsed ? Carbon::parse($lastKeyUsed)->diffForHumans() : '—',
                'last' => $lastDownload ? Carbon::parse($lastDownload)->diffForHumans() : '—',
            ],
        ]);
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

    private function persistCleanNotes(Client $client, array $notes, array $clientAttributes = []): void
    {
        unset($notes['channels'], $notes['activity']);
        $client->update(array_merge($clientAttributes, [
            'notes' => json_encode($notes),
        ]));
    }

    // ─── Onboarding ─────────────────────────────────────────────

    public function onboardClient(
        string $name,
        string $email,
        string $type,
        string $city,
        string $contact,
        string $packageName,
        array $addons,
        array $channels,
    ): Client {
        $tier = str_starts_with($packageName, 'Premium') ? 'Premium'
            : (str_starts_with($packageName, 'Standard') ? 'Standard' : 'Basic');

        $packageModel = Package::where('name', $packageName)->first()
            ?? Package::first();

        $clientRoleId = Role::where('type', 'client')->value('id') ?? Role::first()?->id;

        $initials = collect(explode(' ', $name))
            ->map(fn ($w) => strtoupper(substr($w, 0, 1)))
            ->take(2)
            ->join('');

        $totalClients = Client::count();
        $grad = 'g'.(1 + ($totalClients % 8));
        $code = strtoupper(Str::slug(substr($name, 0, 4))).rand(10, 99);

        $clientId = DB::transaction(function () use ($name, $email, $type, $city, $addons, $channels, $tier, $packageModel, $clientRoleId, $initials, $grad, $code, $contact) {
            $clientId = DB::table('clients')->insertGetId([
                'public_id' => (string) Str::ulid(),
                'name' => $name,
                'code' => $code,
                'type' => 'newspaper',
                'country' => 'BD',
                'timezone' => 'Asia/Dhaka',
                'status' => 'active',
                'billing_email' => $email,
                'notes' => json_encode([
                    'ini' => $initials ?: 'CL',
                    'grad' => $grad,
                    'display_type' => $type,
                    'city' => $city ?: 'Dhaka',
                    'tier' => $tier,
                    'since' => now()->format('M Y'),
                    'addons' => $addons,
                    'note_text' => '',
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('client_users')->insert([
                'client_id' => $clientId,
                'name' => $contact ?: 'News Desk',
                'email' => $email,
                'password' => Hash::make(Str::password(16)),
                'client_role_id' => $clientRoleId,
                'can_manage_delivery' => true,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($packageModel) {
                DB::table('client_packages')->insert([
                    'client_id' => $clientId,
                    'package_id' => $packageModel->id,
                    'starts_at' => now(),
                    'ends_at' => now()->addYear(),
                    'status' => 'active',
                    'created_at' => now(),
                ]);
            }

            // Add-ons are active package subscriptions too; notes.addons is
            // presentation metadata only and is not an entitlement source.
            foreach ($addons as $addonName) {
                $addon = Package::where('name', $addonName)->where('status', 'active')->first();
                if ($addon && $packageModel?->id !== $addon->id) {
                    DB::table('client_packages')->insertOrIgnore([
                        'client_id' => $clientId,
                        'package_id' => $addon->id,
                        'starts_at' => now(),
                        'ends_at' => now()->addYear(),
                        'status' => 'active',
                        'created_at' => now(),
                    ]);
                }
            }

            $emailOn = in_array('email', $channels);
            DB::table('client_channels')->insert([
                'client_id' => $clientId,
                'type' => 'email',
                'config' => json_encode(['list' => $emailOn ? [$email] : [], 'alerts' => [], 'health' => $emailOn ? 'ok' : 'off']),
                'status' => $emailOn ? 'active' : 'disabled',
                'failure_count' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (in_array('ftp', $channels)) {
                DB::table('client_channels')->insert([
                    'client_id' => $clientId,
                    'type' => 'ftp',
                    'config' => json_encode(['host' => '', 'username' => '', 'port' => '21', 'password' => Crypt::encryptString(''), 'health' => 'ok']),
                    'status' => 'active',
                    'failure_count' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if (in_array('api', $channels)) {
                $apiKey = 'unb_live_'.Str::random(40);
                DB::table('client_channels')->insert([
                    'client_id' => $clientId,
                    'type' => 'api',
                    'config' => json_encode(['endpoint' => '', 'key_hint' => substr($apiKey, -4), 'url' => '', 'health' => 'ok', 'signing_secret' => Str::random(40)]),
                    'status' => 'active',
                    'failure_count' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('client_api_keys')->insert([
                    'client_id' => $clientId,
                    'name' => 'Default API Key',
                    'key_hash' => hash('sha256', $apiKey),
                    'scopes' => json_encode(['feed:read', 'media:read']),
                    'rate_limit_rpm' => 60,
                    'created_at' => now(),
                ]);
            }

            return $clientId;
        });

        $this->recordClientAudit((int) $clientId, 'client.onboarded', "Client onboarded — {$packageName}", '#16a34a');

        return Client::where('code', $code)->firstOrFail();
    }

    // ─── Channel Operations ─────────────────────────────────────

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
            // Temporarily set a 5s timeout for the test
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

    /**
     * @return array<int, array<string, string>>
     */
    public function licenseHistoryRows(int $clientId, ?int $limit = null): array
    {
        $records = app(ClientRepository::class)->recentDownloads($clientId, $limit);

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

            return [
                'asset' => $assetTitle,
                'license' => $lic,
                'lic_class' => $licClass,
                'downloaded_by' => $d->clientUser?->email ?? 'N/A',
                'date' => $d->created_at ? $d->created_at->format('M j, g:i A') : 'Recently',
            ];
        })->toArray();
    }

    public function exportLicenseHistoryCsv(int $clientId): StreamedResponse
    {
        $downloads = $this->licenseHistoryRows($clientId, null);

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

    // ─── Subscriptions & Packages ───────────────────────────────

    public function updatePackage(Client $client, string $packageName, array $addons, string $effectiveText): void
    {
        $packageModel = Package::where('name', $packageName)->first();
        $tier = str_starts_with($packageName, 'Premium') ? 'Premium'
            : (str_starts_with($packageName, 'Standard') ? 'Standard' : 'Basic');

        $notes = $this->rawNotes($client);
        $notes['tier'] = $tier;
        $notes['package_name'] = $packageName;
        $notes['addons'] = $addons;
        $addonsStr = ! empty($addons) ? ' + '.implode(', ', $addons) : '';

        $effective = strtolower(explode(' — ', $effectiveText)[0]);
        $this->persistCleanNotes($client, $notes);
        $this->recordClientAudit($client->id, 'client.package_updated', "Package updated → {$packageName}{$addonsStr} ({$effective})", '#3b6fe0');

        if ($packageModel) {
            // Deactivate prior base subscriptions instead of stacking them;
            // entitlement resolver reads only active rows (COS-79).
            $oldBaseIds = app(PackageRepository::class)
                ->activeSubscriptionsForClient($client->id)
                ->filter(fn (ClientPackage $cp) => ! ($cp->package?->isAddon() ?? false))
                ->pluck('id');

            if ($oldBaseIds->isNotEmpty()) {
                DB::table('client_packages')->whereIn('id', $oldBaseIds)->update(['status' => 'expired']);
            }

            ClientPackage::updateOrCreate(
                ['client_id' => $client->id, 'status' => 'active', 'package_id' => $packageModel->id],
                ['starts_at' => now()]
            );
        }
    }

    public function bulkApplyPackage(array $clientIds, string $packageName): int
    {
        $tier = str_starts_with($packageName, 'Premium') ? 'Premium'
            : (str_starts_with($packageName, 'Standard') ? 'Standard' : 'Basic');

        $packageModel = Package::where('name', $packageName)->first();
        $clients = Client::whereIn('id', $clientIds)->get();

        $count = 0;
        foreach ($clients as $client) {
            $notes = $this->rawNotes($client);
            $notes['tier'] = $tier;
            $notes['package_name'] = $packageName;

            $this->persistCleanNotes($client, $notes);
            $this->recordClientAudit($client->id, 'client.package_updated', 'Package changed → '.$packageName, '#3b6fe0');

            if ($packageModel) {
                // Deactivate prior base subscriptions instead of stacking them
                // (COS-79); entitlement resolver reads only active rows.
                $oldBaseIds = app(PackageRepository::class)
                    ->activeSubscriptionsForClient($client->id)
                    ->filter(fn (ClientPackage $cp) => ! ($cp->package?->isAddon() ?? false))
                    ->pluck('id');

                if ($oldBaseIds->isNotEmpty()) {
                    DB::table('client_packages')->whereIn('id', $oldBaseIds)->update(['status' => 'expired']);
                }

                ClientPackage::updateOrCreate(
                    ['client_id' => $client->id, 'status' => 'active', 'package_id' => $packageModel->id],
                    ['starts_at' => now()]
                );
            }
            $count++;
        }

        return $count;
    }

    // ─── Lifecycle & Status ─────────────────────────────────────

    public function pauseClient(Client $client, string $reason, ?string $resumeDate, string $note): void
    {
        $notes = $this->rawNotes($client);
        $notes['pause_reason'] = $reason;
        $resumeStr = $resumeDate ? ' · auto-resume '.$resumeDate : '';
        $noteStr = trim($note) ? ' — '.trim($note) : '';

        $this->persistCleanNotes($client, $notes, ['status' => 'suspended']);
        $this->recordClientAudit($client->id, 'client.paused', "Deliveries paused — reason: {$reason}{$resumeStr}{$noteStr}", '#f0a832');
    }

    public function resumeClient(Client $client): void
    {
        $notes = $this->rawNotes($client);
        unset($notes['pause_reason']);

        $this->persistCleanNotes($client, $notes, ['status' => 'active']);
        $this->recordClientAudit($client->id, 'client.resumed', 'Deliveries resumed', '#16a34a');
    }

    public function deactivateClient(Client $client): void
    {
        $client->clientChannels()->update(['status' => 'disabled']);

        $notes = $this->rawNotes($client);
        $this->persistCleanNotes($client, $notes, ['status' => 'closed']);
        $this->recordClientAudit($client->id, 'client.deactivated', 'Client deactivated — access revoked, records kept', '#7c7f8c');
    }

    public function reactivateClient(Client $client): void
    {
        $client->clientChannels()->update(['status' => 'active']);

        $notes = $this->rawNotes($client);
        $this->persistCleanNotes($client, $notes, ['status' => 'active']);
        $this->recordClientAudit($client->id, 'client.reactivated', 'Client reactivated', '#16a34a');
    }

    public function bulkPause(array $clientIds): int
    {
        $activeClients = Client::whereIn('id', $clientIds)
            ->where('status', 'active')
            ->get();

        $count = 0;
        foreach ($activeClients as $client) {
            $notes = $this->rawNotes($client);
            $notes['pause_reason'] = 'Client requested';

            $this->persistCleanNotes($client, $notes, ['status' => 'suspended']);
            $this->recordClientAudit($client->id, 'client.paused', 'Deliveries paused — bulk action', '#f0a832');
            $count++;
        }

        return $count;
    }

    public function saveNote(Client $client, string $noteText): void
    {
        $notes = $this->rawNotes($client);
        $notes['note_text'] = trim($noteText);

        $this->persistCleanNotes($client, $notes);
    }

    // ─── CSV Export ─────────────────────────────────────────────

    public function exportCsv(Collection $clients, bool $selectedOnly = false): StreamedResponse
    {
        $filename = $selectedOnly ? 'unb-clients-selected.csv' : 'unb-clients.csv';

        return response()->streamDownload(function () use ($clients) {
            $clients->loadMissing(['clientPackages.package', 'clientChannels']);
            $clientIds = $clients->pluck('id')->all();
            $downloadCounts = $clientIds !== []
                ? DB::table('downloads')
                    ->whereIn('client_id', $clientIds)
                    ->groupBy('client_id')
                    ->select('client_id', DB::raw('COUNT(*) as cnt'))
                    ->pluck('cnt', 'client_id')
                : collect();

            $quotaService = app(QuotaService::class);
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['name', 'type', 'city', 'tier', 'package', 'status', 'channels', 'renewal', 'downloads_this_cycle', 'quota']);

            foreach ($clients as $client) {
                $notes = $this->rawNotes($client);

                $baseSub = $client->clientPackages->first(fn ($sub) => $sub->status === 'active' && $sub->package && ! $sub->package->isAddon())
                    ?? $client->clientPackages->first();
                $pkgName = (string) ($baseSub?->package?->name ?? ($notes['package_name'] ?? 'Standard Wire'));
                $tier = str_contains(strtolower($pkgName), 'premium')
                    ? 'Premium'
                    : (str_contains(strtolower($pkgName), 'basic') ? 'Basic' : ($pkgName !== '' ? 'Standard' : ($notes['tier'] ?? 'Standard')));
                $status = $client->status === 'suspended' ? 'paused' : ($client->status === 'closed' ? 'deactivated' : 'active');

                $chans = ['portal'];
                if ($this->resolveEmailConfig($client, defaultOnWhenMissing: true)['on']) {
                    $chans[] = 'email';
                }
                if ($client->clientChannels->where('type', 'ftp')->where('status', 'active')->count()) {
                    $chans[] = 'ftp';
                }
                if ($client->clientChannels->where('type', 'api')->where('status', 'active')->count()) {
                    $chans[] = 'api';
                }

                $renewal = $baseSub?->ends_at?->format('j M Y') ?? '—';
                $dl = (int) ($downloadCounts[$client->id] ?? 0);
                $limits = $quotaService->getQuotaLimits($client);
                $quota = $limits['media_quota'] ?? ($limits['stories_quota'] ?? 'Unlimited');

                fputcsv($handle, CsvSanitizer::sanitizeRow([
                    $client->name,
                    $notes['display_type'] ?? $client->type,
                    $notes['city'] ?? 'Dhaka',
                    $tier,
                    $pkgName,
                    $status,
                    implode(' + ', $chans),
                    $renewal,
                    $dl,
                    $quota,
                ]));
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
