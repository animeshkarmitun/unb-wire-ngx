<?php

namespace App\Livewire\Admin\Concerns;

use App\Services\ClientService;
use App\Services\RbacService;

trait HandlesClientOnboarding
{
    public function openOnboard(): void
    {
        $this->wizStep = 1;
        $this->wName = '';
        $this->wType = 'National daily';
        $this->wCity = 'Dhaka';
        $this->wContact = '';
        $this->wEmail = '';
        $this->wPackage = 'Premium Wire + Media';
        $this->wAddons = [];
        $this->wChannels = ['email'];
        $this->showOnboardModal = true;
    }

    public function closeOnboard(): void
    {
        $this->showOnboardModal = false;
    }

    public function wizNext(): void
    {
        if ($this->wizStep === 1) {
            $this->validate([
                'wName' => 'required|string|max:160',
                'wEmail' => 'required|email',
            ]);
            $this->wizStep = 2;
        } elseif ($this->wizStep === 2) {
            $this->wizStep = 3;
        }
    }

    public function wizBack(): void
    {
        if ($this->wizStep > 1) {
            $this->wizStep--;
        }
    }

    public function activateClient(RbacService $rbac): void
    {
        $rbac->assertCan(auth()->user(), 'clients', 'create');

        $this->validate([
            'wName' => 'required|string|max:160',
            'wEmail' => 'required|email',
        ]);

        app(ClientService::class)->onboardClient(
            $this->wName, $this->wEmail, $this->wType, $this->wCity,
            $this->wContact, $this->wPackage, $this->wAddons, $this->wChannels
        );

        $this->showOnboardModal = false;
        $this->dispatch('toast', message: "<b>{$this->wName}</b> onboarded — credentials emailed to client");
    }
}
