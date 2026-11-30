<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientChannel;
use App\Models\ClientEntitlementOverride;
use App\Models\ClientPackage;
use App\Models\ClientUser;
use App\Models\Download;
use App\Models\Package;
use App\Models\Role;
use App\Models\User;
use App\Repositories\ClientRepository;
use App\Services\Billing\QuotaService;
use App\Services\ClientService;
use App\Services\Delivery\FtpDiskFactory;
use App\Services\PortalAccountService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class Phase3ClientDeliveryServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_quota_service_saves_and_clears_client_overrides(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true, 'status' => 'active']);
        $pkg = Package::factory()->create([
            'status' => 'active',
            'stories_quota' => 200,
            'media_quota' => 50,
            'entitlement_filter' => ['languages' => ['en']],
        ]);
        $client = Client::factory()->create(['status' => 'active']);
        ClientPackage::create([
            'client_id' => $client->id,
            'package_id' => $pkg->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
        ]);

        $quota = app(QuotaService::class);
        $usage = $quota->saveClientOverrides($client, 500, null, $admin->id);

        $this->assertSame(500, $usage['stories_quota']);
        $this->assertSame(50, $usage['media_quota']);
        $this->assertDatabaseHas('client_entitlement_overrides', [
            'client_id' => $client->id,
            'override_stories_quota' => true,
            'stories_quota' => 500,
            'override_media_quota' => false,
            'updated_by' => $admin->id,
        ]);

        $quota->clearClientOverrides($client->id);
        $this->assertNull(ClientEntitlementOverride::where('client_id', $client->id)->first());
        $this->assertSame(200, $quota->getQuotaLimits($client)['stories_quota']);
    }

    public function test_portal_account_service_toggles_delivery_manager(): void
    {
        $client = Client::factory()->create(['status' => 'active']);
        $role = Role::create(['name' => 'Portal Reader', 'type' => 'client', 'is_locked' => false]);
        $user = ClientUser::create([
            'client_id' => $client->id,
            'name' => 'Desk User',
            'email' => 'desk-mgr@example.com',
            'password' => 'secret123',
            'client_role_id' => $role->id,
            'can_manage_delivery' => false,
            'status' => 'active',
        ]);

        $svc = app(PortalAccountService::class);
        $toggled = $svc->toggleDeliveryManager($user);
        $this->assertTrue($toggled->can_manage_delivery);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'client_user',
            'entity_id' => $user->id,
            'action' => 'portal_user.delivery_manager_toggled',
        ]);
    }

    public function test_client_service_handles_delivery_snapshot_ftp_latency_and_csv_export(): void
    {
        $client = Client::factory()->create(['status' => 'active', 'code' => 'SVC1']);
        $ftp = ClientChannel::create([
            'client_id' => $client->id,
            'type' => 'ftp',
            'config' => ['host' => 'ftp.example.com', 'port' => '21', 'username' => 'unb', 'password' => ''],
            'status' => 'active',
        ]);

        $mockDisk = Mockery::mock(FilesystemAdapter::class);
        $mockDisk->shouldReceive('write')->once()->andReturn(true);
        $mockDisk->shouldReceive('delete')->once()->andReturn(true);
        $mockFactory = Mockery::mock(FtpDiskFactory::class);
        $mockFactory->shouldReceive('make')->once()->andReturn($mockDisk);
        $this->app->instance(FtpDiskFactory::class, $mockFactory);

        $svc = app(ClientService::class);
        $latency = $svc->testFtpConnectionWithLatency($client);
        $this->assertGreaterThanOrEqual(0, $latency);
        $this->assertSame('ok', $ftp->fresh()->config['health']);

        $svc->saveSftpCredentials($client, 'sftp.example.com', '22', 'desk', 'SSH key (recommended)', '••••••••••••', true);
        $svc->savePushSettings($client, 'NITF', 'Hourly digest', ['english_wire' => true]);
        $svc->saveWebhookSettings($client, 'https://hook.example.com/unb', ['breaking' => true]);

        $snap = $svc->loadDeliverySnapshot($client->fresh());
        $this->assertSame('sftp.example.com', $snap['sftpHost']);
        $this->assertSame('NITF', $snap['wireFormat']);
        $this->assertSame('https://hook.example.com/unb', $snap['webhookUrl']);

        Download::create(['client_id' => $client->id, 'item_type' => 'media', 'item_id' => 99]);
        $rows = $svc->licenseHistoryRows($client->id, 10);
        $this->assertCount(1, $rows);

        $clientsList = $svc->listClientsForAdmin('', 'all', 'all', 'usage');
        $this->assertTrue($clientsList->contains('id', $client->id));
        $this->assertNotNull(app(ClientRepository::class)->findWithAdminRelations($client->id));
    }
}
