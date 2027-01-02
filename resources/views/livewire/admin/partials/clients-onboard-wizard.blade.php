  {{-- 3-Step Onboard Wizard Modal --}}
  <div class="modal-overlay {{ $showOnboardModal ? 'open' : '' }}" id="wizOverlay">
    <div class="modal modal-lg">
      <div class="mo-head">
        <div class="mo-title">Onboard new client</div>
        <button type="button" class="mo-close" wire:click="closeOnboard" aria-label="Close onboard wizard">✕</button>
      </div>
      <div class="wiz-steps" id="wizSteps">
        <div class="wiz-step {{ $wizStep === 1 ? 'active' : ($wizStep > 1 ? 'done' : '') }}" data-ws="1">1 · Details</div>
        <div class="wiz-step {{ $wizStep === 2 ? 'active' : ($wizStep > 2 ? 'done' : '') }}" data-ws="2">2 · Package &amp; channels</div>
        <div class="wiz-step {{ $wizStep === 3 ? 'active' : '' }}" data-ws="3">3 · Review &amp; activate</div>
      </div>
      <div class="mo-body">
        {{-- Step 1 Details --}}
        <div class="wiz-pane {{ $wizStep === 1 ? 'active' : '' }}" data-wp="1">
          <div class="field">
            <label class="field-label">Organisation name <span class="req">*</span></label>
            <input class="text-input" wire:model="wName" id="wName" placeholder="e.g. The Daily Ittefaq">
            @error('wName') <span class="text-xs text-crimson">{{ $message }}</span> @enderror
          </div>
          <div class="chan-2col">
            <div class="field">
              <label class="field-label">Type</label>
              <select class="select-input" wire:model="wType" id="wType" style="width:100%">
                <option value="National daily">National daily</option>
                <option value="English daily">English daily</option>
                <option value="Online portal">Online portal</option>
                <option value="TV channel">TV channel</option>
                <option value="Radio">Radio</option>
                <option value="Magazine">Magazine</option>
              </select>
            </div>
            <div class="field">
              <label class="field-label">City</label>
              <input class="text-input" wire:model="wCity" id="wCity" placeholder="Dhaka">
            </div>
          </div>
          <div class="chan-2col" style="margin-bottom:0">
            <div class="field" style="margin-bottom:0">
              <label class="field-label">Primary contact</label>
              <input class="text-input" wire:model="wContact" id="wContact" placeholder="Desk editor name">
            </div>
            <div class="field" style="margin-bottom:0">
              <label class="field-label">Contact email <span class="req">*</span></label>
              <input class="text-input" type="email" wire:model="wEmail" id="wEmail" placeholder="newsdesk@example.com">
              @error('wEmail') <span class="text-xs text-crimson">{{ $message }}</span> @enderror
            </div>
          </div>
        </div>

        {{-- Step 2 Package & channels --}}
        <div class="wiz-pane {{ $wizStep === 2 ? 'active' : '' }}" data-wp="2">
          <div class="field">
            <label class="field-label">Subscription package</label>
            <div id="wPkgs">
              <label class="pkg-opt {{ $wPackage === 'Premium Wire + Media' ? 'sel' : '' }}">
                <input type="radio" wire:model="wPackage" value="Premium Wire + Media" name="wpkg">
                <span>
                  <span class="pn">Premium Wire + Media</span>
                  <span class="pd" style="display:block">Full wire + photos/videos + priority support</span>
                </span>
                <span class="pp">৳85k/mo</span>
              </label>
              <label class="pkg-opt {{ $wPackage === 'Standard Wire' ? 'sel' : '' }}">
                <input type="radio" wire:model="wPackage" value="Standard Wire" name="wpkg">
                <span>
                  <span class="pn">Standard Wire</span>
                  <span class="pd" style="display:block">Full text wire + 200 photos/mo</span>
                </span>
                <span class="pp">৳45k/mo</span>
              </label>
              <label class="pkg-opt {{ $wPackage === 'Basic Headlines' ? 'sel' : '' }}">
                <input type="radio" wire:model="wPackage" value="Basic Headlines" name="wpkg">
                <span>
                  <span class="pn">Basic Headlines</span>
                  <span class="pd" style="display:block">Headlines + briefs only, no media</span>
                </span>
                <span class="pp">৳18k/mo</span>
              </label>
            </div>
          </div>
          <div class="field">
            <label class="field-label">Add-ons</label>
            <label class="addon-check">
              <input type="checkbox" wire:model="wAddons" value="AP World pack">
              AP World pack (photos + world wire)
              <span class="ap">+৳30k/mo</span>
            </label>
            <label class="addon-check">
              <input type="checkbox" wire:model="wAddons" value="Bangla service">
              Bangla service
              <span class="ap">+৳20k/mo</span>
            </label>
          </div>
          <div class="field" style="margin-bottom:0">
            <label class="field-label">Delivery channels</label>
            <label class="addon-check">
              <input type="checkbox" checked disabled>
              Client portal dashboard <span class="ap">always included</span>
            </label>
            <label class="addon-check">
              <input type="checkbox" wire:model="wChannels" value="email">
              Email alerts
            </label>
            @if(config('unb.features.ftp_delivery'))
            <label class="addon-check">
              <input type="checkbox" wire:model="wChannels" value="ftp">
              FTP / SFTP auto-push
            </label>
            @endif
            <label class="addon-check" style="margin-bottom:0">
              <input type="checkbox" wire:model="wChannels" value="api">
              API access
            </label>
          </div>
        </div>

        {{-- Step 3 Review & activate --}}
        <div class="wiz-pane {{ $wizStep === 3 ? 'active' : '' }}" data-wp="3">
          <div class="field-hint" style="margin-bottom:13px">
            Review the setup. Activating creates the portal account, provisions selected channels, and emails credentials to the client contact.
          </div>
          <div class="wiz-review" id="wizReview">
            <div class="dr-kv"><span class="k">Organisation</span><span class="v">{{ $wName ?: '—' }}</span></div>
            <div class="dr-kv"><span class="k">Type / city</span><span class="v">{{ $wType }} · {{ $wCity ?: 'Dhaka' }}</span></div>
            <div class="dr-kv"><span class="k">Contact</span><span class="v">{{ $wContact ?: '—' }} · {{ $wEmail ?: '—' }}</span></div>
            <div class="dr-kv"><span class="k">Package</span><span class="v">{{ $wPackage }}{{ !empty($wAddons) ? ' + ' . implode(', ', $wAddons) : '' }}</span></div>
            <div class="dr-kv">
              <span class="k">Channels</span>
              <span class="v">
                @php
                  $wizChans = ['Portal'];
                  if (in_array('email', $wChannels)) $wizChans[] = 'Email';
                  if (config('unb.features.ftp_delivery') && in_array('ftp', $wChannels)) $wizChans[] = 'FTP/SFTP';
                  if (in_array('api', $wChannels)) $wizChans[] = 'API';
                @endphp
                {{ implode(' · ', $wizChans) }}
              </span>
            </div>
          </div>
        </div>
      </div>

      <div class="mo-actions">
        <button type="button" class="btn btn-outline" wire:click="wizBack" id="wizBack" style="{{ $wizStep > 1 ? 'visibility:visible' : 'visibility:hidden' }}">← Back</button>
        @if($wizStep < 3)
          <button type="button" class="btn btn-navy" wire:click="wizNext" id="wizNext">Continue →</button>
        @else
          <button type="button" class="btn btn-primary" wire:click="activateClient" id="wizActivate">Activate client</button>
        @endif
      </div>
    </div>
  </div>
