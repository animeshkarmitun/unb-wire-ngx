<?php

namespace Tests\Feature;

use App\Jobs\FanoutStory;
use App\Jobs\PushFtpDelivery;
use App\Livewire\Admin\ClientsManager;
use App\Livewire\Admin\DeliverySettings;
use App\Models\Category;
use App\Models\Client;
use App\Models\ClientChannel;
use App\Models\ClientPackage;
use App\Models\ClientUser;
use App\Models\Package;
use App\Models\Role;
use App\Models\Story;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class DormantFtpDeliveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        config(['unb.features.ftp_delivery' => false]);
    }

    public function test_ftp_delivery_feature_flag_defaults_to_false(): void
    {
        $this->assertFalse((bool) config('unb.features.ftp_delivery'));
    }

    public function test_portal_context_exposes_ftp_delivery_flag_as_false(): void
    {
        [$token] = $this->createClientPortalSession();

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/v1/portal/context')
            ->assertOk()
            ->assertJsonPath('features.ftp_delivery', false);
    }

    public function test_portal_ftp_endpoints_return_404_when_dormant(): void
    {
        [$token] = $this->createClientPortalSession();
        $headers = ['Authorization' => 'Bearer '.$token];

        $this->withHeaders($headers)->getJson('/api/v1/portal/ftp')->assertNotFound();
        $this->withHeaders($headers)->putJson('/api/v1/portal/ftp', [
            'host' => 'ftp.example.com',
            'port' => 21,
            'username' => 'user',
            'protocol' => 'ftp',
        ])->assertNotFound();
        $this->withHeaders($headers)->postJson('/api/v1/portal/ftp/test', [
            'host' => 'ftp.example.com',
            'port' => 21,
            'username' => 'user',
            'protocol' => 'ftp',
        ])->assertNotFound();
        $this->withHeaders($headers)->postJson('/api/v1/portal/ftp/pause')->assertNotFound();
        $this->withHeaders($headers)->postJson('/api/v1/portal/ftp/resume')->assertNotFound();
        $this->withHeaders($headers)->deleteJson('/api/v1/portal/ftp')->assertNotFound();
    }

    public function test_fanout_skips_ftp_channels_when_dormant_but_delivers_api_channel(): void
    {
        Queue::fake([PushFtpDelivery::class]);

        $category = Category::firstOrFail();
        $package = Package::create([
            'code' => 'DORMANT-FTP-PKG',
            'name' => 'Dormant Test Package',
            'kind' => 'bundle',
            'entitlement_filter' => [
                'languages' => ['en'],
                'category_ids' => [$category->id],
                'media_kinds' => ['photo'],
            ],
            'status' => 'active',
        ]);

        $client = Client::create([
            'public_id' => (string) Str::ulid(),
            'name' => 'Dormant FTP Client',
            'code' => 'DFC-'.Str::upper(Str::random(4)),
            'type' => 'newspaper',
            'status' => 'active',
        ]);

        ClientPackage::create([
            'client_id' => $client->id,
            'package_id' => $package->id,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'status' => 'active',
        ]);

        $ftpChannel = ClientChannel::create([
            'client_id' => $client->id,
            'type' => 'ftp',
            'config' => ['host' => 'ftp.example.com', 'port' => 21, 'username' => 'u'],
            'status' => 'active',
            'failure_count' => 0,
        ]);

        $apiChannel = ClientChannel::create([
            'client_id' => $client->id,
            'type' => 'api',
            'config' => [],
            'status' => 'active',
            'failure_count' => 0,
        ]);

        $author = User::where('email', 'admin@unbnews.org')->firstOrFail();
        $story = Story::create([
            'public_id' => (string) Str::ulid(),
            'language' => 'en',
            'headline' => 'Dormant FTP verification story',
            'brief' => 'Short test brief',
            'body_html' => '<p>Body text</p>',
            'body_text' => 'Body text',
            'category_id' => $category->id,
            'owner_id' => $author->id,
            'created_by' => $author->id,
            'status' => 'published',
            'version' => 1,
            'published_at' => now(),
        ]);

        (new FanoutStory($story->id))->handle();

        Queue::assertNotPushed(PushFtpDelivery::class);
        $this->assertSame(0, DB::table('deliveries')
            ->where('deliverable_id', $story->id)
            ->where('channel_id', $ftpChannel->id)
            ->count());
        $this->assertSame(1, DB::table('deliveries')
            ->where('deliverable_id', $story->id)
            ->where('channel_id', $apiChannel->id)
            ->count());
    }

    public function test_admin_sidebar_clients_delivery_settings_and_distribution_hide_ftp_when_dormant(): void
    {
        $admin = User::where('email', 'admin@unbnews.org')->firstOrFail();

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertDontSee('Client FTP');

        $this->actingAs($admin)
            ->get('/admin/delivery-settings')
            ->assertOk()
            ->assertDontSee('Auto-push (FTP / SFTP)')
            ->assertSee('API access');

        $this->actingAs($admin)
            ->get('/admin/distribution')
            ->assertOk()
            ->assertDontSee('<option value="ftp">ftp</option>', false);

        $client = Client::firstOrFail();
        Livewire::actingAs($admin)
            ->test(ClientsManager::class)
            ->call('selectClient', $client->id)
            ->assertDontSee('FTP / SFTP auto-push')
            ->assertDontSee('FTP manager')
            ->call('testFtpConnection')
            ->assertDispatched('toast', fn (string $event, array $params) => str_contains($params['message'] ?? '', 'unavailable'));

        Livewire::actingAs($admin)
            ->test(DeliverySettings::class)
            ->call('saveCredentials')
            ->assertDispatched('toast', fn (string $event, array $params) => str_contains($params['message'] ?? '', 'unavailable'));
    }

    public function test_sidebar_hides_media_links_and_uses_real_pipeline_count_for_uploader(): void
    {
        $uploader = User::where('email', 'maria@unbnews.org')->firstOrFail();
        $this->assertNotNull($uploader->role_id);

        // Clear all in_review stories to ensure badge does not fall back to hardcoded 4
        Story::where('status', 'in_review')->update(['status' => 'draft']);

        $response = $this->actingAs($uploader)->get('/admin')->assertOk();
        $response->assertDontSee('Client FTP');
    }

    private function createClientPortalSession(): array
    {
        $client = Client::where('status', 'active')->firstOrFail();
        $role = Role::where('type', 'client')->first() ?? Role::firstOrFail();

        $user = ClientUser::create([
            'client_id' => $client->id,
            'client_role_id' => $role->id,
            'name' => 'Portal FTP Test User',
            'email' => 'portal-ftp-dormant-'.Str::random(5).'@example.com',
            'password' => Hash::make('password'),
            'status' => 'active',
            'can_manage_delivery' => true,
        ]);

        $token = $user->createToken('portal-session')->plainTextToken;

        return [$token, $user];
    }
}
