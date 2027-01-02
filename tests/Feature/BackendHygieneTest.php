<?php

namespace Tests\Feature;

use App\Livewire\Admin\AddNews;
use App\Livewire\Admin\ClientsManager;
use App\Models\Category;
use App\Models\Client;
use App\Models\Package;
use App\Models\Story;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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
}
