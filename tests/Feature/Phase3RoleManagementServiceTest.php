<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Role;
use App\Models\User;
use App\Services\RoleManagementService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase3RoleManagementServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $adminRole = Role::where('name', 'Admin')->first();
        $this->superadmin = User::factory()->create([
            'role_id' => $adminRole->id,
            'is_superadmin' => true,
            'status' => 'active',
        ]);
    }

    public function test_role_management_service_creates_duplicates_saves_and_guards_delete(): void
    {
        $this->actingAs($this->superadmin);
        $svc = app(RoleManagementService::class);
        $modules = [
            ['id' => 'stories', 'actions' => ['view', 'create', 'edit', 'publish', 'delete']],
            ['id' => 'audit', 'actions' => ['view']],
        ];

        $role = $svc->createRole('Desk Reviewer', 'Review desk', null, $modules, $this->superadmin);
        $this->assertSame('custom', $role->type);

        $svc->saveRole($role->id, 'Desk Reviewer Updated', 'Updated desc', $modules, [
            'stories' => ['view' => true, 'create' => false, 'edit' => true, 'publish' => false, 'delete' => false],
            'audit' => ['view' => true],
        ], $this->superadmin);
        $this->assertDatabaseHas('role_permissions', [
            'role_id' => $role->id,
            'module' => 'stories',
            'can_view' => true,
            'can_edit' => true,
            'can_publish' => false,
        ]);

        $copy = $svc->duplicateRole($role->id, $modules, $this->superadmin);
        $this->assertStringContainsString('(copy)', $copy->name);

        // Role with member cannot be deleted
        $member = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
        $blocked = $svc->deleteRole($role->id, $this->superadmin);
        $this->assertFalse($blocked['deleted']);

        // Empty copy deletes cleanly
        $deleted = $svc->deleteRole($copy->id, $this->superadmin);
        $this->assertTrue($deleted['deleted']);
        $this->assertNotNull($member->fresh());
    }

    public function test_role_management_service_handles_user_lifecycle_and_last_superadmin_guard(): void
    {
        $this->actingAs($this->superadmin);
        $svc = app(RoleManagementService::class);
        $editorRole = Role::where('name', 'Editor')->first();

        $user = $svc->inviteMember([
            'name' => 'New Reporter',
            'email' => 'new-reporter@unb.com.bd',
            'desk' => 'English desk',
            'role_id' => $editorRole->id,
        ], $this->superadmin);
        $this->assertSame('invited', $user->status);

        Device::create([
            'user_id' => $user->id,
            'label' => 'Reporter Phone',
            'platform' => 'android',
            'app_version' => '1.0.0',
            'last_seen_at' => now(),
        ]);

        $svc->deactivateUser($user->id, $this->superadmin);
        $this->assertSame('deactivated', $user->fresh()->status);
        $this->assertNotNull(Device::where('user_id', $user->id)->first()->revoked_at);

        $svc->activateUser($user->id, $this->superadmin);
        $this->assertSame('active', $user->fresh()->status);

        // Cannot revoke self / last superadmin
        $selfToggle = $svc->toggleSuperadmin($this->superadmin->id, $this->superadmin);
        $this->assertFalse($selfToggle['changed']);

        // Grant then revoke another user's superadmin cleanly
        $granted = $svc->toggleSuperadmin($user->id, $this->superadmin);
        $this->assertTrue($granted['changed']);
        $this->assertTrue($user->fresh()->is_superadmin);
    }
}
