<?php

namespace Tests\Feature;

use App\Livewire\Admin\AddNews;
use App\Models\AiGeneration;
use App\Models\Category;
use App\Models\Role;
use App\Models\Story;
use App\Models\User;
use App\Services\AiService;
use App\Services\DocxImportService;
use App\Services\StoryService;
use Database\Seeders\CategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase3AddNewsServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    private Category $cat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CategorySeeder::class);
        $this->seed(SettingSeeder::class);
        $this->editor = User::factory()->create([
            'role_id' => Role::where('name', 'Editor')->first()->id,
            'status' => 'active',
        ]);
        $this->cat = Category::first();
    }

    public function test_docx_import_maps_assignment_to_story_payload(): void
    {
        $docImport = [
            'blocks' => [
                ['text' => 'Flood Relief Arrives in Sylhet'],
                ['text' => 'Emergency supplies reach shelters'],
                ['text' => 'By Karim Ahmed'],
                ['text' => 'Boats delivered grain across affected districts.'],
            ],
            'dateline_city' => 'Sylhet',
        ];
        $assignment = [
            0 => 'headline',
            1 => 'sub_head',
            2 => 'byline',
            3 => 'body',
        ];

        $payload = app(DocxImportService::class)->mapAssignmentToStoryPayload($docImport, $assignment, '');

        $this->assertSame('Flood Relief Arrives in Sylhet', $payload['headline']);
        $this->assertSame('Emergency supplies reach shelters', $payload['sub_head']);
        $this->assertSame('Karim Ahmed', $payload['author']);
        $this->assertSame('Sylhet', $payload['dateline_city']);
        $this->assertStringContainsString('<p>Boats delivered grain', $payload['body_html']);
        $this->assertNotEmpty($payload['brief']);
    }

    public function test_ai_service_loads_en_tag_suggestions_and_records_applied_event(): void
    {
        $story = Story::factory()->create(['category_id' => $this->cat->id]);
        AiGeneration::create([
            'story_id' => $story->id,
            'user_id' => $this->editor->id,
            'kind' => 'en_tags',
            'prompt_version' => 'v1',
            'model' => 'stub',
            'input_hash' => hash('sha256', 'test'),
            'pack' => ['tags' => ['dhaka', '', 'metro']],
            'tokens_in' => 1,
            'tokens_out' => 1,
            'cost_micros' => 0,
            'created_at' => now(),
        ]);

        $ai = app(AiService::class);
        $this->assertSame(['dhaka', 'metro'], $ai->suggestionsForStory($story->id));

        $ai->recordAppliedEvent($story, 'headline', $this->editor->id);
        $this->assertDatabaseHas('story_events', [
            'story_id' => $story->id,
            'action' => 'ai_applied',
            'actor_id' => $this->editor->id,
        ]);
    }

    public function test_story_service_save_wizard_draft_and_publish_with_duplicate_guard(): void
    {
        $this->actingAs($this->editor);
        $svc = app(StoryService::class);

        $existing = Story::factory()->create([
            'headline' => 'Central bank lifts key policy rate in Dhaka Tuesday',
            'body_text' => 'Bangladesh Bank raised the repo rate by 50 basis points in Dhaka.',
            'language' => 'en',
            'status' => 'published',
            'category_id' => $this->cat->id,
            'published_at' => now()->subHour(),
        ]);

        $saved = $svc->saveWizardDraft(null, [
            'language' => 'en',
            'headline' => 'Central bank lifts key policy rate in Dhaka Tuesday',
            'sub_head' => '',
            'brief' => 'Policy rate hike announced Tuesday.',
            'body_html' => '<p>Bangladesh Bank raised the repo rate.</p><img data-media-id="999" src="/x.jpg">',
            'category_id' => (string) $this->cat->id,
            'sub_category_id' => '',
            'dateline_city' => 'Dhaka',
            'dateline_at' => now()->setTimezone('Asia/Dhaka')->format('Y-m-d\TH:i'),
            'is_breaking' => false,
            'priority' => 'routine',
            'embargo_until' => '',
            'ai_touched' => [],
            'featured_media_id' => null,
            'featured_caption' => '',
            'attached_media' => [],
            'tags' => ['economy', 'dhaka'],
        ], $this->editor);

        $this->assertStringNotContainsString('data-media-id="999"', $saved['clean_html']);
        $this->assertDatabaseHas('stories', ['id' => $saved['story']->id]);
        $this->assertNotSame($existing->id, $saved['story']->id);

        $blocked = $svc->publishWithDuplicateGuard($saved['story'], $this->editor, null, '');
        $this->assertTrue($blocked['blocked']);

        $published = $svc->publishWithDuplicateGuard($saved['story'], $this->editor, null, 'Updated official circular details');
        $this->assertFalse($published['blocked']);
        $this->assertSame('published', $published['story']->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'publish.duplicate_override', 'entity_id' => $saved['story']->id]);
        $this->assertTrue(property_exists(AddNews::class, 'version'));
    }
}
