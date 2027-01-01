<?php

namespace Tests\Feature;

use App\Livewire\Admin\ClientsManager;
use App\Livewire\Admin\StoryView;
use App\Models\Story;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BrowserQaRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_add_news_wizard_renders_without_missing_package_code_exception(): void
    {
        $admin = User::where('email', 'admin@unbnews.org')->firstOrFail();

        $this->actingAs($admin)
            ->get('/admin/add-news')
            ->assertOk();
    }

    public function test_security_headers_allow_bunny_fonts_in_font_src(): void
    {
        $response = $this->get('/login')->assertOk();
        $csp = (string) $response->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("font-src 'self' data: https://fonts.gstatic.com https://fonts.bunny.net", $csp);
    }

    public function test_topnav_preferences_link_and_sidebar_field_apps_contrast(): void
    {
        $admin = User::where('email', 'admin@unbnews.org')->firstOrFail();

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertSee('href="'.route('admin.preferences').'"', false)
            ->assertSee('text-navy-text cursor-not-allowed', false);
    }

    public function test_clients_manager_has_no_mojibake_and_human_validation_labels(): void
    {
        $blade = file_get_contents(resource_path('views/livewire/admin/clients-manager.blade.php'));
        foreach (['Â·', 'â€', 'âœ', 'â†', 'âš', 'à§³', 'â‰¤'] as $sig) {
            $this->assertStringNotContainsString($sig, $blade, "Found mojibake sequence {$sig}");
        }

        $admin = User::where('email', 'admin@unbnews.org')->firstOrFail();
        Livewire::actingAs($admin)
            ->test(ClientsManager::class)
            ->call('openOnboard')
            ->set('wName', '')
            ->set('wEmail', '')
            ->call('wizNext')
            ->assertHasErrors(['wName', 'wEmail'])
            ->assertSee('organisation name')
            ->assertSee('contact email')
            ->assertDontSee('The w email field is required.');
    }

    public function test_story_view_posts_note_immediately_and_deduplicates_photo_prefix(): void
    {
        $admin = User::where('email', 'admin@unbnews.org')->firstOrFail();
        $story = Story::firstOrFail();

        Livewire::actingAs($admin)
            ->test(StoryView::class, ['publicId' => $story->public_id])
            ->set('newNote', 'Regression test immediate internal note')
            ->call('addNote')
            ->assertSee('Regression test immediate internal note');

        $response = $this->actingAs($admin)->get('/admin/story/'.$story->public_id)->assertOk();
        $response->assertDontSee('Photo: Photo:');
        $response->assertDontSee('← English news');
    }

    public function test_audit_notifications_titles_and_welcome_copy(): void
    {
        $admin = User::where('email', 'admin@unbnews.org')->firstOrFail();

        $this->actingAs($admin)
            ->get('/admin/audit')
            ->assertOk()
            ->assertSee('<title>Audit log — UNB Wire</title>', false);

        $this->actingAs($admin)
            ->get('/admin/notifications')
            ->assertOk()
            ->assertSee('<title>Notifications — UNB Wire</title>', false);

        $this->get('/')
            ->assertOk()
            ->assertDontSee('fan-out to FTP');
    }
}
