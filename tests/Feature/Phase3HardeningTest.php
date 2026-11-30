<?php

namespace Tests\Feature;

use App\Jobs\ProcessIndexOutbox;
use App\Models\Category;
use App\Models\Client;
use App\Models\ClientPackage;
use App\Models\MediaAsset;
use App\Models\Package;
use App\Models\Story;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\ApiKeyService;
use App\Services\DocxImportService;
use App\Services\DuplicateDetectionService;
use App\Services\Media\IntakeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class Phase3HardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_bangla_utf8_levenshtein_scores_multi_byte_headlines_accurately(): void
    {
        $cat = Category::factory()->create();
        $author = User::factory()->create();

        // Short Bangla headline differing by a single 3-char word (byte levenshtein would score 0.59)
        Story::factory()->create([
            'status' => 'published',
            'language' => 'bn',
            'category_id' => $cat->id,
            'owner_id' => $author->id,
            'created_by' => $author->id,
            'published_at' => now()->subMinute(),
            'headline' => 'ঢাকায় আজ মেট্রোরেল বন্ধ',
            'body_text' => 'বিস্তারিত সংবাদ',
        ]);

        $matches = app(DuplicateDetectionService::class)->matches(
            'ঢাকায় আজ মেট্রোরেল চালু',
            'অন্য সংবাদ',
            'bn'
        );

        $this->assertNotEmpty($matches);
        $this->assertGreaterThan(0.80, $matches[0]['title_score']);
    }

    public function test_intake_service_rejects_spoofed_html_php_and_svg_payloads(): void
    {
        Storage::fake('local');
        $uploader = User::factory()->create();

        foreach ([
            ['spoof.jpg', '<!DOCTYPE html><html><script>alert(1)</script></html>'],
            ['shell.png', '<?php echo "not-an-image"; ?>'],
            ['xss.webp', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>'],
        ] as [$filename, $payload]) {
            $sessionId = (string) Str::uuid();
            UploadSession::create([
                'id' => $sessionId,
                'user_id' => $uploader->id,
                'kind' => 'photo',
                'filename' => $filename,
                'size_bytes' => strlen($payload),
                'offset_bytes' => strlen($payload),
                'status' => 'completed',
                'expires_at' => now()->addHour(),
            ]);
            Storage::disk('local')->put("uploads/{$sessionId}", $payload);

            try {
                app(IntakeService::class)->ingest($sessionId);
                $this->fail("Expected InvalidArgumentException for {$filename}");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('disallowed', strtolower($e->getMessage()));
            }
        }
    }

    public function test_docx_import_rejects_xxe_doctype_before_xml_parse(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'xxe_').'.docx';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>&xxe;</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();

        try {
            app(DocxImportService::class)->extract($tmp);
            $this->fail('Expected RuntimeException for XXE doctype');
        } catch (RuntimeException $e) {
            $this->assertSame('not_docx', $e->getMessage());
        } finally {
            @unlink($tmp);
        }
    }

    public function test_portal_media_payloads_omit_numeric_ids_and_api_enforces_scopes_and_headers(): void
    {
        $pkg = Package::factory()->create([
            'status' => 'active',
            'entitlement_filter' => ['languages' => ['en'], 'media_kinds' => ['photo']],
        ]);
        $client = Client::factory()->create(['status' => 'active']);
        ClientPackage::create([
            'client_id' => $client->id,
            'package_id' => $pkg->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
        ]);

        [, $mediaOnlyKey] = app(ApiKeyService::class)->issue($client, 'media-only', ['media:read']);
        [, $feedKey] = app(ApiKeyService::class)->issue($client, 'feed-key', ['feed:read']);

        $cat = Category::factory()->create();
        $author = User::factory()->create();
        $story = Story::factory()->create([
            'status' => 'published',
            'language' => 'en',
            'category_id' => $cat->id,
            'owner_id' => $author->id,
            'created_by' => $author->id,
            'published_at' => now(),
        ]);
        $asset = MediaAsset::factory()->create(['kind' => 'photo', 'status' => 'library', 'uploaded_by' => $author->id]);
        $story->media()->attach($asset->id, ['role' => 'featured']);

        // API key lacking feed:read is 403 across portal feed/story/search-token/download
        $this->getJson('/api/v1/portal/feed', ['Authorization' => 'Bearer '.$mediaOnlyKey])->assertStatus(403);
        $this->getJson("/api/v1/portal/story/{$story->public_id}", ['Authorization' => 'Bearer '.$mediaOnlyKey])->assertStatus(403);
        $this->postJson('/api/v1/portal/search-token', [], ['Authorization' => 'Bearer '.$mediaOnlyKey])->assertStatus(403);
        $this->getJson("/api/v1/story/{$story->public_id}/download", ['Authorization' => 'Bearer '.$mediaOnlyKey])->assertStatus(403);

        // Authorized feed:read succeeds, omits numeric media id, and carries API security headers
        $feedResp = $this->getJson('/api/v1/portal/feed', ['Authorization' => 'Bearer '.$feedKey])->assertOk();
        $this->assertSame('nosniff', $feedResp->headers->get('X-Content-Type-Options'));
        $this->assertSame('DENY', $feedResp->headers->get('X-Frame-Options'));
        $mediaItem = $feedResp->json('data.0.media.0');
        $this->assertArrayHasKey('public_id', $mediaItem);
        $this->assertArrayNotHasKey('id', $mediaItem);
    }

    public function test_malformed_since_cursor_returns_422_and_lag_seconds_handles_invalid_date(): void
    {
        $pkg = Package::factory()->create(['status' => 'active', 'entitlement_filter' => ['languages' => ['en']]]);
        $client = Client::factory()->create(['status' => 'active']);
        ClientPackage::create([
            'client_id' => $client->id,
            'package_id' => $pkg->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
        ]);
        [, $rawKey] = app(ApiKeyService::class)->issue($client, 'feed-cursor', ['feed:read']);

        $this->getJson('/api/v1/feed?since='.urlencode('!!!not-valid-cursor!!!'), [
            'Authorization' => 'Bearer '.$rawKey,
        ])->assertStatus(422);

        DB::table('index_outbox')->insert([
            'index_name' => 'main',
            'op' => 'upsert',
            'document_id' => 'LAG-TEST-1',
            'status' => 'pending',
            'attempts' => 0,
            'created_at' => now()->subSeconds(12),
        ]);
        $this->assertGreaterThanOrEqual(10, ProcessIndexOutbox::lagSeconds());
        $this->assertNull(ProcessIndexOutbox::lagFromOldestTimestamp('not-a-timestamp'));
    }
}
