<?php

namespace App\Services;

use App\Models\Role;
use App\Models\User;
use App\Repositories\AuditLogRepository;
use App\Repositories\RoleRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class RoleManagementService
{
    public function __construct(
        private ?RoleRepository $roles = null,
        private ?AuditLogRepository $audit = null,
    ) {}

    private function repo(): RoleRepository
    {
        return $this->roles ??= app(RoleRepository::class);
    }

    private function auditLog(): AuditLogRepository
    {
        return $this->audit ??= app(AuditLogRepository::class);
    }

    /**
     * Build permission matrix defaults for a preset selector in the role drawer.
     */
    public function presetPermissions(string $preset, array $modules): array
    {
        $matrix = [];
        foreach ($modules as $m) {
            $mid = $m['id'];
            foreach ($m['actions'] as $a) {
                if ($preset === 'clear') {
                    $matrix[$mid][$a] = false;
                } elseif ($preset === 'full') {
                    $matrix[$mid][$a] = true;
                } elseif ($preset === 'view') {
                    $matrix[$mid][$a] = ($a === 'view');
                } elseif ($preset === 'uploader') {
                    $matrix[$mid][$a] = match (true) {
                        in_array($mid, ['stories', 'stories_bn', 'media'], true) => in_array($a, ['view', 'create', 'edit'], true),
                        in_array($mid, ['history', 'clients', 'packages', 'distribution'], true) => $a === 'view',
                        default => false,
                    };
                } elseif ($preset === 'editor') {
                    $matrix[$mid][$a] = match (true) {
                        in_array($mid, ['stories', 'stories_bn'], true) => in_array($a, ['view', 'create', 'edit', 'publish'], true),
                        $mid === 'media' => in_array($a, ['view', 'create', 'edit'], true),
                        in_array($mid, ['history', 'clients', 'packages', 'distribution'], true) => $a === 'view',
                        default => false,
                    };
                }
            }
        }

        return $matrix;
    }

    public function saveRole(int $roleId, string $name, ?string $description, array $modules, array $editPerms, User $actor): Role
    {
        $repo = $this->repo();
        $role = $repo->findOrFail($roleId);
        if ($role->is_locked && ! $actor->isSuperAdmin()) {
            abort(403, 'System role cannot be modified');
        }

        $mapped = $this->mapUiPermsToColumns($modules, $editPerms);

        return DB::transaction(function () use ($repo, $role, $name, $description, $modules, $mapped, $actor) {
            $updated = $repo->update($role, [
                'name' => trim($name),
                'description' => trim((string) $description),
            ]);
            $repo->syncPermissions($updated->id, $modules, $mapped);
            $this->audit($actor->id, 'role.updated', 'role', $updated->id, ($actor->name ?? 'Admin').' updated role '.$updated->name);

            return $updated;
        });
    }

    public function createRole(string $name, ?string $description, ?int $copyFromId, array $modules, User $actor): Role
    {
        $repo = $this->repo();
        $src = $copyFromId ? $repo->findWithPermissions($copyFromId) : null;

        return DB::transaction(function () use ($repo, $name, $description, $src, $modules, $actor) {
            $role = $repo->create([
                'name' => trim($name),
                'type' => 'custom',
                'description' => trim((string) $description) ?: 'Custom role',
                'is_locked' => false,
            ]);

            if ($src) {
                $mapped = $this->permissionsMapFromRole($src, $modules);
                $repo->syncPermissions($role->id, $modules, $mapped);
            } else {
                $repo->syncPermissions($role->id, $modules, []);
            }

            $this->audit($actor->id, 'role.created', 'role', $role->id, 'Role '.$role->name.' created'.($src ? ' — copied from '.$src->name : ''));

            return $role;
        });
    }

    public function duplicateRole(int $roleId, array $modules, User $actor): Role
    {
        $repo = $this->repo();
        $src = $repo->findWithPermissionsAndUsersOrFail($roleId);

        $newName = $src->name.' (copy)';
        $counter = 2;
        while ($repo->roleNameExists($newName)) {
            $newName = $src->name.' (copy '.$counter.')';
            $counter++;
        }

        return DB::transaction(function () use ($repo, $src, $newName, $modules, $actor) {
            $role = $repo->create([
                'name' => $newName,
                'type' => $src->type === 'client' ? 'client' : 'custom',
                'description' => $src->description,
                'is_locked' => false,
            ]);

            $repo->syncPermissions($role->id, $modules, $this->permissionsMapFromRole($src, $modules));
            $this->audit($actor->id, 'role.created', 'role', $role->id, 'Role '.$role->name.' created — copied from '.$src->name);

            return $role;
        });
    }

    /**
     * @return array{deleted: bool, name: string}
     */
    public function deleteRole(int $roleId, User $actor): array
    {
        $repo = $this->repo();
        $role = $repo->findWithUserCountOrFail($roleId);
        if ($role->is_locked && ! $actor->isSuperAdmin()) {
            abort(403, 'System role cannot be deleted');
        }

        if ($role->users_count > 0) {
            return ['deleted' => false, 'name' => $role->name];
        }

        $roleName = $role->name;
        DB::transaction(function () use ($repo, $role, $roleName, $actor) {
            $role->permissions()->delete();
            $repo->delete($role);
            $this->audit($actor->id, 'role.deleted', 'role', null, 'Role '.$roleName.' deleted');
        });

        return ['deleted' => true, 'name' => $roleName];
    }

    /**
     * @return array{changed: bool, message: string}
     */
    public function updateUserRole(int $userId, int $roleId, User $actor): array
    {
        if ($userId === $actor->id) {
            return ['changed' => false, 'message' => 'You cannot change your own role'];
        }

        $repo = $this->repo();
        $target = $repo->findUserOrFail($userId);
        if ($target->isSuperAdmin() && ! $actor->isSuperAdmin()) {
            abort(403, 'Cannot modify superadmin role');
        }

        $newRole = $repo->findOrFail($roleId);
        $repo->updateUser($target, ['role_id' => $newRole->id]);
        $this->audit($actor->id, 'user.role_changed', 'user', $target->id, $target->name.' moved to role '.$newRole->name);

        return ['changed' => true, 'message' => $target->name.' is now '.$newRole->name];
    }

    public function deactivateUser(int $userId, User $actor): ?User
    {
        if ($userId === $actor->id) {
            return null;
        }

        $repo = $this->repo();
        $target = $repo->findUserOrFail($userId);
        if ($target->isSuperAdmin() && ! $actor->isSuperAdmin()) {
            abort(403, 'Cannot deactivate superadmin');
        }

        $updated = $repo->updateUser($target, ['status' => 'deactivated']);
        $repo->revokeUserSessionsAndDevices($updated->id);
        $this->audit($actor->id, 'user.deactivated', 'user', $updated->id, $updated->name.' deactivated — access revoked');

        return $updated;
    }

    public function activateUser(int $userId, User $actor): User
    {
        $repo = $this->repo();
        $target = $repo->findUserOrFail($userId);
        $updated = $repo->updateUser($target, [
            'status' => 'active',
            'last_seen_at' => now(),
        ]);
        $this->audit($actor->id, 'user.activated', 'user', $updated->id, $updated->name.' reactivated');

        return $updated;
    }

    /**
     * @return array{changed: bool, message: string}
     */
    public function toggleSuperadmin(int $userId, User $actor): array
    {
        if (! $actor->isSuperAdmin()) {
            abort(403, 'Only superadmin can manage superadmin status');
        }

        if ($userId === $actor->id) {
            return ['changed' => false, 'message' => 'Cannot change your own superadmin status'];
        }

        $repo = $this->repo();
        $target = $repo->findUserOrFail($userId);

        if ($target->isSuperAdmin() && $repo->countOtherSuperadmins($target->id) === 0) {
            return ['changed' => false, 'message' => 'Cannot revoke — last superadmin'];
        }

        $updated = $repo->updateUser($target, ['is_superadmin' => ! $target->is_superadmin]);
        $this->audit(
            $actor->id,
            $updated->is_superadmin ? 'user.superadmin.granted' : 'user.superadmin.revoked',
            'user',
            $updated->id,
            $updated->name.' '.($updated->is_superadmin ? 'granted' : 'revoked').' superadmin access'
        );

        return ['changed' => true, 'message' => $updated->name.' superadmin '.($updated->is_superadmin ? 'granted' : 'revoked')];
    }

    public function inviteMember(array $input, User $actor): User
    {
        $repo = $this->repo();
        $role = $repo->findOrFail((int) $input['role_id']);

        $user = $repo->createUser([
            'public_id' => (string) Str::ulid(),
            'name' => trim($input['name']),
            'email' => trim($input['email']),
            'desk' => $input['desk'],
            'role_id' => $role->id,
            'password' => Hash::make(Str::random(16)),
            'status' => 'invited',
            'timezone' => 'Asia/Dhaka',
        ]);

        $this->audit($actor->id, 'user.invited', 'user', $user->id, $user->name.' invited as '.$role->name);

        return $user;
    }

    private function mapUiPermsToColumns(array $modules, array $editPerms): array
    {
        $mapped = [];
        foreach ($modules as $m) {
            $mid = $m['id'];
            $mapped[$mid] = [
                'can_view' => ! empty($editPerms[$mid]['view']),
                'can_create' => ! empty($editPerms[$mid]['create']),
                'can_edit' => ! empty($editPerms[$mid]['edit']),
                'can_publish' => ! empty($editPerms[$mid]['publish']),
                'can_delete' => ! empty($editPerms[$mid]['delete']),
            ];
        }

        return $mapped;
    }

    private function permissionsMapFromRole(Role $src, array $modules): array
    {
        $mapped = [];
        foreach ($modules as $m) {
            $p = $src->permissions->firstWhere('module', $m['id']);
            $mapped[$m['id']] = [
                'can_view' => $p?->can_view ?? false,
                'can_create' => $p?->can_create ?? false,
                'can_edit' => $p?->can_edit ?? false,
                'can_publish' => $p?->can_publish ?? false,
                'can_delete' => $p?->can_delete ?? false,
            ];
        }

        return $mapped;
    }

    private function audit(int $actorId, string $action, string $entityType, ?int $entityId, string $message): void
    {
        $this->auditLog()->log($action, $entityType, $entityId, ['message' => $message], actorId: $actorId);
    }
}
