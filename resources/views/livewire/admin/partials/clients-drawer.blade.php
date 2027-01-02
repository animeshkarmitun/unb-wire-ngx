  {{-- 500px Detail Drawer --}}
  <div class="drawer-overlay {{ $selected ? 'open' : '' }}" wire:click="closeDrawer" id="drawerOverlay"></div>
  <aside class="drawer {{ $selected ? 'open' : '' }}" id="drawer">
    @if($selected)
      @php
        $selMeta = $selectedMeta;
        $selTier = $selMeta['tier'] ?? 'Standard';
        $selPkg = $selected->clientPackages->first()?->package?->name ?? ($selMeta['package_name'] ?? 'Standard Wire');
        $selStatus = $selected->status === 'suspended' ? 'paused' : ($selected->status === 'closed' ? 'deactivated' : 'active');
        $selIssue = $this->clientHasIssue($selected);
        $selDl = $selMeta['usage']['dl'] ?? 0;
        // COS-79: same QuotaService numbers as the portal.
        $selMediaUsed = $selMeta['usage']['media_used'] ?? 0;
        $selMediaQuota = $selMeta['usage']['media_quota'] ?? null;
        $selStoriesUsed = $selMeta['usage']['stories_used'] ?? 0;
        $selStoriesQuota = $selMeta['usage']['stories_quota'] ?? null;
        $selUsageText = $selMediaQuota !== null
            ? number_format($selMediaUsed).' / '.number_format($selMediaQuota).' media'
            : ($selStoriesQuota !== null
                ? number_format($selStoriesUsed).' / '.number_format($selStoriesQuota).' stories'
                : 'Unlimited');
        $selUsageQuota = $selMediaQuota ?? $selStoriesQuota;
        $selUsageVal = $selMediaQuota !== null ? $selMediaUsed : $selStoriesUsed;
        $selPct = $selUsageQuota !== null && $selUsageQuota > 0 ? min(100, (int) round(($selUsageVal / $selUsageQuota) * 100)) : 0;

        // Renewal due soon check
        $endsAt = $selected->clientPackages->first()?->ends_at;
        $diffDays = $endsAt ? (int) now()->diffInDays($endsAt, false) : 999;
        $renewDueSoon = $endsAt && $diffDays >= 0 && $diffDays <= 45 && $selected->status === 'active';

        // Channels for drawer
        $emData = $selMeta['channels']['email'] ?? ['on' => true, 'list' => [], 'health' => 'ok'];
        $ftChan = $selected->clientChannels->firstWhere('type', 'ftp');
        $ftOn = $ftChan && $ftChan->status === 'active';
        $ftFail = $ftChan && ($ftChan->failure_count > 0 || ($ftChan->config['health'] ?? '') === 'fail');
        $apChan = $selected->clientChannels->firstWhere('type', 'api');
        $apOn = $apChan && $apChan->status === 'active';
      @endphp

      <div class="dr-head">
        <div class="dr-top">
          <div class="dr-logo {{ $selMeta['grad'] ?? 'g1' }}" id="drLogo">{{ $selMeta['ini'] ?? strtoupper(substr($selected->name, 0, 2)) }}</div>
          <div>
            <div class="dr-name" id="drName">{{ $selected->name }}</div>
            <div class="dr-sub" id="drSub">
              <span class="cl-status {{ $selStatus }}"><i></i>{{ ucfirst($selStatus) }}</span>
              <span>{{ $selMeta['display_type'] ?? $selected->type }} · {{ $selMeta['city'] ?? 'Dhaka' }} · since {{ $selMeta['since'] ?? '2020' }}</span>
              @if($selIssue)
                <span class="chan-health fail">Delivery issue</span>
              @endif
            </div>
          </div>
          <button type="button" class="dr-close" wire:click="closeDrawer" id="drClose" title="Close" aria-label="Close client details">✕</button>
        </div>

        <div class="dr-actions" id="drActions">
          @if($selected->status === 'active')
            <button type="button" class="btn btn-outline btn-sm" wire:click="openPauseModal({{ $selected->id }})" data-dact="pause">Pause deliveries</button>
            <button type="button" class="btn btn-outline btn-sm" wire:click="openDeactModal({{ $selected->id }})" data-dact="deact" style="color:var(--crimson-dark, #d13438);border-color:#f0c9ca">Deactivate</button>
          @elseif($selected->status === 'suspended')
            <button type="button" class="btn btn-navy btn-sm" wire:click="resumeClient({{ $selected->id }})" data-dact="resume">Resume deliveries</button>
            <button type="button" class="btn btn-outline btn-sm" wire:click="openDeactModal({{ $selected->id }})" data-dact="deact" style="color:var(--crimson-dark, #d13438);border-color:#f0c9ca">Deactivate</button>
          @else
            <button type="button" class="btn btn-primary btn-sm" wire:click="reactivateClient({{ $selected->id }})" data-dact="reactivate">Reactivate client</button>
          @endif
        </div>

        <div class="dr-tabs" id="drTabs">
          <button type="button" wire:click="setDrawerTab('overview')" class="dr-tab {{ $drawerTab === 'overview' ? 'active' : '' }}" data-dtab="overview" aria-label="Client overview tab">Overview</button>
          <button type="button" wire:click="setDrawerTab('channels')" class="dr-tab {{ $drawerTab === 'channels' ? 'active' : '' }}" data-dtab="channels" aria-label="Client channels tab">Channels</button>
          <button type="button" wire:click="setDrawerTab('package')" class="dr-tab {{ $drawerTab === 'package' ? 'active' : '' }}" data-dtab="package" aria-label="Client package tab">Package</button>
          <button type="button" wire:click="setDrawerTab('activity')" class="dr-tab {{ $drawerTab === 'activity' ? 'active' : '' }}" data-dtab="activity" aria-label="Client activity tab">Activity</button>
          <button type="button" wire:click="setDrawerTab('portal-users')" class="dr-tab {{ $drawerTab === 'portal-users' ? 'active' : '' }}" data-dtab="portal-users" aria-label="Portal users tab">Portal Users</button>
        </div>
      </div>

      <div class="dr-body" id="drBody">
        {{-- Overview Tab --}}
        @if($drawerTab === 'overview')
          <div class="dr-sec">
            <div class="dr-sec-title">Contacts</div>
            @if(!empty($selMeta['contacts']))
              @foreach($selMeta['contacts'] as $con)
                <div class="dr-kv">
                  <span class="k">{{ $con['r'] ?? 'Desk' }}</span>
                  <span class="v">{{ $con['n'] ?? 'Contact' }} · <a href="mailto:{{ $con['e'] }}" style="color:var(--blue, #3b6fe0)">{{ $con['e'] }}</a></span>
                </div>
              @endforeach
            @elseif($selected->clientUsers->isNotEmpty())
              @foreach($selected->clientUsers as $u)
                <div class="dr-kv">
                  <span class="k">Desk</span>
                  <span class="v">{{ $u->name }} · <a href="mailto:{{ $u->email }}" style="color:var(--blue, #3b6fe0)">{{ $u->email }}</a></span>
                </div>
              @endforeach
            @else
              <div class="dr-kv"><span class="k">Billing</span><span class="v">{{ $selected->billing_email }}</span></div>
            @endif
          </div>

          <div class="dr-sec">
            <div class="dr-sec-title">Entitlements</div>
            <div class="dr-kv"><span class="k">Package</span><span class="v">{{ $selPkg }}</span></div>
            <div class="dr-kv"><span class="k">Tier</span><span class="v"><span class="cl-tier {{ $selTier }}">{{ $selTier }}</span></span></div>
            <div class="dr-kv">
              <span class="k">Add-ons</span>
              <span class="v">
                <span class="addon-chips">
                  @if(!empty($selMeta['addons']))
                    @foreach($selMeta['addons'] as $add)
                      <span class="addon-chip">{{ $add }}</span>
                    @endforeach
                  @else
                    <span class="addon-chip none">None</span>
                  @endif
                </span>
              </span>
            </div>
            <div class="dr-kv">
              <span class="k">Renewal</span>
              <span class="v">
                {{ $endsAt ? $endsAt->format('j M Y') : '—' }}
                @if($renewDueSoon)
                  · <b style="color:#b7791f">due soon</b>
                @endif
              </span>
            </div>
          </div>

          <div class="dr-sec">
            <div class="dr-sec-title">Usage this cycle</div>
            <div class="usage-grid">
              <div class="usage-box">
                <div class="usage-num">{{ $selUsageText }}</div>
                <div class="usage-label">{{ $selUsageQuota !== null ? 'Quota usage ('.$selPct.'%)' : 'No quota cap' }}</div>
              </div>
              <div class="usage-box">
                <div class="usage-num">{{ $selMeta['usage']['api'] ?? '—' }}</div>
                <div class="usage-label">API calls</div>
              </div>
              <div class="usage-box">
                <div class="usage-num" style="font-size:14px;padding-top:4px">{{ $selMeta['usage']['last'] ?? '1 hr ago' }}</div>
                <div class="usage-label">Last active</div>
              </div>
              <div class="usage-box">
                @php
                  $liveChanCount = ($selected->status === 'active' ? 1 : 0)
                    + (!empty($emData['on']) ? 1 : 0)
                    + ($ftOn ? 1 : 0)
                    + ($apOn ? 1 : 0);
                @endphp
                <div class="usage-num" style="font-size:14px;padding-top:4px">{{ $liveChanCount }} / 4</div>
                <div class="usage-label">Channels live</div>
              </div>
            </div>
          </div>

          <div class="dr-sec">
            <div class="dr-sec-title">Internal note</div>
            <textarea class="note-area" wire:model="clientNoteText" id="noteArea" placeholder="Context for the newsroom — billing, preferences, escalation history…">{{ $clientNoteText }}</textarea>
            <div style="margin-top:9px;text-align:right">
              <button type="button" class="btn btn-outline btn-sm" wire:click="saveNote" id="noteSave" wire:loading.attr="disabled">
                <span wire:loading.remove wire:target="saveNote">Save note</span>
                <span wire:loading wire:target="saveNote">Saving…</span>
              </button>
            </div>
          </div>

        {{-- Channels Tab --}}
        @elseif($drawerTab === 'channels')
          {{-- 1. Portal --}}
          <div class="chan-row">
            <div class="chan-top">
              <span class="chan-ic">
                <svg viewBox="0 0 24 24" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
              </span>
              <span>
                <span class="chan-name">Client portal dashboard</span>
                <div class="chan-sub">Wire, media library, UNB Photos showcase</div>
              </span>
              <span class="chan-health {{ $selected->status === 'active' ? 'ok' : 'off' }}">
                {{ $selected->status === 'active' ? 'Always on' : 'Suspended' }}
              </span>
            </div>
          </div>

          {{-- 2. Email --}}
          @php $emOn = !empty($emData['on']); @endphp
          <div class="chan-row {{ $emOn ? 'open' : '' }}">
            <div class="chan-top">
              <span class="chan-ic">
                <svg viewBox="0 0 24 24" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
              </span>
              <span>
                <span class="chan-name">Email alerts</span>
                <div class="chan-sub">
                  @php $emList = $emData['list'] ?? []; @endphp
                  {{ count($emList) ? count($emList) . ' recipient' . (count($emList) > 1 ? 's' : '') : 'No recipients yet' }}
                </div>
              </span>
              <span class="chan-health {{ $emOn ? 'ok' : 'off' }}">{{ $emOn ? 'Healthy' : 'Off' }}</span>
              <label class="switch">
                <input type="checkbox" wire:click="toggleChannel('email')" {{ $emOn ? 'checked' : '' }}>
                <span class="tr"></span>
              </label>
            </div>
            <div class="chan-body">
              <div class="mini-chips">
                @foreach($emList as $em)
                  <span class="mini-chip">
                    {{ $em }}
                    <button type="button" wire:click="removeEmailRecipient('{{ $em }}')" title="Remove email">✕</button>
                  </span>
                @endforeach
              </div>
              <div class="chip-input-row">
                <input class="chan-input" wire:model="newEmailRecipient" wire:keydown.enter="addEmailRecipient" id="emAdd" placeholder="Add recipient email…">
                <button type="button" class="key-btn" wire:click="addEmailRecipient" id="emAddBtn">Add</button>
              </div>
            </div>
          </div>

          @if(config('unb.features.ftp_delivery'))
          {{-- 3. FTP --}}
          <div class="chan-row {{ $ftOn ? 'open' : '' }}">
            <div class="chan-top">
              <span class="chan-ic">
                <svg viewBox="0 0 24 24" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
              </span>
              <span>
                <span class="chan-name">FTP / SFTP auto-push</span>
                <div class="chan-sub">{{ $this->ftpHost ? $this->ftpHost . ' · port ' . $this->ftpPort : 'Not configured' }}</div>
              </span>
              <span class="chan-health {{ $ftFail ? 'fail' : ($ftOn ? 'ok' : 'off') }}">
                {{ $ftFail ? 'Failing' : ($ftOn ? 'Healthy' : 'Off') }}
              </span>
              <label class="switch">
                <input type="checkbox" wire:click="toggleChannel('ftp')" {{ $ftOn ? 'checked' : '' }}>
                <span class="tr"></span>
              </label>
            </div>
            <div class="chan-body">
              <div class="chan-3col">
                <div class="chan-field">
                  <label>Host server</label>
                  <input class="chan-input" wire:model="ftpHost" id="ftHost" placeholder="ftp.client.com">
                </div>
                <div class="chan-field">
                  <label>Username</label>
                  <input class="chan-input" wire:model="ftpUser" id="ftUser">
                </div>
                <div class="chan-field">
                  <label>Port</label>
                  <input class="chan-input" wire:model="ftpPort" id="ftPort">
                </div>
              </div>
              <div class="chan-field">
                <label>Password</label>
                <input class="chan-input" type="password" wire:model="ftpPass" id="ftPass">
              </div>
              <div style="display:flex;gap:8px;align-items:center">
                <button type="button" class="btn btn-outline btn-sm" wire:click="testFtpConnection" id="ftTest" wire:loading.attr="disabled">
                  <span wire:loading.remove wire:target="testFtpConnection">Test connection</span>
                  <span wire:loading wire:target="testFtpConnection">Testing…</span>
                </button>
                <button type="button" class="btn btn-navy btn-sm" wire:click="saveFtpCredentials" id="ftSave" wire:loading.attr="disabled">
                  <span wire:loading.remove wire:target="saveFtpCredentials">Save credentials</span>
                  <span wire:loading wire:target="saveFtpCredentials">Saving…</span>
                </button>
              </div>
              @if($ftFail)
                <div class="test-note" style="color:var(--crimson-dark, #d13438)">
                  ⚠ Last push failed — auth timeout. Fix credentials or ask client to whitelist UNB IPs.
                </div>
              @endif
            </div>
          </div>
          @endif

          {{-- 4. API --}}
          <div class="chan-row {{ $apOn ? 'open' : '' }}">
            <div class="chan-top">
              <span class="chan-ic">
                <svg viewBox="0 0 24 24" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>
              </span>
              <span>
                <span class="chan-name">API access</span>
                <div class="chan-sub">{{ $apOn ? 'Live key · JSON feed + webhooks' : 'Not enabled' }}</div>
              </span>
              <span class="chan-health {{ $apOn ? 'ok' : 'off' }}">{{ $apOn ? 'Healthy' : 'Off' }}</span>
              <label class="switch">
                <input type="checkbox" wire:click="toggleChannel('api')" {{ $apOn ? 'checked' : '' }}>
                <span class="tr"></span>
              </label>
            </div>
            <div class="chan-body">
              <div class="chan-field">
                <label>API key</label>
                <div class="key-row">
                  <input class="chan-input" type="{{ $showApiKey ? 'text' : 'password' }}" readonly value="{{ $apiKey }}" placeholder="Generated on enable" id="apiKey">
                  <button type="button" class="key-btn" wire:click="toggleApiKeyReveal" id="apiReveal">{{ $showApiKey ? 'Hide' : 'Reveal' }}</button>
                  <button type="button" class="key-btn" wire:click="regenerateApiKey" id="apiRegen">{{ $confirmRegen ? 'Sure? Old key dies' : 'Regenerate' }}</button>
                </div>
              </div>
              <div class="chan-field" style="margin-bottom:0">
                <label>Webhook URL</label>
                <div class="flex gap-2">
                  <input class="chan-input" wire:model="webhookUrl" placeholder="https://…" id="apiHook">
                  <button type="button" class="key-btn" wire:click="saveWebhookUrl" wire:loading.attr="disabled">
                    <span wire:loading.remove wire:target="saveWebhookUrl">Save</span>
                    <span wire:loading wire:target="saveWebhookUrl">Saving…</span>
                  </button>
                </div>
              </div>
            </div>
          </div>

        {{-- Package Tab --}}
        @elseif($drawerTab === 'package')
          <div class="pkg-current">
            <div class="pkg-name">{{ $selPkg }}</div>
            <div class="pkg-since">
              Current package · since {{ $selMeta['since'] ?? 'Mar 2014' }} · renews {{ $endsAt ? $endsAt->format('j M Y') : '—' }}
            </div>
          </div>

          <div class="dr-sec">
            <div class="dr-sec-title">Change package</div>
            @php
              $pkgOptions = [
                ['Premium Wire + Media', 'Full wire + photos/videos + priority support', '৳85k/mo'],
                ['Standard Wire', 'Full text wire + 200 photos/mo', '৳45k/mo'],
                ['Basic Headlines', 'Headlines + briefs only, no media', '৳18k/mo'],
              ];
            @endphp
            @foreach($pkgOptions as $opt)
              <label class="pkg-opt {{ $drawerPackageName === $opt[0] ? 'sel' : '' }}">
                <input type="radio" wire:model.live="drawerPackageName" value="{{ $opt[0] }}" name="drawerPackageName">
                <span>
                  <span class="pn">{{ $opt[0] }}</span>
                  <span class="pd" style="display:block">{{ $opt[1] }}</span>
                </span>
                <span class="pp">{{ $opt[2] }}</span>
              </label>
            @endforeach
          </div>

          <div class="dr-sec">
            <div class="dr-sec-title">Add-ons</div>
            <label class="addon-check">
              <input type="checkbox" wire:model="drawerAddons" value="AP World pack">
              AP World pack (photos + world wire)
              <span class="ap">+৳30k/mo</span>
            </label>
            <label class="addon-check">
              <input type="checkbox" wire:model="drawerAddons" value="Bangla service">
              Bangla service
              <span class="ap">+৳20k/mo</span>
            </label>
          </div>

          <div class="dr-sec">
            <div class="dr-sec-title">Effective</div>
            <select class="select-input" wire:model="drawerEffective" id="pkgWhen" style="width:100%">
              <option value="Immediately (prorated)">Immediately (prorated)</option>
              <option value="Next billing cycle — {{ $endsAt ? $endsAt->format('j M Y') : 'Soon' }}">
                Next billing cycle — {{ $endsAt ? $endsAt->format('j M Y') : 'Soon' }}
              </option>
            </select>
            <div style="margin-top:13px;text-align:right">
              <button type="button" class="btn btn-primary btn-sm" wire:click="applyPackageChange" id="pkgApply">Apply changes</button>
            </div>

            {{-- COS-79: per-client quota overrides (System Admin only) --}}
            @if(auth()->user()?->isSuperAdmin())
              <div style="margin-top:18px;padding-top:14px;border-top:1px dashed #e3e1da">
                <div class="dr-sec-title" style="margin-bottom:10px">Quota overrides <span style="font-weight:400;color:#7c7f8c">(blank = inherit package)</span></div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
                  <div>
                    <label style="font-size:11px;color:#7c7f8c;display:block;margin-bottom:3px">Stories / month</label>
                    <input type="number" min="0" class="select-input" style="width:100%" wire:model.live="overrideStoriesQuota" placeholder="Inherit">
                  </div>
                  <div>
                    <label style="font-size:11px;color:#7c7f8c;display:block;margin-bottom:3px">Media downloads / month</label>
                    <input type="number" min="0" class="select-input" style="width:100%" wire:model.live="overrideMediaQuota" placeholder="Inherit">
                  </div>
                </div>
                <div style="margin-top:10px;text-align:right;display:flex;gap:8px;justify-content:flex-end">
                  <button type="button" class="btn btn-outline btn-sm" wire:click="clearQuotaOverrides" wire:confirm="Clear quota overrides for this client? They will inherit their package defaults.">Clear</button>
                  <button type="button" class="btn btn-primary btn-sm" wire:click="saveQuotaOverrides">Save overrides</button>
                </div>
              </div>
            @endif
          </div>

        {{-- Activity Tab --}}
        @elseif($drawerTab === 'activity')
          <div class="dr-sec">
            <div class="dr-sec-title">Timeline</div>
            @if(!empty($selMeta['activity']))
              @foreach($selMeta['activity'] as $act)
                <div class="tl-item">
                  <span class="tl-dot" style="background:{{ $act['c'] ?? '#16a34a' }}"></span>
                  <div>
                    <div class="tl-text">{{ $act['t'] ?? '' }}</div>
                    <div class="tl-time">{{ $act['w'] ?? 'Recently' }}</div>
                  </div>
                </div>
              @endforeach
            @else
              <div class="text-xs text-muted">No activity records logged yet.</div>
            @endif
          </div>

        {{-- Portal Users Tab --}}
        @elseif($drawerTab === 'portal-users')
          <div class="dr-sec">
            <div class="dr-sec-title">Portal Users</div>
            @if($selected->clientUsers->isEmpty())
              <div class="text-xs text-muted" style="padding:12px 0">No portal users yet.</div>
            @else
              @foreach($selected->clientUsers as $pu)
                @php
                  $puStatus = $pu->status ?? 'active';
                  $statusColors = [
                    'active' => 'background:var(--green,#16a34a);color:#fff',
                    'invited' => 'background:#b7791f;color:#fff',
                    'deactivated' => 'background:var(--crimson,#e5484d);color:#fff',
                  ];
                @endphp
                <div style="display:flex;align-items:center;gap:10px;padding:10px 0;border-bottom:1px solid #f0f0f0;{{ $puStatus === 'deactivated' ? 'opacity:0.6;' : '' }}">
                  <div style="flex:1;min-width:0">
                    <div style="font-size:14px;font-weight:600;{{ $puStatus === 'deactivated' ? 'text-decoration:line-through;' : '' }}">
                      {{ $pu->name }}
                    </div>
                    <div style="font-size:12px;color:#666">{{ $pu->email }}</div>
                  </div>
                  <span style="display:inline-flex;align-items:center;gap:4px;font-size:11px;font-weight:600;padding:2px 8px;border-radius:9999px;{{ $statusColors[$puStatus] ?? '' }}">
                    {{ ucfirst($puStatus) }}
                  </span>
                  @if($pu->clientRole)
                    <span style="font-size:11px;background:#f0f0f0;padding:2px 8px;border-radius:9999px;color:#555">
                      {{ $pu->clientRole->name }}
                    </span>
                  @endif
                  @if($puStatus === 'active' && config('unb.features.ftp_delivery'))
                    <button type="button" style="font-size:11px;font-weight:600;padding:2px 8px;border-radius:9999px;border:1px solid {{ $pu->can_manage_delivery ? '#a7f3d0' : '#e5e7eb' }};background:{{ $pu->can_manage_delivery ? '#ecfdf5' : '#fff' }};color:{{ $pu->can_manage_delivery ? '#047857' : '#6b7280' }};cursor:pointer"
                      wire:click="toggleDeliveryManager({{ $pu->id }})"
                      wire:confirm="{{ $pu->can_manage_delivery ? 'Revoke' : 'Grant' }} FTP management for this portal user?"
                      title="Whether this user can manage the client's FTP channel from the portal">
                      {{ $pu->can_manage_delivery ? '✓ FTP manager' : 'FTP manager' }}
                    </button>
                  @endif
                </div>
                <div style="display:flex;gap:6px;padding:6px 0 10px;flex-wrap:wrap">
                  @if($puStatus === 'active')
                    <select class="select-input" style="font-size:12px;padding:4px 8px;width:auto"
                      wire:change="updatePortalUserRole({{ $pu->id }}, $event.target.value)">
                      <option value="">Change role…</option>
                      @foreach($this->clientRoles as $rId => $rName)
                        <option value="{{ $rId }}" {{ $pu->client_role_id == $rId ? 'selected' : '' }}>{{ $rName }}</option>
                      @endforeach
                    </select>
                    <button type="button" class="btn btn-outline btn-sm" style="font-size:12px;color:var(--crimson-dark,#d13438);border-color:#f0c9ca"
                      wire:click="deactivatePortalUser({{ $pu->id }})"
                      wire:confirm="Deactivate this portal user? They will lose access immediately.">Deactivate</button>
                  @elseif($puStatus === 'invited')
                    <button type="button" class="btn btn-outline btn-sm" style="font-size:12px"
                      wire:click="resendPortalInvite({{ $pu->id }})">Resend invite</button>
                    <button type="button" class="btn btn-outline btn-sm" style="font-size:12px;color:var(--crimson-dark,#d13438);border-color:#f0c9ca"
                      wire:click="deactivatePortalUser({{ $pu->id }})"
                      wire:confirm="Deactivate this portal user? They will lose access immediately.">Deactivate</button>
                  @else
                    <button type="button" class="btn btn-primary btn-sm" style="font-size:12px"
                      wire:click="reactivatePortalUser({{ $pu->id }})">Reactivate</button>
                  @endif
                </div>
              @endforeach
            @endif
            <div style="margin-top:12px">
              <button type="button" class="btn btn-outline btn-sm" wire:click="openPortalInviteModal">
                <svg viewBox="0 0 24 24" fill="none" stroke-width="2" stroke-linecap="round" style="width:14px;height:14px;vertical-align:-2px"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Invite portal user
              </button>
            </div>
          </div>
        @endif
      </div>
    @endif
  </aside>
