<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ClientApiKey;
use App\Models\ClientChannel;
use App\Models\ClientPackage;
use App\Models\Package;
use App\Models\Role;
use App\Repositories\AuditLogRepository;
use App\Repositories\PackageRepository;
use App\Services\Billing\QuotaService;
use App\Services\Delivery\FtpDiskFactory;
use App\Support\CsvSanitizer;
use App\Support\NetworkGuard;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ClientService
{
    // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Query & Stats Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬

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

    public function getClientMeta(Client $client): array
    {
        $meta = [];
        if (! empty($client->notes) && str_starts_with($client->notes, '{')) {
            $decoded = json_decode($client->notes, true);
            if (is_array($decoded)) {
                $meta = $decoded;
            }
        }

        $client->loadMissing('clientPackages.package');
        $downloads = (int) DB::table('downloads')->where('client_id', $client->id)->count();
        $lastDownload = DB::table('downloads')->where('client_id', $client->id)->max('created_at');
        $lastKeyUsed = DB::table('client_api_keys')->where('client_id', $client->id)->max('last_used_at');
        $quota = app(QuotaService::class)->getUsage($client);
        $baseSubscription = $client->clientPackages->first(function ($subscription) {
            $filter = (array) ($subscription->package?->entitlement_filter ?? []);

            return $subscription->package && empty($filter['is_addon']);
        });
        $pkgName = (string) ($baseSubscription?->package?->name ?? '');
        $tier = str_contains(strtolower($pkgName), 'premium') ? 'Premium' : (str_contains(strtolower($pkgName), 'basic') ? 'Basic' : ($pkgName !== '' ? 'Standard' : 'Ã¢â‚¬â€'));

        return array_merge([
            'ini' => strtoupper(substr($client->name, 0, 2)),
            'grad' => 'g'.(1 + ($client->id % 8)),
            'display_type' => $client->type,
            'city' => 'Dhaka',
            'tier' => 'Standard',
            'since' => $client->created_at->format('M Y'),
            'addons' => [],
            'note_text' => $client->notes ?: '',
            'activity' => [],
        ], $meta, [
            'tier' => $tier,
            // COS-79: the exact QuotaService numbers the client portal shows
            // (month usage; null quota = unlimited) Ã¢â‚¬â€ no fabricated fallbacks.
            'usage' => [
                'dl' => $downloads,
                'quota' => $quota['media_quota'] ?? ($quota['stories_quota'] ?? null),
                'media_used' => $quota['media_used'],
                'media_quota' => $quota['media_quota'],
                'stories_used' => $quota['stories_used'],
                'stories_quota' => $quota['stories_quota'],
                'api' => $lastKeyUsed ? Carbon::parse($lastKeyUsed)->diffForHumans() : 'Ã¢â‚¬â€',
                'last' => $lastDownload ? Carbon::parse($lastDownload)->diffForHumans() : 'Ã¢â‚¬â€',
            ],
        ]);
    }

    // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Onboarding Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬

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

        DB::transaction(function () use ($name, $email, $type, $city, $packageName, $addons, $channels, $tier, $packageModel, $clientRoleId, $initials, $grad, $code, $contact) {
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
                    'activity' => [
                        ['c' => '#16a34a', 't' => "Client onboarded Ã¢â‚¬â€ {$packageName}", 'w' => 'Just now'],
                    ],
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
        });

        return Client::where('code', $code)->firstOrFail();
    }

    // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Channel Operations Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬

    public function toggleChannel(Client $client, string $type): void
    {
        $meta = $this->getClientMeta($client);

        if ($type === 'email') {
            $emOn = ! ($meta['channels']['email']['on'] ?? true);
            $meta['channels']['email']['on'] = $emOn;
            $meta['channels']['email']['health'] = $emOn ? 'ok' : 'off';
            $meta['activity'] = array_merge([
                ['c' => $emOn ? '#16a34a' : '#7c7f8c', 't' => 'Email channel '.($emOn ? 'enabled' : 'disabled'), 'w' => 'Just now'],
            ], $meta['activity'] ?? []);

            $client->update(['notes' => json_encode($meta)]);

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
            $meta['activity'] = array_merge([
                ['c' => $isNowOn ? '#16a34a' : '#7c7f8c', 't' => "{$chanName} channel ".($isNowOn ? 'enabled' : 'disabled'), 'w' => 'Just now'],
            ], $meta['activity'] ?? []);
            $client->update(['notes' => json_encode($meta)]);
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
            $meta['activity'] = array_merge([
                ['c' => '#16a34a', 't' => "{$chanName} channel enabled", 'w' => 'Just now'],
            ], $meta['activity'] ?? []);
            $client->update(['notes' => json_encode($meta)]);
        }
    }

    public function addEmailRecipient(Client $client, string $email): void
    {
        $meta = $this->getClientMeta($client);
        $list = $meta['channels']['email']['list'] ?? [];
        if (! in_array($email, $list)) {
            $list[] = $email;
            $meta['channels']['email']['list'] = $list;
            $client->update(['notes' => json_encode($meta)]);
        }
    }

    public function removeEmailRecipient(Client $client, string $email): void
    {
        $meta = $this->getClientMeta($client);
        $list = $meta['channels']['email']['list'] ?? [];
        $meta['channels']['email']['list'] = array_values(array_diff($list, [$email]));
        $client->update(['notes' => json_encode($meta)]);
    }

    public function testFtpConnection(Client $client): void
    {
        $ftpChan = $client->clientChannels->firstWhere('type', 'ftp');
        if (! $ftpChan) {
            return;
        }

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

            $ftpChan->config = $originalConfig;
            $cfg = $ftpChan->config ?? [];
            $cfg['health'] = 'ok';

            $ftpChan->update([
                'config' => $cfg,
                'failure_count' => 0,
                'last_success_at' => now(),
            ]);

            $meta = $this->getClientMeta($client);
            $meta['activity'] = array_merge([
                ['c' => '#16a34a', 't' => 'FTP connection test passed', 'w' => 'Just now'],
            ], $meta['activity'] ?? []);
            $client->update(['notes' => json_encode($meta)]);

        } catch (\Exception $e) {
            $ftpChan->config = $originalConfig ?? [];
            $cfg = $ftpChan->config ?? [];
            $cfg['health'] = 'fail';

            $ftpChan->update([
                'config' => $cfg,
                'failure_count' => $ftpChan->failure_count + 1,
            ]);

            $meta = $this->getClientMeta($client);
            $meta['activity'] = array_merge([
                ['c' => '#dc2626', 't' => 'FTP connection failed: '.Str::limit($e->getMessage(), 60), 'w' => 'Just now'],
            ], $meta['activity'] ?? []);
            $client->update(['notes' => json_encode($meta)]);

            throw $e;
        }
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

        $meta = $this->getClientMeta($client);
        $meta['activity'] = array_merge([
            ['c' => '#3b6fe0', 't' => 'FTP credentials updated', 'w' => 'Just now'],
        ], $meta['activity'] ?? []);
        $client->update(['notes' => json_encode($meta)]);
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

        $meta = $this->getClientMeta($client);
        $meta['activity'] = array_merge([
            ['c' => '#f0a832', 't' => 'API key regenerated Ã¢â‚¬â€ old key invalidated', 'w' => 'Just now'],
        ], $meta['activity'] ?? []);
        $client->update(['notes' => json_encode($meta)]);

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

    // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Subscriptions & Packages Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬

    public function updatePackage(Client $client, string $packageName, array $addons, string $effectiveText): void
    {
        $packageModel = Package::where('name', $packageName)->first();
        $tier = str_starts_with($packageName, 'Premium') ? 'Premium'
            : (str_starts_with($packageName, 'Standard') ? 'Standard' : 'Basic');

        $meta = $this->getClientMeta($client);
        $meta['tier'] = $tier;
        $meta['package_name'] = $packageName;
        $meta['addons'] = $addons;
        $addonsStr = ! empty($addons) ? ' + '.implode(', ', $addons) : '';

        $effective = strtolower(explode(' — ', $effectiveText)[0]);
        $meta['activity'] = array_merge([
            ['c' => '#3b6fe0', 't' => "Package updated Ã¢â€ â€™ {$packageName}{$addonsStr} ({$effective})", 'w' => 'Just now'],
        ], $meta['activity'] ?? []);

        $client->update(['notes' => json_encode($meta)]);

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
            $meta = $this->getClientMeta($client);
            $meta['tier'] = $tier;
            $meta['package_name'] = $packageName;
            $meta['activity'] = array_merge([
                ['c' => '#3b6fe0', 't' => 'Package changed Ã¢â€ â€™ '.$packageName, 'w' => 'Just now'],
            ], $meta['activity'] ?? []);

            $client->update([
                'notes' => json_encode($meta),
            ]);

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

    // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Lifecycle & Status Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬

    public function pauseClient(Client $client, string $reason, ?string $resumeDate, string $note): void
    {
        $meta = $this->getClientMeta($client);
        $meta['pause_reason'] = $reason;
        $resumeStr = $resumeDate ? ' Ã‚Â· auto-resume '.$resumeDate : '';
        $noteStr = trim($note) ? ' Ã¢â‚¬â€ '.trim($note) : '';

        $meta['activity'] = array_merge([
            ['c' => '#f0a832', 't' => "Deliveries paused Ã¢â‚¬â€ reason: {$reason}{$resumeStr}{$noteStr}", 'w' => 'Just now'],
        ], $meta['activity'] ?? []);

        $client->update([
            'status' => 'suspended',
            'notes' => json_encode($meta),
        ]);
    }

    public function resumeClient(Client $client): void
    {
        $meta = $this->getClientMeta($client);
        unset($meta['pause_reason']);
        $meta['activity'] = array_merge([
            ['c' => '#16a34a', 't' => 'Deliveries resumed', 'w' => 'Just now'],
        ], $meta['activity'] ?? []);

        $client->update([
            'status' => 'active',
            'notes' => json_encode($meta),
        ]);
    }

    public function deactivateClient(Client $client): void
    {
        $client->clientChannels()->update(['status' => 'disabled']);

        $meta = $this->getClientMeta($client);
        $meta['activity'] = array_merge([
            ['c' => '#7c7f8c', 't' => 'Client deactivated Ã¢â‚¬â€ access revoked, records kept', 'w' => 'Just now'],
        ], $meta['activity'] ?? []);

        $client->update([
            'status' => 'closed',
            'notes' => json_encode($meta),
        ]);
    }

    public function reactivateClient(Client $client): void
    {
        $client->clientChannels()->update(['status' => 'active']);

        $meta = $this->getClientMeta($client);
        $meta['activity'] = array_merge([
            ['c' => '#16a34a', 't' => 'Client reactivated', 'w' => 'Just now'],
        ], $meta['activity'] ?? []);

        $client->update([
            'status' => 'active',
            'notes' => json_encode($meta),
        ]);
    }

    public function bulkPause(array $clientIds): int
    {
        $activeClients = Client::whereIn('id', $clientIds)
            ->where('status', 'active')
            ->get();

        $count = 0;
        foreach ($activeClients as $client) {
            $meta = $this->getClientMeta($client);
            $meta['activity'] = array_merge([
                ['c' => '#f0a832', 't' => 'Deliveries paused Ã¢â‚¬â€ bulk action', 'w' => 'Just now'],
            ], $meta['activity'] ?? []);
            $meta['pause_reason'] = 'Client requested';

            $client->update([
                'status' => 'suspended',
                'notes' => json_encode($meta),
            ]);
            $count++;
        }

        return $count;
    }

    public function saveNote(Client $client, string $noteText): void
    {
        $meta = $this->getClientMeta($client);
        $meta['note_text'] = trim($noteText);

        $client->update(['notes' => json_encode($meta)]);
    }

    // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ CSV Export Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬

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
                $notes = (! empty($client->notes) && str_starts_with($client->notes, '{'))
                    ? (json_decode($client->notes, true) ?: [])
                    : [];

                $baseSub = $client->clientPackages->first(fn ($sub) => $sub->status === 'active' && $sub->package && ! $sub->package->isAddon())
                    ?? $client->clientPackages->first();
                $pkgName = (string) ($baseSub?->package?->name ?? ($notes['package_name'] ?? 'Standard Wire'));
                $tier = str_contains(strtolower($pkgName), 'premium')
                    ? 'Premium'
                    : (str_contains(strtolower($pkgName), 'basic') ? 'Basic' : ($pkgName !== '' ? 'Standard' : ($notes['tier'] ?? 'Standard')));
                $status = $client->status === 'suspended' ? 'paused' : ($client->status === 'closed' ? 'deactivated' : 'active');

                $chans = ['portal'];
                if ($notes['channels']['email']['on'] ?? true) {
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
