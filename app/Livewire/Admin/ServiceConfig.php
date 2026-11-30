<?php

namespace App\Livewire\Admin;

use App\Repositories\SettingRepository;
use App\Services\RbacService;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class ServiceConfig extends Component
{
    public string $service = 'en';

    public string $wireName = '';

    public string $description = '';

    public bool $enabled = true;

    public function mount(string $service = 'en'): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'settings', 'view');

        $this->service = $service;
        $v = app(SettingRepository::class)->get('service.'.$service);
        if (is_array($v)) {
            $this->wireName = $v['wireName'] ?? '';
            $this->description = $v['description'] ?? '';
            $this->enabled = $v['enabled'] ?? true;
        }
    }

    public function save(): void
    {
        app(RbacService::class)->assertCan(auth()->user(), 'settings', 'edit');

        app(SettingRepository::class)->set('service.'.$this->service, [
            'wireName' => $this->wireName,
            'description' => $this->description,
            'enabled' => $this->enabled,
        ]);
        $this->dispatch('toast', message: 'Service config saved');
    }

    public function render(): View
    {
        return view('livewire.admin.service-config');
    }
}
