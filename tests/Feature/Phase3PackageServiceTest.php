<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientPackage;
use App\Models\Package;
use App\Services\PackageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase3PackageServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_package_service_crud_duplicate_archive_and_delete_guard(): void
    {
        $svc = app(PackageService::class);

        $pkg = $svc->savePackage(null, [
            'name' => 'Pro Wire Bundle',
            'price' => 45000,
            'desc' => 'Full wire',
            'grad' => 'g2',
            'wire' => 'Full wire — all categories',
            'stories_quota' => 1500,
            'media_quota' => 500,
            'photos' => true,
            'video' => true,
            'excl' => false,
            'api' => true,
            'support' => false,
        ], 'live');

        $this->assertSame('active', $pkg->status);
        $this->assertSame(1500, $pkg->stories_quota);

        $dup = $svc->duplicatePackage($pkg->id);
        $this->assertSame('archived', $dup->status);
        $this->assertStringContainsString('(copy)', $dup->name);

        $alt = $svc->savePackage(null, [
            'name' => 'Starter Wire',
            'price' => 10000,
            'desc' => '',
            'grad' => 'g1',
            'wire' => 'Headlines',
            'stories_quota' => 200,
            'media_quota' => 0,
            'photos' => false,
            'video' => false,
            'excl' => false,
            'api' => false,
            'support' => false,
        ], 'live');

        $client = Client::factory()->create(['status' => 'active']);
        ClientPackage::create([
            'client_id' => $client->id,
            'package_id' => $pkg->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
        ]);

        // Referenced package cannot be deleted
        $delGuard = $svc->deletePackage($pkg->id);
        $this->assertFalse($delGuard['deleted']);
        $this->assertSame(1, $delGuard['refs']);

        // Archive reassigns active subscriber
        $archived = $svc->archivePackage($pkg->id, $alt->id);
        $this->assertSame(1, $archived['moved']);
        $this->assertSame('archived', $archived['pkg']->status);
        $this->assertSame(1, ClientPackage::where('package_id', $alt->id)->where('status', 'active')->count());

        $restored = $svc->restorePackage($pkg->id);
        $this->assertSame('active', $restored->status);

        $dashboard = $svc->dashboardData();
        $this->assertArrayHasKey('stats', $dashboard);
        $this->assertArrayHasKey('packages', $dashboard);
    }
}
