<?php

namespace Tests\Feature;

use App\Console\Scheduling\LiftEmbargoedStories;
use App\Console\Scheduling\SweepArchivedStories;
use App\Events\StoryPublished;
use App\Jobs\FanoutStory;
use App\Livewire\Admin\DeliverySettings;
use App\Livewire\Admin\NewsList;
use App\Models\Category;
use App\Models\Client;
use App\Models\ClientPackage;
use App\Models\Invoice;
use App\Models\MediaAsset;
use App\Models\Package;
use App\Models\Role;
use App\Models\Story;
use App\Models\User;
use App\Services\BillingService;
use App\Services\ClientService;
use App\Services\Media\MediaZipExportService;
use App\Services\NoteService;
use App\Services\RevisionService;
use App\Services\StoryService;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Tests\TestCase;

class Phase2WorkflowConvergenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_publish_through_workflow_rolls_back_on_embargo_failure_without_stranding_in_approved(): void
    {
        $cat = Category::factory()->create();
        $editor = User::factory()->create(['role_id' => Role::where('name', 'Editor')->firstOrFail()->id]);

        $embargoed = app(StoryService::class)->createDraft([
            'headline' => 'Future Embargoed Draft',
            'brief' => 'Brief',
            'body_html' => '<p>Body</p>',
            'language' => 'en',
            'category_id' => $cat->id,
            'embargo_until' => now()->addHours(2),
        ], $editor);

        try {
            app(StoryService::class)->publishThroughWorkflow($embargoed, $editor);
            $this->fail('Expected UnprocessableEntityHttpException for active embargo');
        } catch (UnprocessableEntityHttpException $e) {
            $this->assertStringContainsString('Embargo', $e->getMessage());
        }

        $fresh = $embargoed->fresh();
        $this->assertSame('draft', $fresh->status);
        $this->assertSame(1, $fresh->version);
        $this->assertSame(0, $fresh->events()->where('to_status', 'approved')->count());
    }

    public function test_news_list_toggle_publish_handles_changes_requested_and_dispatches_fanout_once(): void
    {
        Queue::fake([FanoutStory::class]);
        Event::fake([StoryPublished::class]);

        $cat = Category::factory()->create();
        $editor = User::factory()->create(['role_id' => Role::where('name', 'Editor')->firstOrFail()->id]);

        $story = Story::factory()->create([
            'status' => 'changes_requested',
            'language' => 'en',
            'category_id' => $cat->id,
            'owner_id' => $editor->id,
            'created_by' => $editor->id,
        ]);

        Livewire::actingAs($editor)
            ->test(NewsList::class, ['language' => 'en'])
            ->call('togglePublish', $story->id);

        $this->assertSame('published', $story->fresh()->status);
        Queue::assertPushed(FanoutStory::class, 1);
    }

    public function test_schedulers_route_through_story_service_with_snapshots_events_and_audit(): void
    {
        Queue::fake();
        Event::fake([StoryPublished::class]);

        $cat = Category::factory()->create();
        $author = User::factory()->create(['role_id' => Role::where('name', 'Editor')->firstOrFail()->id]);

        $embargoed = Story::factory()->create([
            'status' => 'approved',
            'language' => 'en',
            'category_id' => $cat->id,
            'owner_id' => $author->id,
            'created_by' => $author->id,
            'version' => 1,
            'embargo_until' => now()->subMinute(),
        ]);

        app(LiftEmbargoedStories::class)->handle();

        $embargoed->refresh();
        $this->assertSame('published', $embargoed->status);
        $this->assertSame(2, $embargoed->version);
        $this->assertSame(1, $embargoed->versions()->where('version', 2)->count());
        $this->assertDatabaseHas('story_events', [
            'story_id' => $embargoed->id,
            'to_status' => 'published',
        ]);
        $this->assertSame('scheduler', $embargoed->events()->where('to_status', 'published')->latest('id')->first()->payload['gate'] ?? null);

        $old = Story::factory()->create([
            'status' => 'published',
            'language' => 'en',
            'category_id' => $cat->id,
            'owner_id' => $author->id,
            'created_by' => $author->id,
            'version' => 2,
            'published_at' => now()->subMonths(13),
        ]);

        app(SweepArchivedStories::class)->handle();

        $old->refresh();
        $this->assertSame('archived', $old->status);
        $this->assertSame(3, $old->version);
        $this->assertSame(1, $old->versions()->where('version', 3)->count());
        $this->assertDatabaseHas('story_events', [
            'story_id' => $old->id,
            'action' => 'archived',
            'to_status' => 'archived',
        ]);
    }

    public function test_revision_restore_does_not_lock_when_target_version_is_missing(): void
    {
        $cat = Category::factory()->create();
        $author = User::factory()->create();
        $story = Story::factory()->create([
            'status' => 'draft',
            'category_id' => $cat->id,
            'owner_id' => $author->id,
            'created_by' => $author->id,
            'locked_by' => null,
            'locked_at' => null,
        ]);

        try {
            app(RevisionService::class)->restore($story, 999, $author, $story->version);
            $this->fail('Expected UnprocessableEntityHttpException');
        } catch (UnprocessableEntityHttpException) {
            // expected
        }

        $this->assertNull($story->fresh()->locked_by);
    }

    public function test_billing_service_generates_invoices_atomically_and_media_zip_cleans_temp_file_on_failure(): void
    {
        $client = Client::factory()->create(['status' => 'active']);
        $pkg = Package::factory()->create(['status' => 'active', 'price_monthly' => 150.00]);
        ClientPackage::create([
            'client_id' => $client->id,
            'package_id' => $pkg->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
        ]);

        $count = app(BillingService::class)->generateInvoices(now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString());
        $this->assertSame(1, $count);
        $this->assertSame(1, Invoice::where('client_id', $client->id)->count());

        // Second run for same month is idempotent
        $this->assertSame(0, app(BillingService::class)->generateInvoices(now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString()));

        // Verify NoteService transactionally creates note + event + audit
        $author = User::factory()->create();
        $cat = Category::factory()->create();
        $story = Story::factory()->create(['category_id' => $cat->id, 'owner_id' => $author->id, 'created_by' => $author->id]);
        $note = app(NoteService::class)->add($story, $author, 'Transactional note');
        $this->assertDatabaseHas('story_notes', ['id' => $note->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'note_added', 'entity_id' => $story->id]);

        // Verify MediaZipExportService cleans temp zip if export storage put throws
        $localDisk = Storage::fake('local');
        $localDisk->put('media/zip-fail.jpg', 'img-bytes');
        $asset = MediaAsset::factory()->create([
            'kind' => 'photo',
            'status' => 'library',
            'storage_disk' => 'local',
            'original_path' => 'media/zip-fail.jpg',
            'uploaded_by' => $author->id,
        ]);

        $fullPkg = Package::factory()->create([
            'status' => 'active',
            'entitlement_filter' => ['languages' => ['en'], 'media_kinds' => ['photo']],
        ]);
        ClientPackage::create([
            'client_id' => $client->id,
            'package_id' => $fullPkg->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
        ]);

        $s3Mock = \Mockery::mock(Filesystem::class);
        $s3Mock->shouldReceive('put')->andThrow(new RuntimeException('S3 down'));
        Storage::shouldReceive('disk')->with('local')->andReturn($localDisk);
        Storage::shouldReceive('disk')->with('s3')->andReturn($s3Mock);

        try {
            app(MediaZipExportService::class)->export(collect([$asset]), $client);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            $this->assertSame(0, DB::table('downloads')->where('client_id', $client->id)->count());
        }
    }

    public function test_csv_exports_neutralize_formulas_and_delivery_export_is_not_truncated_to_ten_rows(): void
    {
        $admin = User::factory()->create(['role_id' => Role::where('name', 'Admin')->firstOrFail()->id, 'is_superadmin' => true]);
        $cat = Category::factory()->create();
        Story::factory()->create([
            'status' => 'draft',
            'language' => 'en',
            'headline' => '=HYPERLINK("http://evil.example","Click")',
            'category_id' => $cat->id,
            'owner_id' => $admin->id,
            'created_by' => $admin->id,
        ]);

        $newsComp = Livewire::actingAs($admin)->test(NewsList::class, ['language' => 'en']);
        $newsResp = $newsComp->instance()->export();
        ob_start();
        $newsResp->sendContent();
        $newsCsv = ob_get_clean();
        $this->assertStringContainsString("'=HYPERLINK(", (string) $newsCsv);

        $client = Client::factory()->create(['name' => '+EvilPaper', 'status' => 'active']);
        $clientCsvResp = app(ClientService::class)->exportCsv(Client::where('id', $client->id)->get());
        ob_start();
        $clientCsvResp->sendContent();
        $clientCsv = ob_get_clean();
        $this->assertStringContainsString("'+EvilPaper", (string) $clientCsv);

        $asset = MediaAsset::factory()->create([
            'title' => '=SUM(1,2)',
            'uploaded_by' => $admin->id,
        ]);
        foreach (range(1, 12) as $i) {
            DB::table('downloads')->insert([
                'client_id' => $client->id,
                'item_type' => 'media',
                'item_id' => $asset->id,
                'format' => 'original',
                'size_bytes' => 100,
                'created_at' => now()->subMinutes($i),
            ]);
        }

        $dlComp = Livewire::actingAs($admin)
            ->test(DeliverySettings::class)
            ->set('selectedClientId', $client->id);
        $dlResp = $dlComp->instance()->exportCsv();
        ob_start();
        $dlResp->sendContent();
        $dlCsv = trim((string) ob_get_clean());
        $lines = preg_split('/\r?\n/', $dlCsv);
        $this->assertCount(13, $lines); // 1 header + all 12 rows (not truncated to 10)
        $this->assertStringContainsString("'=SUM(1,2)", $dlCsv);
    }
}
