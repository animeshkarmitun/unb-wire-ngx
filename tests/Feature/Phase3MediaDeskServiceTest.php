<?php

namespace Tests\Feature;

use App\Jobs\GenerateDerivatives;
use App\Models\Client;
use App\Models\Download;
use App\Models\MediaAsset;
use App\Models\MediaBatch;
use App\Models\Package;
use App\Models\User;
use App\Repositories\MediaRepository;
use App\Services\Media\MediaDeskService;
use App\Services\Media\MediaUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Phase3MediaDeskServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_media_upload_service_stores_wizard_and_field_uploads(): void
    {
        Storage::fake('local');
        Queue::fake();

        $user = User::factory()->create(['status' => 'active']);
        $uploads = app(MediaUploadService::class);

        $file1 = UploadedFile::fake()->image('dhaka-rally.jpg', 800, 600);
        $wizardAsset = $uploads->storeWizardAsset($file1, keepOriginalFormat: false, uploadedBy: $user->id);
        $this->assertSame('library', $wizardAsset->status);
        $this->assertSame('image/webp', $wizardAsset->mime);
        Queue::assertPushed(GenerateDerivatives::class);

        $file2 = UploadedFile::fake()->image('port-cargo.jpg', 640, 480);
        $result = $uploads->storeFieldUploads([$file2], $user->id);
        $this->assertSame(1, $result['count']);
        $this->assertDatabaseHas('media_assets', [
            'title' => 'Port Cargo',
            'status' => 'field',
            'uploaded_by' => $user->id,
        ]);
    }

    public function test_media_desk_service_approves_rejects_and_queries_usage(): void
    {
        $reviewer = User::factory()->create(['status' => 'active']);
        $photographer = User::factory()->create(['status' => 'active', 'name' => 'Rahim']);
        Package::factory()->create(['code' => 'STANDARD-NEWS', 'status' => 'active']);

        $batch = MediaBatch::create([
            'uploader_id' => $photographer->id,
            'event_label' => 'Metro Rail',
            'status' => 'pending',
        ]);
        $asset1 = MediaAsset::factory()->create([
            'batch_id' => $batch->id,
            'status' => 'field',
            'credit_line' => 'Photo: Rahim / UNB',
            'uploaded_by' => $photographer->id,
        ]);
        $asset2 = MediaAsset::factory()->create([
            'batch_id' => $batch->id,
            'status' => 'field',
            'uploaded_by' => $photographer->id,
        ]);

        $desk = app(MediaDeskService::class);
        $approved = $desk->approveAsset($asset1->id, $reviewer->id);
        $this->assertNotNull($approved);
        $this->assertSame('library', $approved->status);

        $batchResult = $desk->approveBatch($batch->id, $reviewer->id);
        $this->assertSame(2, $batchResult['count']);
        $this->assertSame('reviewed', $batch->fresh()->status);

        $desk->rejectOrReedit('reject_photo', null, $asset2->id, 'Blurry frame', 'Please reshoot', $reviewer->id);
        $this->assertSame('rejected', $asset2->fresh()->status);
        $this->assertDatabaseHas('media_reviews', [
            'asset_id' => $asset2->id,
            'action' => 'reject',
        ]);

        $client = Client::factory()->create(['name' => 'The Daily Star', 'status' => 'active']);
        Download::create(['client_id' => $client->id, 'item_type' => 'media', 'item_id' => $asset1->id]);
        $usage = app(MediaRepository::class)->clientUsageForAsset($asset1->id);
        $this->assertSame([['The Daily Star', 1]], $usage);
    }
}
