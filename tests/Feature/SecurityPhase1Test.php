<?php

namespace Tests\Feature;

use App\Events\StoryPublished;
use App\Livewire\Admin\ApPhotoManager;
use App\Livewire\Admin\DeliverySettings;
use App\Livewire\Admin\NewsList;
use App\Livewire\Admin\RolesManager;
use App\Livewire\Admin\StoryView;
use App\Models\Category;
use App\Models\Client;
use App\Models\ClientChannel;
use App\Models\ClientPackage;
use App\Models\ClientUser;
use App\Models\MediaAsset;
use App\Models\Package;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Story;
use App\Models\User;
use App\Services\ApiKeyService;
use App\Services\ClientService;
use App\Services\HtmlSanitizer;
use App\Support\NetworkGuard;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class SecurityPhase1Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_inactive_staff_blocked_on_login_and_existing_web_session(): void
    {
        $editorRole = Role::where('name', 'Editor')->firstOrFail();
        $inactive = User::factory()->create([
            'role_id' => $editorRole->id,
            'status' => 'deactivated',
            'password' => Hash::make('SecretPass123!'),
        ]);

        // Login form rejects deactivated staff
        $this->post('/login', [
            'email' => $inactive->email,
            'password' => 'SecretPass123!',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        // Persisted web session / actingAs is rejected by EnsureActiveStaff middleware
        $this->actingAs($inactive)
            ->get('/admin')
            ->assertRedirect(route('login'));
        $this->assertGuest();

        $this->actingAs($inactive)
            ->getJson('/admin')
            ->assertStatus(403);
        $this->assertGuest();
    }

    public function test_suspended_client_and_deactivated_portal_user_blocked_and_reset_revokes_tokens(): void
    {
        $suspendedClient = Client::factory()->create(['status' => 'suspended']);
        $userOfSuspended = ClientUser::factory()->create([
            'client_id' => $suspendedClient->id,
            'status' => 'active',
            'password' => Hash::make('PortalPass123!'),
        ]);

        $this->postJson('/api/v1/portal/login', [
            'email' => $userOfSuspended->email,
            'password' => 'PortalPass123!',
        ])->assertStatus(403);

        $susToken = $userOfSuspended->createToken('portal')->plainTextToken;
        $this->getJson('/api/v1/portal/profile', [
            'Authorization' => 'Bearer '.$susToken,
        ])->assertStatus(403);

        $activeClient = Client::factory()->create(['status' => 'active']);
        $inactivePortalUser = ClientUser::factory()->create([
            'client_id' => $activeClient->id,
            'status' => 'deactivated',
            'password' => Hash::make('PortalPass123!'),
        ]);
        $inactToken = $inactivePortalUser->createToken('portal')->plainTextToken;
        $this->getJson('/api/v1/portal/profile', [
            'Authorization' => 'Bearer '.$inactToken,
        ])->assertStatus(403);

        // Password reset revokes all existing Sanctum tokens
        $activePortalUser = ClientUser::factory()->create([
            'client_id' => $activeClient->id,
            'status' => 'active',
            'password' => Hash::make('OldPass123!'),
        ]);
        $activePortalUser->createToken('portal-1');
        $activePortalUser->createToken('portal-2');
        $this->assertSame(2, $activePortalUser->tokens()->count());

        $resetToken = 'reset-token-abc123';
        DB::table('password_reset_tokens')->insert([
            'email' => $activePortalUser->email,
            'token' => Hash::make($resetToken),
            'created_at' => now(),
        ]);

        $this->postJson('/api/v1/portal/reset-password', [
            'token' => $resetToken,
            'email' => $activePortalUser->email,
            'password' => 'NewPass123!',
            'password_confirmation' => 'NewPass123!',
        ])->assertOk();

        $this->assertSame(0, $activePortalUser->tokens()->count());
    }

    public function test_api_rbac_and_horizon_gate_enforcement(): void
    {
        $unpriv = User::factory()->create(['role_id' => null, 'status' => 'active', 'is_superadmin' => false]);
        $editorRole = Role::where('name', 'Editor')->firstOrFail();
        $superRole = Role::where('name', 'Admin')->firstOrFail();

        $activeSuper = User::factory()->create(['role_id' => $superRole->id, 'status' => 'active', 'is_superadmin' => true]);
        $inactiveSuper = User::factory()->create(['role_id' => $superRole->id, 'status' => 'deactivated', 'is_superadmin' => true]);
        $editor = User::factory()->create(['role_id' => $editorRole->id, 'status' => 'active', 'is_superadmin' => false]);

        $asset = MediaAsset::create([
            'public_id' => (string) Str::ulid(),
            'kind' => 'photo',
            'status' => 'library',
            'caption' => 'Caption',
            'credit_line' => 'UNB',
            'title' => 'RBAC Check',
            'mime' => 'image/jpeg',
            'size_bytes' => 100,
            'checksum' => hash('sha256', 'rbac-check'),
            'storage_disk' => 's3',
            'original_path' => 'originals/rbac.jpg',
            'derivatives' => [],
            'uploaded_by' => $activeSuper->id,
        ]);

        $this->actingAs($unpriv)
            ->getJson("/api/media/{$asset->public_id}/presigned")
            ->assertStatus(403);

        // ClientUser token cannot hit staff /api/ai/{kind}
        $client = Client::factory()->create(['status' => 'active']);
        $clientUser = ClientUser::factory()->create(['client_id' => $client->id, 'status' => 'active']);
        $clientToken = $clientUser->createToken('portal')->plainTextToken;
        $this->postJson('/api/ai/headline', ['text' => 'Test'], [
            'Authorization' => 'Bearer '.$clientToken,
        ])->assertStatus(403);

        // Horizon gate requires active Super Admin User
        $this->assertTrue(Gate::forUser($activeSuper)->allows('viewHorizon'));
        $this->assertFalse(Gate::forUser($inactiveSuper)->allows('viewHorizon'));
        $this->assertFalse(Gate::forUser($editor)->allows('viewHorizon'));
        $this->assertFalse(Gate::forUser($clientUser)->allows('viewHorizon'));
    }

    public function test_livewire_admin_components_enforce_server_side_rbac(): void
    {
        $distViewerRole = Role::create([
            'name' => 'Dist Viewer',
            'type' => 'custom',
            'description' => 'Read-only distribution',
            'is_locked' => false,
        ]);
        RolePermission::create([
            'role_id' => $distViewerRole->id,
            'module' => 'distribution',
            'can_view' => true,
            'can_create' => false,
            'can_edit' => false,
            'can_publish' => false,
            'can_delete' => false,
        ]);
        $distViewer = User::factory()->create(['role_id' => $distViewerRole->id, 'status' => 'active']);

        Livewire::actingAs($distViewer)
            ->test(DeliverySettings::class)
            ->call('savePushSettings')
            ->assertForbidden();

        Livewire::actingAs($distViewer)
            ->test(DeliverySettings::class)
            ->call('saveCredentials')
            ->assertForbidden();

        Livewire::actingAs($distViewer)
            ->test(DeliverySettings::class)
            ->call('confirmRegenerateKey')
            ->assertForbidden();

        Livewire::actingAs($distViewer)
            ->test(DeliverySettings::class)
            ->call('saveApiSettings')
            ->assertForbidden();

        $cat = Category::factory()->create();
        $author = User::factory()->create(['status' => 'active']);
        $story = Story::factory()->create([
            'category_id' => $cat->id,
            'owner_id' => $author->id,
            'created_by' => $author->id,
            'language' => 'en',
        ]);

        Livewire::actingAs($distViewer)
            ->test(StoryView::class, ['publicId' => $story->public_id])
            ->call('compareVersions')
            ->assertForbidden();

        Livewire::actingAs($distViewer)
            ->test(StoryView::class, ['publicId' => $story->public_id])
            ->set('restoreTarget', 1)
            ->call('confirmRestore')
            ->assertForbidden();

        Livewire::actingAs($distViewer)
            ->test(NewsList::class, ['language' => 'en'])
            ->set('selectedId', $story->id)
            ->set('noteText', 'Unauthorized note')
            ->call('addNote')
            ->assertForbidden();

        Livewire::actingAs($distViewer)
            ->test(NewsList::class, ['language' => 'en'])
            ->call('export')
            ->assertForbidden();

        Livewire::actingAs($distViewer)
            ->test(ApPhotoManager::class)
            ->assertForbidden();
    }

    public function test_ssrf_guards_block_internal_hosts_and_metadata_endpoints(): void
    {
        config(['unb.features.ftp_delivery' => true]);
        $client = Client::factory()->create(['status' => 'active']);
        $adminPortalUser = ClientUser::factory()->create([
            'client_id' => $client->id,
            'status' => 'active',
            'can_manage_delivery' => true,
        ]);
        $token = $adminPortalUser->createToken('portal')->plainTextToken;

        foreach (['127.0.0.1', '169.254.169.254', 'localhost', '10.0.0.1', 'redis'] as $blockedHost) {
            $this->putJson('/api/v1/portal/ftp', [
                'host' => $blockedHost,
                'port' => 21,
                'username' => 'user',
                'password' => 'pass',
                'protocol' => 'ftp',
            ], ['Authorization' => 'Bearer '.$token])
                ->assertStatus(422);
        }

        $this->expectException(InvalidArgumentException::class);
        app(ClientService::class)->saveWebhookUrl($client, 'http://127.0.0.1/hook');
    }

    public function test_network_guard_rejects_loopback_and_link_local(): void
    {
        $this->expectException(InvalidArgumentException::class);
        NetworkGuard::assertSafeWebhookUrl('http://169.254.169.254/latest/meta-data/');
    }

    public function test_numeric_id_embargo_bypass_is_closed(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('media/embargoed.jpg', 'secret-bytes');

        $uploader = User::factory()->create(['status' => 'active']);
        $embargoed = MediaAsset::create([
            'public_id' => (string) Str::ulid(),
            'kind' => 'photo',
            'status' => 'library',
            'caption' => 'Caption',
            'credit_line' => 'UNB',
            'title' => 'Embargoed Asset',
            'mime' => 'image/jpeg',
            'size_bytes' => 12,
            'checksum' => hash('sha256', 'secret-bytes'),
            'storage_disk' => 'local',
            'original_path' => 'media/embargoed.jpg',
            'derivatives' => [],
            'uploaded_by' => $uploader->id,
            'embargo_until' => now()->addHour(),
        ]);

        $client = Client::factory()->create(['status' => 'active']);
        $pkg = Package::factory()->create([
            'entitlement_filter' => ['languages' => ['en'], 'category_ids' => null, 'media_kinds' => ['photo']],
        ]);
        ClientPackage::create([
            'client_id' => $client->id,
            'package_id' => $pkg->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
        ]);
        [, $rawKey] = app(ApiKeyService::class)->issue($client, 'media-key', ['media:read', 'feed:read']);

        // 1. Signed media.file route with numeric ID
        $signedNumeric = URL::temporarySignedRoute('media.file', now()->addMinutes(5), ['asset' => $embargoed->id]);
        $this->get($signedNumeric)->assertNotFound();

        // 2. Client presigned download with numeric ID
        $this->getJson("/api/v1/media/{$embargoed->id}/download", [
            'Authorization' => 'Bearer '.$rawKey,
        ])->assertNotFound();

        // 3. Batch ZIP export with numeric ID
        $this->postJson('/api/v1/media/export', [
            'asset_ids' => [$embargoed->id],
        ], [
            'Authorization' => 'Bearer '.$rawKey,
        ])->assertNotFound();
    }

    public function test_fail_closed_entitlements_private_cache_and_no_guest_portal_preview(): void
    {
        // Guest portal requests fail closed (401)
        $this->getJson('/api/v1/portal/feed')->assertStatus(401);

        $cat = Category::factory()->create();
        $author = User::factory()->create(['status' => 'active']);
        Story::factory()->create([
            'status' => 'published',
            'published_at' => now(),
            'category_id' => $cat->id,
            'owner_id' => $author->id,
            'created_by' => $author->id,
            'language' => 'en',
        ]);

        // Unsubscribed client receives empty feed & private cache header
        $unsub = Client::factory()->create(['status' => 'active']);
        [, $unsubKey] = app(ApiKeyService::class)->issue($unsub, 'unsub', ['feed:read', 'media:read']);

        $feedResp = $this->getJson('/api/v1/feed', ['Authorization' => 'Bearer '.$unsubKey]);
        $feedResp->assertOk();
        $this->assertSame([], $feedResp->json('data'));
        $cacheHeader = (string) $feedResp->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheHeader);
        $this->assertStringNotContainsString('public', $cacheHeader);

        $asset = MediaAsset::create([
            'public_id' => (string) Str::ulid(),
            'kind' => 'photo',
            'status' => 'library',
            'caption' => 'Caption',
            'credit_line' => 'UNB',
            'title' => 'Protected Asset',
            'mime' => 'image/jpeg',
            'size_bytes' => 100,
            'checksum' => hash('sha256', 'protected'),
            'storage_disk' => 's3',
            'original_path' => 'originals/protected.jpg',
            'derivatives' => [],
            'uploaded_by' => $author->id,
        ]);

        $this->getJson("/api/v1/media/{$asset->public_id}/download", [
            'Authorization' => 'Bearer '.$unsubKey,
        ])->assertStatus(403);

        $this->postJson('/api/v1/media/export', [
            'asset_ids' => [$asset->public_id],
        ], [
            'Authorization' => 'Bearer '.$unsubKey,
        ])->assertStatus(403);
    }

    public function test_html_sanitizer_story_published_and_client_onboard_hardening(): void
    {
        $dirty = '<a href="java&#x09;script:alert(1)">bad</a><a href="data:image/svg+xml;base64,PHN2Zz4=">svg</a><a href="https://unb.com.bd/story">ok</a>';
        $clean = HtmlSanitizer::clean($dirty);
        $this->assertStringNotContainsString('javascript:', strtolower($clean));
        $this->assertStringNotContainsString('data:image/svg', strtolower($clean));
        $this->assertStringContainsString('https://unb.com.bd/story', $clean);

        // StoryPublished builds scalar payload safely under Model::preventLazyLoading(true)
        $wasPrevented = Model::preventsLazyLoading();
        Model::preventLazyLoading(true);
        try {
            $cat = Category::factory()->create(['name_en' => 'National']);
            $author = User::factory()->create(['status' => 'active']);
            $story = Story::factory()->create([
                'category_id' => $cat->id,
                'owner_id' => $author->id,
                'created_by' => $author->id,
                'language' => 'en',
                'status' => 'published',
                'published_at' => now(),
            ]);
            // Fresh unloaded relations
            $freshStory = Story::findOrFail($story->id);
            $event = new StoryPublished($freshStory);
            $this->assertCount(1, $event->broadcastOn());
            $payload = $event->broadcastWith();
            $this->assertSame('National', $payload['category']);
            $this->assertSame($story->public_id, $payload['public_id']);
        } finally {
            Model::preventLazyLoading($wasPrevented);
        }

        // ClientService::onboardClient does not store plaintext API key in channel config or literal 'password'
        $pkg = Package::factory()->create(['name' => 'Basic Wire', 'status' => 'active']);
        $client = app(ClientService::class)->onboardClient(
            name: 'Dhaka Tribune Test',
            email: 'tech@dhakatribune.test',
            type: 'Newspaper',
            city: 'Dhaka',
            contact: 'Editor',
            packageName: $pkg->name,
            addons: [],
            channels: ['api'],
        );

        $apiChan = ClientChannel::where('client_id', $client->id)->where('type', 'api')->first();
        $this->assertNotNull($apiChan);
        $this->assertArrayNotHasKey('key', $apiChan->config ?? []);

        $portalUser = ClientUser::where('client_id', $client->id)->firstOrFail();
        $this->assertFalse(Hash::check('password', $portalUser->password));
    }

    public function test_additional_phase1_guards_and_token_revocation(): void
    {
        // NetworkGuard public vs non-public IP checks (including IPv4-mapped IPv6 and CGNAT)
        $this->assertTrue(NetworkGuard::isPublicIp('8.8.8.8'));
        $this->assertFalse(NetworkGuard::isPublicIp('100.64.0.1'));
        $this->assertFalse(NetworkGuard::isPublicIp('0.0.0.1'));
        $this->assertFalse(NetworkGuard::isPublicIp('::ffff:127.0.0.1'));
        NetworkGuard::assertSafeWebhookUrl('https://8.8.8.8/hook');

        // MediaAsset::whereIdentifiers matches both numeric ID and ULID cleanly
        $uploader = User::factory()->create(['status' => 'active']);
        $a1 = MediaAsset::create([
            'public_id' => (string) Str::ulid(),
            'kind' => 'photo',
            'status' => 'library',
            'title' => 'First',
            'caption' => 'C1',
            'credit_line' => 'UNB',
            'mime' => 'image/jpeg',
            'size_bytes' => 10,
            'checksum' => hash('sha256', 'a1'),
            'storage_disk' => 's3',
            'original_path' => 'originals/a1.jpg',
            'derivatives' => [],
            'uploaded_by' => $uploader->id,
        ]);
        $a2 = MediaAsset::create([
            'public_id' => (string) Str::ulid(),
            'kind' => 'photo',
            'status' => 'library',
            'title' => 'Second',
            'caption' => 'C2',
            'credit_line' => 'UNB',
            'mime' => 'image/jpeg',
            'size_bytes' => 10,
            'checksum' => hash('sha256', 'a2'),
            'storage_disk' => 's3',
            'original_path' => 'originals/a2.jpg',
            'derivatives' => [],
            'uploaded_by' => $uploader->id,
        ]);
        $foundIds = MediaAsset::whereIdentifiers([$a1->id, $a2->public_id])->pluck('id')->all();
        $this->assertCount(2, $foundIds);
        $this->assertEqualsCanonicalizing([$a1->id, $a2->id], $foundIds);

        // PortalProfileController::updatePassword revokes all other Sanctum tokens
        $client = Client::factory()->create(['status' => 'active']);
        $portalUser = ClientUser::factory()->create([
            'client_id' => $client->id,
            'status' => 'active',
            'password' => Hash::make('CurrentPass123!'),
        ]);
        $currentToken = $portalUser->createToken('current')->plainTextToken;
        $portalUser->createToken('other-session');
        $this->assertSame(2, $portalUser->tokens()->count());

        $this->patchJson('/api/v1/portal/password', [
            'current_password' => 'CurrentPass123!',
            'password' => 'UpdatedPass123!',
            'password_confirmation' => 'UpdatedPass123!',
        ], [
            'Authorization' => 'Bearer '.$currentToken,
        ])->assertOk();
        $this->assertSame(1, $portalUser->tokens()->count());

        // RolesManager::saveRole denies non-settings-edit staff
        $editorRole = Role::where('name', 'Editor')->firstOrFail();
        $editor = User::factory()->create(['role_id' => $editorRole->id, 'status' => 'active']);
        Livewire::actingAs($editor)
            ->test(RolesManager::class)
            ->call('saveRole')
            ->assertForbidden();
    }
}
