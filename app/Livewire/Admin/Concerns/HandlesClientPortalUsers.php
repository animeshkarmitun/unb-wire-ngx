<?php

namespace App\Livewire\Admin\Concerns;

use App\Services\PortalAccountService;
use App\Services\RbacService;

trait HandlesClientPortalUsers
{
    public function getClientRolesProperty(): array
    {
        return app(PortalAccountService::class)->clientRoleOptions();
    }

    public function openPortalInviteModal(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'clients', 'edit');
        $this->portalInviteName = '';
        $this->portalInviteEmail = '';
        $this->portalInviteRoleId = '';
        $this->showPortalInviteModal = true;
    }

    public function closePortalInviteModal(): void
    {
        $this->showPortalInviteModal = false;
        $this->portalInviteName = '';
        $this->portalInviteEmail = '';
        $this->portalInviteRoleId = '';
    }

    public function invitePortalUser(PortalAccountService $svc): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'clients', 'edit');

        $client = $this->selectedClient();
        if (! $client) {
            return;
        }

        $this->validate([
            'portalInviteName' => 'required|string|max:160',
            'portalInviteEmail' => 'required|email|unique:client_users,email',
        ]);

        $svc->invite($client, [
            'name' => $this->portalInviteName,
            'email' => $this->portalInviteEmail,
            'client_role_id' => $this->portalInviteRoleId ?: null,
        ]);

        $this->closePortalInviteModal();
        $this->initDrawerFields($client->id);
        $this->dispatch('toast', message: 'Portal invite sent to <b>'.e($this->portalInviteEmail).'</b>');
    }

    public function deactivatePortalUser(int $userId, PortalAccountService $svc): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'clients', 'edit');

        $user = $svc->findUserOrFail($userId);
        $svc->deactivate($user);

        if ($this->selectedId) {
            $this->initDrawerFields($this->selectedId);
        }
        $this->dispatch('toast', message: '<b>'.e($user->name).'</b> deactivated');
    }

    public function reactivatePortalUser(int $userId, PortalAccountService $svc): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'clients', 'edit');

        $user = $svc->findUserOrFail($userId);
        $svc->reactivate($user);

        if ($this->selectedId) {
            $this->initDrawerFields($this->selectedId);
        }
        $this->dispatch('toast', message: '<b>'.e($user->name).'</b> reactivated');
    }

    public function resendPortalInvite(int $userId, PortalAccountService $svc): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'clients', 'edit');

        $user = $svc->findUserOrFail($userId);
        $svc->resendInvite($user);

        $this->dispatch('toast', message: 'Invite resent to <b>'.e($user->name).'</b>');
    }

    public function updatePortalUserRole(int $userId, string $roleId, PortalAccountService $svc): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'clients', 'edit');

        $user = $svc->findUserOrFail($userId);
        $svc->updateRole($user, (int) $roleId);

        if ($this->selectedId) {
            $this->initDrawerFields($this->selectedId);
        }
        $this->dispatch('toast', message: '<b>'.e($user->name).'</b> role updated');
    }

    public function toggleDeliveryManager(int $userId, PortalAccountService $svc): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'clients', 'edit');
        if (! config('unb.features.ftp_delivery', false)) {
            $this->dispatch('toast', message: 'FTP delivery is currently unavailable');

            return;
        }

        $user = $svc->toggleDeliveryManager($svc->findUserOrFail($userId));

        if ($this->selectedId) {
            $this->initDrawerFields($this->selectedId);
        }
        $state = $user->can_manage_delivery ? 'can now manage FTP delivery' : 'can no longer manage FTP delivery';
        $this->dispatch('toast', message: '<b>'.e($user->name).'</b> '.$state);
    }
}
