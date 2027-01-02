  {{-- Pause Modal --}}
  <div class="modal-overlay {{ $showPauseModal ? 'open' : '' }}" id="pauseOverlay">
    <div class="modal">
      <div class="mo-head">
        <div class="mo-title">Pause client</div>
        <button type="button" class="mo-close" wire:click="$set('showPauseModal', false)" aria-label="Close pause dialog">✕</button>
      </div>
      <div class="mo-body">
        <div class="field-hint" style="margin-bottom:14px">
          Deliveries to <b>{{ $pauseClient?->name ?? 'Client' }}</b> will be held (queued, not sent) until you resume. Portal login stays active but the wire stops updating.
        </div>
        <div class="field">
          <label class="field-label">Reason <span class="req">*</span></label>
          <select class="select-input" wire:model="pauseReason" id="pauseReason" style="width:100%">
            <option value="Payment hold">Payment hold</option>
            <option value="Client requested">Client requested</option>
            <option value="Technical issue on client side">Technical issue on client side</option>
            <option value="Contract renegotiation">Contract renegotiation</option>
            <option value="Other">Other</option>
          </select>
        </div>
        <div class="field">
          <label class="field-label">Internal note</label>
          <textarea class="text-area" wire:model="pauseNote" id="pauseNote" placeholder="e.g. — Accounts following up on July invoice…"></textarea>
        </div>
        <div class="field" style="margin-bottom:0">
          <label class="field-label">Auto-resume on (optional)</label>
          <input class="text-input" type="date" wire:model="pauseResumeDate" id="pauseResume">
        </div>
      </div>
      <div class="mo-actions">
        <button type="button" class="btn btn-outline" wire:click="$set('showPauseModal', false)">Cancel</button>
        <button type="button" class="btn btn-primary" wire:click="confirmPause" id="pauseConfirm">Pause deliveries</button>
      </div>
    </div>
  </div>

  {{-- Deactivate Modal --}}
  <div class="modal-overlay {{ $showDeactModal ? 'open' : '' }}" id="deactOverlay">
    <div class="modal">
      <div class="mo-head">
        <div class="mo-title">Deactivate client</div>
        <button type="button" class="mo-close" wire:click="$set('showDeactModal', false)" aria-label="Close deactivate dialog">✕</button>
      </div>
      <div class="mo-body">
        <div class="field-hint" style="margin-bottom:14px">
          This offboards <b>{{ $deactivateClient?->name ?? 'Client' }}</b>: portal access revoked, all channels stopped, API keys invalidated. Download history and invoices are kept for records. You can reactivate later.
        </div>
        <label class="addon-check" style="font-weight:600">
          <input type="checkbox" wire:model.live="deactConfirmed" id="deactCheck">
          I understand — deactivate this client
        </label>
      </div>
      <div class="mo-actions">
        <button type="button" class="btn btn-outline" wire:click="$set('showDeactModal', false)">Cancel</button>
        <button type="button" class="btn btn-primary" wire:click="confirmDeactivate" id="deactConfirm" {{ ! $deactConfirmed ? 'disabled' : '' }}>Deactivate</button>
      </div>
    </div>
  </div>

  {{-- Portal Invite Modal --}}
  <div class="modal-overlay {{ $showPortalInviteModal ? 'open' : '' }}" id="portalInviteOverlay">
    <div class="modal">
      <div class="mo-head">
        <div class="mo-title">Invite portal user</div>
        <button type="button" class="mo-close" wire:click="closePortalInviteModal" aria-label="Close invite dialog">✕</button>
      </div>
      <div class="mo-body">
        <div class="field-hint" style="margin-bottom:14px">
          Send an invitation to access the UNB Wire portal for <b>{{ $selected?->name ?? 'this client' }}</b>. They will receive login credentials by email.
        </div>
        <div class="field">
          <label class="field-label">Name <span class="req">*</span></label>
          <input class="text-input" wire:model="portalInviteName" id="portalInviteName" placeholder="Full name">
          @error('portalInviteName') <span class="text-xs text-crimson">{{ $message }}</span> @enderror
        </div>
        <div class="field">
          <label class="field-label">Email <span class="req">*</span></label>
          <input class="text-input" type="email" wire:model="portalInviteEmail" id="portalInviteEmail" placeholder="user@example.com">
          @error('portalInviteEmail') <span class="text-xs text-crimson">{{ $message }}</span> @enderror
        </div>
        <div class="field" style="margin-bottom:0">
          <label class="field-label">Client role</label>
          <select class="select-input" wire:model="portalInviteRoleId" id="portalInviteRole" style="width:100%">
            <option value="">— No role —</option>
            @foreach($this->clientRoles as $rId => $rName)
              <option value="{{ $rId }}">{{ $rName }}</option>
            @endforeach
          </select>
        </div>
      </div>
      <div class="mo-actions">
        <button type="button" class="btn btn-outline" wire:click="closePortalInviteModal">Cancel</button>
        <button type="button" class="btn btn-primary" wire:click="invitePortalUser" id="portalInviteConfirm">Send invite</button>
      </div>
    </div>
  </div>
