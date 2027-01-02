<?php

namespace Tests\Feature;

use App\Livewire\Admin\AddNews;
use App\Livewire\Admin\ClientsManager;
use App\Models\Category;
use App\Models\Client;
use App\Models\ClientUser;
use App\Models\MediaAsset;
use App\Models\Package;
use App\Models\Story;
use App\Models\User;
use App\Repositories\MediaRepository;
use App\Services\AiService;
use App\Services\PortalAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class BackendHygieneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_blade_views_contain_no_inline_database_queries(): void
    {
        $pattern = '/(::where\(|::whereIn\(|::find\(|::all\(|::orderBy\(|::query\(|::count\(|::first\(|::get\(|::pluck\(|DB::)/';
        $matches = [];

        foreach (File::allFiles(resource_path('views')) as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $lines = file($file->getRealPath(), FILE_IGNORE_NEW_LINES);
            foreach ($lines as $idx => $line) {
                if (preg_match($pattern, $line)) {
                    $matches[] = $file->getRelativePathname().':'.($idx + 1).': '.trim($line);
                }
            }
        }

        $this->assertSame([], $matches, "Inline database queries found in Blade views:\n".implode("\n", $matches));
    }

    public function test_admin_sidebar_queries_in_review_count_at_most_once_per_page(): void
    {
        $admin = User::where('email', 'admin@unbnews.org')->firstOrFail();
        $cat = Category::firstOrFail();

        Story::factory()->create([
            'language' => 'en',
            'category_id' => $cat->id,
            'owner_id' => $admin->id,
            'created_by' => $admin->id,
            'status' => 'in_review',
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertSee('Content pipeline');

        $countQueries = collect(DB::getQueryLog())->filter(function (array $entry): bool {
            $sql = strtolower($entry['query']);
            $bindings = array_map(fn ($b) => is_string($b) ? strtolower($b) : $b, $entry['bindings']);

            return str_contains($sql, 'stories')
                && str_contains($sql, 'count(')
                && in_array('in_review', $bindings, true);
        });

        DB::disableQueryLog();

        $this->assertSame(1, $countQueries->count(), 'Expected in_review count query to execute exactly once across desktop and mobile sidebars.');
    }

    public function test_add_news_renders_distribution_tiers_and_category_name_without_inline_queries(): void
    {
        $admin = User::where('email', 'admin@unbnews.org')->firstOrFail();
        $category = Category::whereNull('parent_id')->firstOrFail();
        $expectedTier = Package::whereIn('code', ['PREMIUM-BUNDLE', 'STANDARD-NEWS', 'BASIC-NEWS'])
            ->where('status', 'active')
            ->firstOrFail();

        Livewire::actingAs($admin)
            ->test(AddNews::class)
            ->set('categoryId', (string) $category->id)
            ->assertSee($expectedTier->name)
            ->assertSee($category->name_en);

        $aiDrawer = file_get_contents(resource_path('views/livewire/admin/partials/add-news-ai-drawer.blade.php'));
        $this->assertStringNotContainsString("{!! \\Illuminate\\Support\\Str::limit(strip_tags(\$aiPack['body'])", $aiDrawer);
    }

    public function test_clients_manager_pause_and_deactivate_modals_show_client_name(): void
    {
        $admin = User::where('email', 'admin@unbnews.org')->firstOrFail();
        $client = Client::where('status', 'active')->firstOrFail();

        Livewire::actingAs($admin)
            ->test(ClientsManager::class)
            ->set('pauseClientId', $client->id)
            ->set('showPauseModal', true)
            ->assertSee($client->name)
            ->set('deactClientId', $client->id)
            ->set('showDeactModal', true)
            ->assertSee($client->name);
    }

    public function test_admin_page_controller_routes_and_language_guards(): void
    {
        $admin = User::where('email', 'admin@unbnews.org')->firstOrFail();

        $this->actingAs($admin)->get('/admin/news/en')->assertOk();
        $this->actingAs($admin)->get('/admin/news/bn')->assertOk();
        $this->actingAs($admin)->get('/admin/service/en')->assertOk();
        $this->actingAs($admin)->get('/admin/news/fr')->assertNotFound();
        $this->actingAs($admin)->get('/admin/service/fr')->assertNotFound();

        $this->actingAs($admin)
            ->get('/admin/news/import-sample')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="UNB-wire-news-sample.docx"');
    }

    public function test_livewire_components_contain_no_direct_model_or_db_queries(): void
    {
        $pattern = '/(DB::|\b[A-Z][A-Za-z0-9_]*::(where|whereIn|find|findOrFail|create|query|all|orderBy)\()/';
        $matches = [];

        foreach (File::allFiles(app_path('Livewire')) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $lines = file($file->getRealPath(), FILE_IGNORE_NEW_LINES);
            foreach ($lines as $idx => $line) {
                if (preg_match($pattern, $line)) {
                    $matches[] = $file->getRelativePathname().':'.($idx + 1).': '.trim($line);
                }
            }
        }

        $this->assertSame([], $matches, "Direct model/DB queries found in Livewire components:\n".implode("\n", $matches));
    }

    public function test_ai_service_monthly_usage_summary_and_ap_media_repository_search(): void
    {
        $summary = app(AiService::class)->monthlyUsageSummary(500000);
        $this->assertArrayHasKey('totalTokens', $summary);
        $this->assertArrayHasKey('tokensEn', $summary);
        $this->assertArrayHasKey('tokensBn', $summary);
        $this->assertArrayHasKey('tokensPhotos', $summary);
        $this->assertArrayHasKey('callsEn', $summary);
        $this->assertArrayHasKey('callsBn', $summary);
        $this->assertArrayHasKey('callsPhotos', $summary);
        $this->assertArrayHasKey('costEst', $summary);
        $this->assertArrayHasKey('usagePercent', $summary);

        $uploader = User::where('email', 'admin@unbnews.org')->firstOrFail();
        $marker = 'APPhase1Marker'.Str::random(6);
        MediaAsset::create([
            'public_id' => (string) Str::ulid(),
            'uploaded_by' => $uploader->id,
            'source' => 'ap',
            'kind' => 'photo',
            'status' => 'library',
            'storage_disk' => 'local',
            'original_path' => 'ap/'.$marker.'.jpg',
            'mime' => 'image/jpeg',
            'size_bytes' => 1234,
            'checksum' => hash('sha256', $marker),
            'title' => $marker,
            'caption' => 'Dhaka '.$marker,
            'credit_line' => 'AP Photo',
            'event_label' => 'world',
            'location_city' => 'Dhaka',
            'location_country' => 'Bangladesh',
        ]);

        $repo = app(MediaRepository::class);
        $this->assertNotNull($repo->latestApSyncAt());
        $this->assertGreaterThanOrEqual(1, $repo->apCountOnDate(now()->toDateString()));
        $this->assertGreaterThanOrEqual(1, $repo->totalApCount());

        $found = $repo->searchApAssets('world', 'all', '', $marker, 10);
        $this->assertSame(1, $found['filteredTotal']);
        $this->assertCount(1, $found['assets']);
    }

    public function test_portal_auth_and_profile_form_requests_validate_invalid_payloads(): void
    {
        Mail::fake();

        $this->postJson('/api/v1/portal/login', ['email' => 'not-an-email', 'password' => 'short'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'password']);

        $this->postJson('/api/v1/portal/forgot-password', ['email' => 'bad'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $this->postJson('/api/v1/portal/reset-password', ['email' => 'bad', 'password' => 'short'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['token', 'email', 'password']);

        $clientUser = ClientUser::with('client')
            ->where('status', 'active')
            ->whereHas('client', fn ($q) => $q->where('status', 'active'))
            ->firstOrFail();

        $result = app(PortalAuthService::class)->attemptLogin($clientUser->email, 'password');
        $this->assertTrue($result['ok']);
        $this->assertArrayHasKey('token', $result['payload']);
        $this->assertSame($clientUser->email, $result['payload']['client_user']['email']);
    }
}
