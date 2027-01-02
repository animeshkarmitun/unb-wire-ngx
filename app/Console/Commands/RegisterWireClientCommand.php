<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Models\ClientChannel;
use App\Models\ClientPackage;
use App\Models\Package;
use App\Services\ApiKeyService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class RegisterWireClientCommand extends Command
{
    protected $signature = 'wire:register-client
        {--code=UNB-PROJECT : Unique client code}
        {--name=UNB Project : Client display name}
        {--webhook-url= : Target webhook URL on UNB Project backend}
        {--secret= : HMAC signing secret (generated if omitted)}
        {--rotate-key : Issue a new API key even if an active one already exists}';

    protected $description = 'Idempotently register or update a B2B webhook client (default: UNB Project) with full EN/BN/media access.';

    public function handle(ApiKeyService $apiKeys): int
    {
        $code = strtoupper(trim((string) $this->option('code')));
        $name = trim((string) $this->option('name'));
        $webhookUrl = trim((string) ($this->option('webhook-url') ?: config('unb.project_webhook_url', '')));

        if ($webhookUrl === '' || ! filter_var($webhookUrl, FILTER_VALIDATE_URL)) {
            $this->error('Please provide a valid --webhook-url (e.g. http://127.0.0.1:8000/api/v1/webhooks/unb-wire).');

            return self::FAILURE;
        }

        $client = Client::updateOrCreate(
            ['code' => $code],
            [
                'name' => $name,
                'type' => 'online',
                'country' => 'BD',
                'timezone' => 'Asia/Dhaka',
                'status' => 'active',
                'billing_email' => 'desk@unb.com.bd',
            ]
        );

        $package = Package::updateOrCreate(
            ['code' => 'PKG-UNB-ALL'],
            [
                'name' => 'UNB All Access (EN+BN+Media)',
                'kind' => 'bundle',
                'status' => 'active',
                'price_monthly' => 0,
                'entitlement_filter' => [
                    'languages' => ['en', 'bn'],
                    'category_ids' => null,
                    'media_kinds' => ['photo', 'video'],
                ],
            ]
        );

        ClientPackage::firstOrCreate(
            [
                'client_id' => $client->id,
                'package_id' => $package->id,
                'status' => 'active',
            ],
            [
                'starts_at' => now()->subMinute(),
                'ends_at' => null,
            ]
        );

        $existingChannel = ClientChannel::where('client_id', $client->id)
            ->where('type', 'webhook')
            ->first();

        $existingConfig = is_array($existingChannel?->config) ? $existingChannel->config : [];
        $secretOption = trim((string) $this->option('secret'));
        $secret = $secretOption !== ''
            ? $secretOption
            : (string) ($existingConfig['signing_secret'] ?? Str::random(48));

        $channel = ClientChannel::updateOrCreate(
            [
                'client_id' => $client->id,
                'type' => 'webhook',
            ],
            [
                'status' => 'active',
                'failure_count' => 0,
                'config' => [
                    'url' => $webhookUrl,
                    'signing_secret' => $secret,
                    'triggers' => [],
                ],
            ]
        );

        $rawApiKey = null;
        $hasActiveKey = $client->apiKeys()
            ->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->exists();

        if (! $hasActiveKey || $this->option('rotate-key')) {
            [, $rawApiKey] = $apiKeys->issue(
                $client,
                "{$name} Wire Sync",
                ['feed:read', 'media:read'],
                120
            );
        }

        $this->info("Registered wire client: {$client->name} ({$client->code}) [public_id={$client->public_id}]");
        $this->line("Package: {$package->code} ({$package->name})");
        $this->line("Webhook channel #{$channel->id}: {$webhookUrl}");
        $this->line("UNB_WIRE_WEBHOOK_SECRET={$secret}");
        if ($rawApiKey !== null) {
            $this->line("UNB_WIRE_API_KEY={$rawApiKey}");
        } else {
            $this->line('API key already exists (pass --rotate-key to issue a new one).');
        }

        return self::SUCCESS;
    }
}
