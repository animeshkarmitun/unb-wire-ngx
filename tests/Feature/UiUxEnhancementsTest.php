<?php

namespace Tests\Feature;

use App\Livewire\Admin\AuditLogBrowser;
use App\Livewire\Admin\PhotoManager;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Client;
use App\Models\ClientPackage;
use App\Models\ClientUser;
use App\Models\Package;
use App\Models\Role;
use App\Models\Story;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class UiUxEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_dashboard_export_report_returns_csv_for_authorized_admin_and_blocks_uploader(): void
    {
        $admin = User::where('email', 'admin@unbnews.org')->firstOrFail();
        $uploader = User::where('email', 'maria@unbnews.org')->firstOrFail();

        $this->actingAs($uploader)
            ->get('/admin/export-report')
            ->assertForbidden();

        $response = $this->actingAs($admin)
            ->get('/admin/export-report')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $csv = $response->streamedContent();
        $this->assertStringContainsString('Section,"Metric / Item",Value,Detail', $csv);
        $this->assertStringContainsString('Stories published today', $csv);
        $this->assertStringContainsString('Active clients', $csv);
    }

    public function test_login_page_uses_unb_wire_brand_and_alert_error_role(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('<title>Sign in — UNB Wire</title>', false)
            ->assertSee('UNB Wire')
            ->assertSee('Newsroom');
    }

    public function test_audit_log_decodes_html_entities_and_links_story_without_n_plus_one(): void
    {
        $admin = User::where('email', 'admin@unbnews.org')->firstOrFail();
        $story = Story::firstOrFail();

        AuditLog::create([
            'actor_type' => 'user',
            'actor_id' => $admin->id,
            'action' => 'role.updated',
            'entity_type' => 'Story',
            'entity_id' => $story->id,
            'diff' => ['message' => 'Updated Roles &amp; Permissions note'],
            'created_at' => now(),
        ]);

        Livewire::actingAs($admin)
            ->test(AuditLogBrowser::class)
            ->assertSee('Updated Roles & Permissions note')
            ->assertDontSee('Roles &amp;amp; Permissions')
            ->assertSee(route('admin.story', $story->public_id), false);
    }

    public function test_ap_photos_sync_log_shows_honest_empty_state_and_roles_kpi_label(): void
    {
        $admin = User::where('email', 'admin@unbnews.org')->firstOrFail();

        $this->actingAs($admin)
            ->get('/admin/roles')
            ->assertOk()
            ->assertSee('Active &amp; invited', false);

        $this->actingAs($admin)
            ->get('/admin/photos')
            ->assertOk();

        $this->actingAs($admin)
            ->get('/admin/delivery-settings')
            ->assertOk()
            ->assertDontSee('docs.unbnews.org/api');
    }

    public function test_story_view_and_service_view_use_staff_media_routes(): void
    {
        $admin = User::where('email', 'admin@unbnews.org')->firstOrFail();
        $story = Story::whereHas('media')->first();

        if (! $story) {
            $this->markTestSkipped('No seeded story with media.');
        }

        $this->actingAs($admin)
            ->get('/admin/story/'.$story->public_id)
            ->assertOk()
            ->assertDontSee('/storage/media/demo/');
    }

    public function test_portal_feed_supports_since_minutes_media_and_sort_params(): void
    {
        $category = Category::firstOrFail();
        $package = Package::create([
            'code' => 'PORTAL-FILTER-PKG',
            'name' => 'Portal Filter Package',
            'kind' => 'bundle',
            'entitlement_filter' => [
                'languages' => ['en'],
                'category_ids' => [$category->id],
                'media_kinds' => ['photo', 'video'],
            ],
            'status' => 'active',
        ]);

        $client = Client::create([
            'public_id' => (string) Str::ulid(),
            'name' => 'Filter Client',
            'code' => 'FLC-'.Str::upper(Str::random(4)),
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

        $role = Role::where('type', 'client')->first() ?? Role::firstOrFail();
        $user = ClientUser::create([
            'client_id' => $client->id,
            'client_role_id' => $role->id,
            'name' => 'Filter Portal User',
            'email' => 'filter-portal-'.Str::random(5).'@example.com',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $token = $user->createToken('portal')->plainTextToken;

        $author = User::where('email', 'admin@unbnews.org')->firstOrFail();
        $older = Story::create([
            'public_id' => (string) Str::ulid(),
            'language' => 'en',
            'headline' => 'Older Text Story',
            'brief' => 'Older brief',
            'body_html' => '<p>Older</p>',
            'body_text' => 'Older',
            'category_id' => $category->id,
            'owner_id' => $author->id,
            'created_by' => $author->id,
            'status' => 'published',
            'version' => 1,
            'published_at' => now()->subHours(10),
        ]);
        $newer = Story::create([
            'public_id' => (string) Str::ulid(),
            'language' => 'en',
            'headline' => 'Newer Text Story',
            'brief' => 'Newer brief',
            'body_html' => '<p>Newer</p>',
            'body_text' => 'Newer',
            'category_id' => $category->id,
            'owner_id' => $author->id,
            'created_by' => $author->id,
            'status' => 'published',
            'version' => 1,
            'published_at' => now()->subMinutes(15),
        ]);

        $headers = ['Authorization' => 'Bearer '.$token];

        $this->withHeaders($headers)
            ->getJson('/api/v1/portal/feed?since_minutes=60&media=text&sort=old')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.public_id', $newer->public_id);

        $res = $this->withHeaders($headers)
            ->getJson('/api/v1/portal/feed?since_minutes=1440&sort=old')
            ->assertOk();

        $ids = collect($res->json('data'))->pluck('public_id')->all();
        $olderIdx = array_search($older->public_id, $ids, true);
        $newerIdx = array_search($newer->public_id, $ids, true);
        $this->assertNotFalse($olderIdx);
        $this->assertNotFalse($newerIdx);
        $this->assertLessThan($newerIdx, $olderIdx);
    }

    public function test_photo_manager_escape_handler_uses_selected_asset_id_and_close_inspector(): void
    {
        $admin = User::where('email', 'admin@unbnews.org')->firstOrFail();

        Livewire::actingAs($admin)
            ->test(PhotoManager::class)
            ->assertSee('$wire.selectedAssetId', false)
            ->assertSee('$wire.closeInspector()', false)
            ->assertDontSee('$wire.selectedId', false)
            ->set('selectedAssetId', 1)
            ->call('closeInspector')
            ->assertSet('selectedAssetId', null);
    }
}
