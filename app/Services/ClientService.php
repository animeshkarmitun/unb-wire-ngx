<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ClientPackage;
use App\Models\Package;
use App\Models\Role;
use App\Repositories\AuditLogRepository;
use App\Repositories\ClientRepository;
use App\Repositories\PackageRepository;
use App\Services\Billing\QuotaService;
use App\Support\CsvSanitizer;
use Carbon\Carbon;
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
        $resolvedEmail = $this->channels()->resolveEmailConfig($client, defaultOnWhenMissing: true);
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
            $channels = $this->channels();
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
                if ($channels->resolveEmailConfig($client, defaultOnWhenMissing: true)['on']) {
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

    // ─── Delegated Channel & License Operations ─────────────────

    public function resolveEmailConfig(Client $client, bool $defaultOnWhenMissing = false): array
    {
        return $this->channels()->resolveEmailConfig($client, $defaultOnWhenMissing);
    }

    public function toggleChannel(Client $client, string $type): void
    {
        $this->channels()->toggleChannel($client, $type);
    }

    public function addEmailRecipient(Client $client, string $email): void
    {
        $this->channels()->addEmailRecipient($client, $email);
    }

    public function removeEmailRecipient(Client $client, string $email): void
    {
        $this->channels()->removeEmailRecipient($client, $email);
    }

    public function saveEmailAlertsConfig(Client $client, array $recipients, array $alerts): void
    {
        $this->channels()->saveEmailAlertsConfig($client, $recipients, $alerts);
    }

    public function testFtpConnection(Client $client): void
    {
        $this->channels()->testFtpConnection($client);
    }

    public function testFtpConnectionWithLatency(Client $client): int
    {
        return $this->channels()->testFtpConnectionWithLatency($client);
    }

    public function togglePushMaster(int $clientId, bool $enabled): void
    {
        $this->channels()->togglePushMaster($clientId, $enabled);
    }

    public function loadDeliverySnapshot(Client $client): array
    {
        return $this->channels()->loadDeliverySnapshot($client);
    }

    public function saveSftpCredentials(Client $client, string $host, string $port, string $user, string $authType, string $rawPasswordInput, bool $pushMaster): void
    {
        $this->channels()->saveSftpCredentials($client, $host, $port, $user, $authType, $rawPasswordInput, $pushMaster);
    }

    public function savePushSettings(Client $client, string $wireFormat, string $pushSchedule, array $channels): void
    {
        $this->channels()->savePushSettings($client, $wireFormat, $pushSchedule, $channels);
    }

    public function saveWebhookSettings(Client $client, string $webhookUrl, array $triggers): void
    {
        $this->channels()->saveWebhookSettings($client, $webhookUrl, $triggers);
    }

    public function saveFtpCredentials(Client $client, string $host, string $user, string $port, string $pass): void
    {
        $this->channels()->saveFtpCredentials($client, $host, $user, $port, $pass);
    }

    public function regenerateApiKey(Client $client): string
    {
        return $this->channels()->regenerateApiKey($client);
    }

    public function saveWebhookUrl(Client $client, string $webhookUrl): void
    {
        $this->channels()->saveWebhookUrl($client, $webhookUrl);
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function licenseHistoryRows(int $clientId, ?int $limit = null): array
    {
        return $this->licenses()->licenseHistoryRows($clientId, $limit);
    }

    public function exportLicenseHistoryCsv(int $clientId): StreamedResponse
    {
        return $this->licenses()->exportLicenseHistoryCsv($clientId);
    }

    private function channels(): ClientChannelService
    {
        return app(ClientChannelService::class);
    }

    private function licenses(): ClientLicenseService
    {
        return app(ClientLicenseService::class);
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
}
