<div x-data @keydown.escape.window="if ($wire.showPortalInviteModal) { $wire.closePortalInviteModal(); } else if ($wire.showOnboardModal) { $wire.closeOnboard(); } else if ($wire.showPauseModal) { $wire.set('showPauseModal', false); } else if ($wire.showDeactModal) { $wire.set('showDeactModal', false); } else if ($wire.selectedId) { $wire.closeDrawer(); }">
  <div class="breadcrumb"><a href="{{ route('dashboard') }}">Home</a> &nbsp;/&nbsp; Clients</div>

  <div class="topbar">
    <h1 class="font-serif text-[30px] font-semibold tracking-tight">Clients</h1>
    <div class="topbar-actions">
      <button class="btn btn-outline" wire:click="exportCsv(false)" title="Export filtered clients to CSV">
        <svg viewBox="0 0 24 24" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
        Export CSV
      </button>
      <button class="btn btn-primary" wire:click="openOnboard">
        <svg viewBox="0 0 24 24" fill="none" stroke-width="2" stroke-linecap="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
        Onboard client
      </button>
    </div>
  </div>

  {{-- 5-Stat Strip --}}
  <div class="stat-strip">
    <div class="stat-card">
      <div class="stat-num" id="stTotal">{{ $stats['total'] }}</div>
      <div class="stat-label">Total clients</div>
    </div>
    <div class="stat-card">
      <div class="stat-num green" id="stActive">{{ $stats['active'] }}</div>
      <div class="stat-label">Active subscriptions</div>
    </div>
    <div class="stat-card">
      <div class="stat-num amber" id="stPaused">{{ $stats['paused'] }}</div>
      <div class="stat-label">Paused</div>
    </div>
    <div class="stat-card">
      <div class="stat-num amber" id="stRenew">{{ $stats['renew'] }}</div>
      <div class="stat-label">Renewals due ≤ 45 days</div>
    </div>
    <div class="stat-card">
      <div class="stat-num red" id="stIssues">{{ $stats['issues'] }}</div>
      <div class="stat-label">Delivery issues</div>
    </div>
  </div>

  {{-- Toolbar --}}
  <div class="toolbar">
    <div class="toolbar-search">
      <svg viewBox="0 0 24 24" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
      <input type="text" wire:model.live.debounce.300ms="search" id="clSearch" placeholder="Search client, city, contact…">
    </div>
    <div class="st-chips" id="statusChips">
      @foreach(['all' => 'All', 'active' => 'Active', 'paused' => 'Paused', 'deactivated' => 'Deactivated'] as $stKey => $stLabel)
        <button type="button" wire:click="setStatusFilter('{{ $stKey }}')" class="st-chip {{ $statusFilter === $stKey ? 'active' : '' }}" data-st="{{ $stKey }}">
          {{ $stLabel }}
        </button>
      @endforeach
    </div>
    <select class="select-input" wire:model.live="tierFilter" id="tierSel">
      <option value="all">All tiers</option>
      <option value="Premium">Premium</option>
      <option value="Standard">Standard</option>
      <option value="Basic">Basic</option>
    </select>
    <select class="select-input" wire:model.live="sort" id="sortSel">
      <option value="name">Sort: Name</option>
      <option value="renewal">Sort: Renewal date</option>
      <option value="usage">Sort: Usage</option>
    </select>
  </div>

  {{-- Sticky Navy Bulk Bar --}}
  <div class="bulk-bar {{ count($selectedIds) > 0 ? 'show' : '' }}" id="bulkBar">
    <span class="bulk-count" id="bulkCount">{{ count($selectedIds) }} selected</span>
    <button type="button" class="bulk-btn" wire:click="bulkPause" id="bulkPause">Pause selected</button>
    <select class="bulk-select" wire:model="bulkPackage" id="bulkPkg">
      <option value="">Change package…</option>
      <option value="Premium Wire + Media">Premium Wire + Media</option>
      <option value="Standard Wire">Standard Wire</option>
      <option value="Basic Headlines">Basic Headlines</option>
    </select>
    <button type="button" class="bulk-btn" wire:click="bulkApplyPackage" id="bulkPkgApply">Apply</button>
    <button type="button" class="bulk-btn" wire:click="exportCsv(true)" id="bulkCsv">Export selected</button>
    <button type="button" class="bulk-clear" wire:click="clearSelection" id="bulkClear">Clear</button>
  </div>

  {{-- Client List Table --}}
  <div class="cl-list" id="clList">
    <div class="cl-row head">
      <span class="cl-check">
        @php
          $allVisibleIds = $clients->pluck('id')->toArray();
          $allSelected = count($allVisibleIds) > 0 && empty(array_diff($allVisibleIds, $selectedIds));
        @endphp
        <input type="checkbox"
          {{ $allSelected ? 'checked' : '' }}
          wire:change="toggleSelectAll($event.target.checked, {{ json_encode($allVisibleIds) }})"
          title="Select all"
        >
      </span>
      <span></span>
      <span>Client</span>
      <span class="cl-hide-m">Channels</span>
      <span class="cl-hide-m">Package</span>
      <span class="cl-hide-m">Usage this cycle</span>
      <span>Status</span>
      <span></span>
    </div>

    @forelse($clients as $c)
      @php
        $meta = $this->getClientMeta($c);
        $tier = $meta['tier'] ?? 'Standard';
        $pkgName = $c->clientPackages->first()?->package?->name ?? ($meta['package_name'] ?? 'Standard Wire');
        $uiStatus = $c->status === 'suspended' ? 'paused' : ($c->status === 'closed' ? 'deactivated' : 'active');
        $issue = $this->clientHasIssue($c);
        $dl = $meta['usage']['dl'] ?? 0;
        // COS-79: QuotaService truth — null quota = unlimited, 0 = none (never fabricated).
        $mediaUsed = $meta['usage']['media_used'] ?? 0;
        $mediaQuota = $meta['usage']['media_quota'] ?? null;
        $storiesUsed = $meta['usage']['stories_used'] ?? 0;
        $storiesQuota = $meta['usage']['stories_quota'] ?? null;
        $usageText = $mediaQuota !== null
            ? number_format($mediaUsed).' / '.number_format($mediaQuota).' media'
            : ($storiesQuota !== null
                ? number_format($storiesUsed).' / '.number_format($storiesQuota).' stories'
                : 'Unlimited');
        $usageQuota = $mediaQuota ?? $storiesQuota;
        $usagePct = $usageQuota !== null && $usageQuota > 0 ? min(100, (int) round((($mediaQuota !== null ? $mediaUsed : $storiesUsed) / $usageQuota) * 100)) : 0;
        $pct = $usagePct;
        $isSelected = in_array($c->id, $selectedIds);

        // Channels health evaluation
        $portalOn = $c->status === 'active';
        $emailMeta = $meta['channels']['email'] ?? ['on' => true, 'health' => 'ok'];
        $ftpChan = $c->clientChannels->firstWhere('type', 'ftp');
        $ftpOn = $ftpChan && $ftpChan->status === 'active';
        $ftpHealth = $ftpChan ? ($ftpChan->failure_count > 0 || ($ftpChan->config['health'] ?? '') === 'fail' ? 'fail' : 'ok') : 'off';
        $apiChan = $c->clientChannels->firstWhere('type', 'api');
        $apiOn = $apiChan && $apiChan->status === 'active';
        $apiHealth = $apiChan ? ($apiChan->failure_count > 0 || ($apiChan->config['health'] ?? '') === 'fail' ? 'fail' : 'ok') : 'off';
      @endphp

      <div class="cl-row {{ $isSelected ? 'selected' : '' }}" wire:key="client-row-{{ $c->id }}" wire:click="selectClient({{ $c->id }})" data-id="{{ $c->id }}">
        <span class="cl-check" wire:click.stop>
          <input type="checkbox"
            data-check
            {{ $isSelected ? 'checked' : '' }}
            wire:click.stop="toggleSelect({{ $c->id }})"
          >
        </span>
        <span class="cl-logo {{ $meta['grad'] ?? 'g1' }}">{{ $meta['ini'] ?? strtoupper(substr($c->name, 0, 2)) }}</span>
        <span>
          <span class="cl-name">
            <span class="nm">{{ $c->name }}</span>
            @if($issue)
              <span class="chan-health fail">Delivery issue</span>
            @endif
          </span>
          <span class="cl-type">{{ $meta['display_type'] ?? $c->type }} · {{ $meta['city'] ?? 'Dhaka' }}</span>
        </span>
        <span class="cl-chs cl-hide-m">
          {{-- Portal --}}
          <span class="ch-ic {{ $portalOn ? 'on' : '' }}" title="Portal — {{ $portalOn ? 'on' : 'off' }}">
            <svg viewBox="0 0 24 24" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
            <span class="ch-dot"></span>
          </span>
          {{-- Email --}}
          <span class="ch-ic {{ ($emailMeta['on'] ?? false) ? 'on' : '' }}" title="Email — {{ ($emailMeta['on'] ?? false) ? 'on' : 'off' }}">
            <svg viewBox="0 0 24 24" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
            <span class="ch-dot"></span>
          </span>
          @if(config('unb.features.ftp_delivery'))
          {{-- FTP --}}
          <span class="ch-ic {{ $ftpHealth === 'fail' ? 'fail' : ($ftpOn ? 'on' : '') }}" title="FTP/SFTP — {{ $ftpHealth === 'fail' ? 'failing' : ($ftpOn ? 'on' : 'off') }}">
            <svg viewBox="0 0 24 24" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
            <span class="ch-dot"></span>
          </span>
          @endif
          {{-- API --}}
          <span class="ch-ic {{ $apiHealth === 'fail' ? 'fail' : ($apiOn ? 'on' : '') }}" title="API — {{ $apiHealth === 'fail' ? 'failing' : ($apiOn ? 'on' : 'off') }}">
            <svg viewBox="0 0 24 24" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>
            <span class="ch-dot"></span>
          </span>
        </span>
        <span class="cl-hide-m">
          <span class="cl-pkg">{{ $pkgName }}</span><br>
          <span class="cl-tier {{ $tier }}">{{ $tier }}</span>
        </span>
        <span class="cl-hide-m">
          <span class="cl-usage">{{ $usageText }}</span>
          <span class="u-bar"><span class="u-fill" style="display:block;width:{{ $pct }}%{{ $pct > 85 ? ';background:var(--crimson, #e5484d)' : '' }}"></span></span>
        </span>
        <span class="cl-status {{ $uiStatus }}"><i></i>{{ ucfirst($uiStatus) }}</span>
        <span class="cl-chev">
          <svg viewBox="0 0 24 24" fill="none" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>
        </span>
      </div>
    @empty
      <div class="cl-empty">No clients match — try clearing the search or status filter.</div>
    @endforelse
  </div>


  @include('livewire.admin.partials.clients-drawer')
  @include('livewire.admin.partials.clients-modals')
  @include('livewire.admin.partials.clients-onboard-wizard')
</div>
