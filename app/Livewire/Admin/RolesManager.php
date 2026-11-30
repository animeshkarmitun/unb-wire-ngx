<?php

namespace App\Livewire\Admin;

use App\Models\Role;
use App\Repositories\RoleRepository;
use App\Services\RbacService;
use App\Services\RoleManagementService;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class RolesManager extends Component
{
    public string $activeTab = 'roles';

    // Role Drawer State
    public ?int $editingRoleId = null;

    public string $editName = '';

    public string $editDesc = '';

    public string $editGrad = 'g1';

    public bool $editLocked = false;

    public string $editRoleType = 'custom';

    public array $editPerms = [];

    // New Role Modal
    public bool $showNewModal = false;

    public string $newName = '';

    public string $newDesc = '';

    public string $newGrad = 'g1';

    public string $newCopyFrom = '';

    // Delete Role Modal
    public bool $showDeleteModal = false;

    public ?int $deleteRoleId = null;

    public string $deleteRoleName = '';

    public int $deleteRoleMemberCount = 0;

    public string $deleteRoleMemberNames = '';

    // Invite Member Modal
    public bool $showInviteModal = false;

    public string $invName = '';

    public string $invEmail = '';

    public string $invDesk = 'English desk';

    public string $invRole = '';

    public array $modules = [
        ['id' => 'stories', 'label' => 'English News', 'short' => 'English', 'actions' => ['view', 'create', 'edit', 'publish', 'delete']],
        ['id' => 'stories_bn', 'label' => 'Bangla News', 'short' => 'Bangla', 'actions' => ['view', 'create', 'edit', 'publish', 'delete']],
        ['id' => 'media', 'label' => 'UNB Photos', 'short' => 'Photos', 'actions' => ['view', 'create', 'edit', 'publish', 'delete']],
        ['id' => 'clients', 'label' => 'Clients & distribution', 'short' => 'Clients', 'actions' => ['view', 'create', 'edit', 'publish', 'delete']],
        ['id' => 'packages', 'label' => 'Packages', 'short' => 'Packages', 'actions' => ['view', 'create', 'edit', 'publish', 'delete']],
        ['id' => 'distribution', 'label' => 'Distribution log', 'short' => 'Distribution', 'actions' => ['view', 'create', 'edit', 'publish', 'delete']],
        ['id' => 'settings', 'label' => 'Settings & admin', 'short' => 'Settings', 'actions' => ['view', 'create', 'edit', 'publish', 'delete']],
        ['id' => 'ai', 'label' => 'AI settings', 'short' => 'AI', 'actions' => ['view', 'create', 'edit', 'publish', 'delete']],
        ['id' => 'history', 'label' => 'History & versions', 'short' => 'History', 'actions' => ['view']],
        ['id' => 'audit', 'label' => 'Audit log', 'short' => 'Audit', 'actions' => ['view']],
    ];

    public array $dangerActions = ['delete'];

    public function mount(): void
    {
        $firstRole = app(RoleRepository::class)->first();
        if ($firstRole) {
            $this->invRole = (string) $firstRole->id;
            $this->newCopyFrom = (string) $firstRole->id;
        }
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['roles', 'people', 'audit'], true)) {
            $this->activeTab = $tab;
        }
    }

    public function getRoleGradient(Role $role): string
    {
        $map = [
            'Admin' => 'g2',
            'Editor' => 'g1',
            'Strategist' => 'g5',
            'Admin Report' => 'g6',
            'Business Team' => 'g4',
            'Client Bangla (Without AP)' => 'g7',
            'Uploader-Bangla' => 'g3',
            'Uploader-English' => 'g8',
        ];

        return $map[$role->name] ?? ('g'.((abs(crc32($role->name)) % 8) + 1));
    }

    public function getUserGradient(int $index): string
    {
        $grads = ['g1', 'g2', 'g3', 'g4', 'g5', 'g6', 'g7', 'g8'];

        return $grads[$index % 8];
    }

    public function getInitials(string $name): string
    {
        $words = preg_split('/\s+/', trim($name));
        $initials = '';
        foreach ($words as $w) {
            if ($w !== '') {
                $initials .= mb_substr($w, 0, 1);
            }
        }
        if (mb_strlen($initials) === 1 && mb_strlen($name) >= 2) {
            $initials = mb_substr($name, 0, 2);
        }

        return mb_strtoupper(mb_substr($initials, 0, 2));
    }

    // ================= ROLE DRAWER =================

    public function openDrawer(int $roleId): void
    {
        $role = app(RoleRepository::class)->findWithPermissionsAndUsersOrFail($roleId);

        $this->editingRoleId = $roleId;
        $this->editName = $role->name;
        $this->editDesc = $role->description ?? '';
        $this->editGrad = $this->getRoleGradient($role);
        $this->editLocked = (bool) $role->is_locked;
        $this->editRoleType = $role->type;

        $perms = [];
        foreach ($this->modules as $m) {
            $p = $role->permissions->firstWhere('module', $m['id']);
            foreach ($m['actions'] as $a) {
                $perms[$m['id']][$a] = $p ? (bool) $p->{'can_'.$a} : false;
            }
        }
        $this->editPerms = $perms;
    }

    public function closeDrawer(): void
    {
        $this->editingRoleId = null;
    }

    public function setEditGrad(string $grad): void
    {
        if (in_array($grad, ['g1', 'g2', 'g3', 'g4', 'g5', 'g6', 'g7', 'g8'], true)) {
            $this->editGrad = $grad;
        }
    }

    public function toggleModuleAll(string $moduleId): void
    {
        if ($this->editLocked) {
            return;
        }

        $mod = collect($this->modules)->firstWhere('id', $moduleId);
        if (! $mod) {
            return;
        }

        $allChecked = true;
        foreach ($mod['actions'] as $act) {
            if (empty($this->editPerms[$moduleId][$act])) {
                $allChecked = false;
                break;
            }
        }

        foreach ($mod['actions'] as $act) {
            $this->editPerms[$moduleId][$act] = ! $allChecked;
        }
    }

    public function applyPreset(string $preset): void
    {
        if ($this->editLocked) {
            return;
        }

        $this->editPerms = app(RoleManagementService::class)->presetPermissions($preset, $this->modules);
    }

    public function saveRole(RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'settings', 'edit');

        $this->validate([
            'editName' => 'required|string|max:80|unique:roles,name,'.$this->editingRoleId,
            'editDesc' => 'nullable|string|max:255',
        ]);

        app(RoleManagementService::class)->saveRole(
            $this->editingRoleId,
            $this->editName,
            $this->editDesc,
            $this->modules,
            $this->editPerms,
            auth()->user(),
        );

        $this->editingRoleId = null;
        $this->dispatch('toast', message: 'Role saved');
    }

    // ================= DUPLICATE & DELETE ROLE =================

    public function duplicateRole(int $roleId, RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'settings', 'create');

        $newRole = app(RoleManagementService::class)->duplicateRole($roleId, $this->modules, auth()->user());
        $this->dispatch('toast', message: 'Duplicated as '.$newRole->name);
    }

    public function openDelete(int $roleId): void
    {
        $role = app(RoleRepository::class)->findWithUsersOrFail($roleId);
        if ($role->is_locked && ! auth()->user()->isSuperAdmin()) {
            $this->dispatch('toast', message: 'System role cannot be deleted');

            return;
        }

        $this->deleteRoleId = $roleId;
        $this->deleteRoleName = $role->name;
        $this->deleteRoleMemberCount = $role->users->count();
        $this->deleteRoleMemberNames = $role->users->pluck('name')->implode(', ');
        $this->showDeleteModal = true;
    }

    public function closeDeleteModal(): void
    {
        $this->showDeleteModal = false;
        $this->deleteRoleId = null;
    }

    public function deleteRole(RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'settings', 'delete');

        $res = app(RoleManagementService::class)->deleteRole($this->deleteRoleId, auth()->user());
        if (! $res['deleted']) {
            $this->dispatch('toast', message: 'Reassign members before deleting');

            return;
        }

        $this->showDeleteModal = false;
        $this->deleteRoleId = null;
        $this->dispatch('toast', message: 'Role deleted');
    }

    // ================= CREATE ROLE =================

    public function openNewRole(): void
    {
        $this->newName = '';
        $this->newDesc = '';
        $this->newGrad = 'g1';
        $first = app(RoleRepository::class)->first();
        $this->newCopyFrom = $first?->id ? (string) $first->id : '';
        $this->showNewModal = true;
    }

    public function closeNewModal(): void
    {
        $this->showNewModal = false;
    }

    public function setNewGrad(string $grad): void
    {
        if (in_array($grad, ['g1', 'g2', 'g3', 'g4', 'g5', 'g6', 'g7', 'g8'], true)) {
            $this->newGrad = $grad;
        }
    }

    public function createRole(RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'settings', 'create');

        $this->validate([
            'newName' => 'required|string|max:80|unique:roles,name',
            'newDesc' => 'nullable|string|max:255',
        ]);

        $role = app(RoleManagementService::class)->createRole(
            $this->newName,
            $this->newDesc,
            $this->newCopyFrom ? (int) $this->newCopyFrom : null,
            $this->modules,
            auth()->user(),
        );

        $this->showNewModal = false;
        $this->dispatch('toast', message: 'Role '.$role->name.' created');
        $this->openDrawer($role->id);
    }

    // ================= PEOPLE MANAGEMENT =================

    public function updateUserRole(int $userId, int $roleId, RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'settings', 'edit');

        $res = app(RoleManagementService::class)->updateUserRole($userId, $roleId, auth()->user());
        $this->dispatch('toast', message: $res['message']);
    }

    public function deactivateUser(int $userId, RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'settings', 'edit');

        $target = app(RoleManagementService::class)->deactivateUser($userId, auth()->user());
        if (! $target) {
            $this->dispatch('toast', message: 'You cannot deactivate your own account');

            return;
        }

        $this->dispatch('toast', message: $target->name.' deactivated');
    }

    public function activateUser(int $userId, RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'settings', 'edit');

        $target = app(RoleManagementService::class)->activateUser($userId, auth()->user());
        $this->dispatch('toast', message: $target->name.' reactivated');
    }

    public function toggleSuperadmin(int $userId): void
    {
        $res = app(RoleManagementService::class)->toggleSuperadmin($userId, auth()->user());
        $this->dispatch('toast', message: $res['message']);
    }

    public function resendInvite(int $userId, RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'settings', 'edit');

        $target = app(RoleRepository::class)->findUserOrFail($userId);
        $this->dispatch('toast', message: 'Invite re-sent to '.$target->email);
    }

    public function openInviteModal(): void
    {
        $this->invName = '';
        $this->invEmail = '';
        $this->invDesk = 'English desk';
        $first = app(RoleRepository::class)->first();
        $this->invRole = $first?->id ? (string) $first->id : '';
        $this->showInviteModal = true;
    }

    public function closeInviteModal(): void
    {
        $this->showInviteModal = false;
    }

    public function inviteMember(RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'settings', 'create');

        $this->validate([
            'invName' => 'required|string|max:120',
            'invEmail' => 'required|email|unique:users,email',
            'invDesk' => 'required|string|max:40',
            'invRole' => 'required|exists:roles,id',
        ]);

        $user = app(RoleManagementService::class)->inviteMember([
            'name' => $this->invName,
            'email' => $this->invEmail,
            'desk' => $this->invDesk,
            'role_id' => $this->invRole,
        ], auth()->user());

        $this->showInviteModal = false;
        $this->dispatch('toast', message: 'Invite sent to '.$user->email);
    }

    public function render(): View
    {
        $roleRepo = app(RoleRepository::class);
        $roles = $roleRepo->allWithUserCounts();
        $people = $roleRepo->getAllStaff();
        $audits = (auth()->check() && app(RbacService::class)->can(auth()->user(), 'audit', 'view'))
            ? $roleRepo->getRecentAudits(15)
            : collect();

        return view('livewire.admin.roles-manager', [
            'roles' => $roles,
            'people' => $people,
            'audits' => $audits,
            'editingRole' => $this->editingRoleId ? $roleRepo->findWithUsers($this->editingRoleId) : null,
            'totalRoles' => $roles->count(),
            'totalPeople' => $people->where('status', '!=', 'deactivated')->count(),
            'customRoles' => $roles->where('type', 'custom')->count(),
            'pendingInvites' => $people->where('status', 'invited')->count(),
        ]);
    }
}
