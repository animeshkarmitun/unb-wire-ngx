<div @keydown.escape.window="if ($wire.selectedId) { $wire.set('selectedId', null); }" x-data="{
    dragDepth: 0,
    zipping: false,
    toastMsg: '',
    toastTimer: null,
    showToast(msg) {
        this.toastMsg = msg;
        clearTimeout(this.toastTimer);
        this.toastTimer = setTimeout(() => { this.toastMsg = ''; }, 2600);
    },
}"
@toast.window="showToast($event.detail.message)"
@dragenter.window="dragDepth++;"
@dragleave.window="if (!$event.relatedTarget) { dragDepth = 0; } else { dragDepth = Math.max(0, dragDepth - 1); }"
@dragover.prevent
@drop.prevent="dragDepth = 0; if ($event.dataTransfer.files.length) { $refs.uploadInput.files = $event.dataTransfer.files; $refs.uploadInput.dispatchEvent(new Event('change', { bubbles: true })); }"
class="relative">

    <!-- Drag & drop full-screen overlay -->
    <div x-show="dragDepth > 0" x-cloak class="dam-drop" @click.self="dragDepth = 0" @keydown.escape.window="dragDepth = 0">
        <button type="button" class="dam-drop-close" @click.stop="dragDepth = 0" aria-label="Close">✕</button>
        <div class="dam-drop-box">
            Drop photos to upload
            <span>They will land in “Needs review” for the photo editor</span>
        </div>
    </div>

            @if(count($uploadDuplicates))
                <div class="fq-batch" style="border-color:#d97706;background:#fffbeb;margin-bottom:12px">
                    <b style="color:#92400e">Possible duplicates detected - verify before publishing</b>
                    <ul style="margin:8px 0 0 16px;font-size:12px">
                        @foreach($uploadDuplicates as $dup)
                            <li>
                                {{ $dup['title'] }} — matches existing
                                <button type="button" wire:click="selectAsset({{ $dup['existing_id'] }})" style="color:#5b5fc7;background:none;border:none;cursor:pointer;text-decoration:underline">{{ $dup['existing_title'] }} #{{ $dup['existing_id'] }}</button>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <!-- Hidden file upload input -->
    <input type="file" x-ref="uploadInput" wire:model="uploads" multiple accept="image/*" class="hidden">

    <!-- Breadcrumb & Topbar -->
    <div class="breadcrumb">
        <a href="{{ route('dashboard') }}">Home</a> &nbsp;/&nbsp; UNB Photo Manager
    </div>

    <div class="topbar">
        <h1>UNB Photo Manager</h1>
        <div class="topbar-actions">
            <button wire:click="toggleUnattached" class="btn {{ $unattachedOnly ? 'btn-navy' : 'btn-outline' }}" id="unattachedBtn" aria-label="Toggle unattached photos filter">
                <svg viewBox="0 0 24 24" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/>
                    <path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>
                </svg>
                Unattached only
            </button>
            <button @click="$refs.uploadInput.click()" class="btn btn-primary" id="uploadBtn" aria-label="Upload photos">
                <svg viewBox="0 0 24 24" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                    <polyline points="17 8 12 3 7 8"/>
                    <line x1="12" y1="3" x2="12" y2="15"/>
                </svg>
                <span wire:loading.remove wire:target="uploads">Upload photos</span>
                <span wire:loading wire:target="uploads">Uploading…</span>
            </button>
        </div>
    </div>

    <!-- 7 Workflow Tabs with alert counts -->
    <div class="wf-tabs" id="wfTabs">
        @php
            $tabDefs = [
                'all' => 'All assets',
                'field' => '📥 Field intake',
                'review' => 'Needs review',
                'library' => 'In library',
                'packaged' => 'Packaged',
                'published' => 'Published',
                'embargo' => 'Embargoed',
            ];
        @endphp
        @foreach($tabDefs as $key => $label)
            <button wire:click="setTab('{{ $key }}')" class="wf-tab {{ $tab === $key ? 'active' : '' }}" data-st="{{ $key }}" aria-label="Filter by {{ $label }}">
                {{ $label }}
                <span class="n {{ (($key === 'review' || $key === 'field') && ($counts[$key] ?? 0) > 0) ? 'alert' : '' }}">
                    {{ $counts[$key] ?? 0 }}
                </span>
            </button>
        @endforeach
    </div>

    <!-- Filters Toolbar -->
    <div class="toolbar">
        <input wire:model.live.debounce.300ms="search" class="search-input" type="text" id="damSearch" placeholder="Search captions, photographers, locations, keywords…">
        
        <select wire:model.live="photographer" class="filter-select" id="damBy">
            <option value="all">All photographers</option>
            @foreach($photographersList as $pName)
                <option value="{{ $pName }}">{{ $pName }}</option>
            @endforeach
        </select>

        <select wire:model.live="category" class="filter-select" id="damCat">
            <option value="all">All categories</option>
            @foreach($categoriesList as $cName)
                <option value="{{ $cName }}">{{ $cName }}</option>
            @endforeach
        </select>

        <select wire:model.live="sort" class="filter-select" id="damSort">
            <option value="new">Newest first</option>
            <option value="dl">Most downloaded</option>
        </select>
    </div>

    <!-- Bulk Action Bar -->
    <div class="bulkbar {{ count($selectedIds) > 0 ? 'show' : '' }}" id="bulkbar">
        <span class="bulk-count" id="bulkCount">{{ count($selectedIds) }} selected</span>
        
        <button wire:click="bulkApprove" class="bulk-btn accent" id="bulkApprove" aria-label="Approve selected photos and move to library">
            <svg viewBox="0 0 24 24" fill="none" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="20 6 9 17 4 12"/>
            </svg>
            Approve → library
        </button>

        <select wire:change="bulkAssignPackage($event.target.value); $event.target.value='';" class="bulk-sel" id="bulkPkg">
            <option value="">Assign package…</option>
            <option value="Standard">Standard</option>
            <option value="Exclusive">Exclusive</option>
        </select>

        @php
            $selectedAssetsJson = [];
            if ($assets && count($selectedIds) > 0) {
                foreach ($assets as $asset) {
                    if (in_array($asset->id, $selectedIds)) {
                        $selectedAssetsJson[] = [
                            'id' => 'p' . $asset->id,
                            'title' => $asset->title,
                            'caption' => $asset->caption ?: $asset->title,
                            'photographer' => $asset->photographer?->name ?: str_replace(['Photo: ', ' / UNB'], '', $asset->credit_line),
                            'location' => $asset->location_city ?: 'Dhaka',
                        ];
                    }
                }
            }
        @endphp

        <button wire:click="downloadZip" wire:loading.attr="disabled" class="bulk-btn" id="bulkZip" aria-label="Download selected photos as ZIP">
            <svg viewBox="0 0 24 24" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                <polyline points="7 10 12 15 17 10"/>
                <line x1="12" y1="15" x2="12" y2="3"/>
            </svg>
            <span wire:loading.remove wire:target="downloadZip">ZIP</span><span wire:loading wire:target="downloadZip">Zipping...</span>
        </button>

        <button wire:click="clearSelection" class="bulk-clear" id="bulkClear" aria-label="Clear photo selection">Clear</button>
    </div>

    <!-- Main Grid + Sticky Inspector Area -->
    <div class="dam-layout {{ $selectedAssetId ? 'insp' : '' }}" id="damLayout">

        @if($tab === 'field')

            <!-- ============ Field Intake Queue View ============ -->
            <div class="w-full">
                @if(!$fieldBatches || $fieldBatches->isEmpty())
                    <div class="fq-empty">
                        <b>Queue is clear ✓</b>
                        New batches from field photographers will land here for review.
                    </div>
                @else
                    @php
                        $totalFieldPhotos = $fieldBatches->sum(fn($b) => $b->assets->count());
                    @endphp
                    <div class="fq-summary">
                        📥 <b>{{ $totalFieldPhotos }} photos</b> in <b>{{ $fieldBatches->count() }} batch{{ $fieldBatches->count() > 1 ? 'es' : '' }}</b> waiting for desk review
                        <span class="fq-live"><i></i>Watching for new uploads</span>
                    </div>

                    @foreach($fieldBatches as $batch)
                        @php
                            $uploaderName = $batch->uploader?->name ?? 'Photographer';
                            $initials = collect(explode(' ', $uploaderName))->map(fn($w) => mb_substr($w, 0, 1))->take(2)->join('');
                            $waitMinutes = $batch->submitted_at ? max(1, $batch->submitted_at->diffInMinutes(now())) : 10;
                            $waitStr = $waitMinutes >= 60 ? round($waitMinutes / 60) . ' hr' : $waitMinutes . ' min';
                            $urgencyClass = strtolower($batch->urgency) === 'urgent' ? 'urgent' : (str_contains(strtolower($batch->event_label), 'breaking') ? 'breaking' : 'normal');
                        @endphp
                        <div class="fq-batch">
                            <div class="fq-bhead">
                                <div class="fq-av">{{ strtoupper($initials) }}</div>
                                <div class="fq-who">
                                    <b>{{ $uploaderName }}</b>
                                    <span>{{ $batch->assets->first()?->location_city ?: 'Dhaka' }} · received {{ $waitStr }} ago</span>
                                </div>
                                <span class="fq-event">{{ $batch->event_label }}</span>
                                <span class="fq-urg {{ $urgencyClass }}">{{ $batch->urgency ?: 'routine' }}</span>
                                <span class="fq-wait">{{ $batch->assets->count() }} frame{{ $batch->assets->count() > 1 ? 's' : '' }}</span>
                            </div>

                            <div class="fq-photos">
                                @foreach($batch->assets as $asset)
                                    @php
                                        $grad = $asset->derivatives['grad'] ?? ('g' . (($asset->id % 8) + 1));
                                    @endphp
                                    <div class="fq-ph">
                                        @if(!empty($duplicateIds[$asset->id]))
                                            <button type="button" wire:click="selectAsset({{ $asset->id }})" title="Possible duplicate of an existing asset" style="position:absolute;top:4px;left:4px;z-index:2;background:#d97706;color:#fff;font-size:9px;font-weight:700;padding:2px 6px;border-radius:3px;border:none;cursor:pointer">Possible duplicate</button>
                                        @endif
                                        <div class="fq-thumb {{ $grad }}" @if($asset->thumbUrl()) style="background-image: url('{{ $asset->thumbUrl() }}'); background-size: cover; background-position: center;" @endif>
                                            <svg class="ph" viewBox="0 0 24 24" fill="none" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round">
                                                <rect x="3" y="3" width="18" height="18" rx="2"/>
                                                <circle cx="8.5" cy="8.5" r="1.5"/>
                                                <path d="m21 15-5-5L5 21"/>
                                            </svg>
                                            <div class="fq-pacts">
                                                <button wire:click="approveFieldAsset({{ $asset->id }})" class="fq-pact ok" title="Approve to library">
                                                    <svg viewBox="0 0 24 24" fill="none" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
                                                        <polyline points="20 6 9 17 4 12"/>
                                                    </svg>
                                                </button>
                                                <button wire:click="openModal('reject_photo', null, {{ $asset->id }})" class="fq-pact no" title="Reject with reason">
                                                    <svg viewBox="0 0 24 24" fill="none" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
                                                        <line x1="18" y1="6" x2="6" y2="18"/>
                                                        <line x1="6" y1="6" x2="18" y2="18"/>
                                                    </svg>
                                                </button>
                                            </div>
                                        </div>
                                        <div class="fq-cap">
                                            {{ $asset->caption ?: $asset->title }}
                                            <small>Photo: {{ $uploaderName }} / UNB · {{ is_array($asset->en_tags) ? implode(', ', $asset->en_tags) : ($asset->event_label ?: 'general') }}</small>
                                        </div>
                                    </div>
                                @endforeach
                            </div>

                            <div class="fq-bfoot">
                                <button wire:click="approveFieldBatch({{ $batch->id }})" class="fq-btn ok">
                                    <svg viewBox="0 0 24 24" fill="none" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                        <polyline points="20 6 9 17 4 12"/>
                                    </svg>
                                    Approve all {{ $batch->assets->count() }}
                                </button>
                                <button wire:click="openModal('reedit_batch', {{ $batch->id }})" class="fq-btn warn">
                                    ↩ Request re-edit…
                                </button>
                                <button wire:click="openModal('reject_batch', {{ $batch->id }})" class="fq-btn danger">
                                    ✕ Reject batch…
                                </button>
                            </div>
                        </div>
                    @endforeach
                @endif
            </div>

        @else
            <!-- ============ Justified Flex Grid View ============ -->
            <div class="dam-grid" id="damGrid">
                @if(!$assets || $assets->isEmpty())
                    <div class="dam-empty">
                        No assets match — adjust filters or drop photos to upload.
                    </div>
                @else
                    @foreach($assets as $asset)
                        @php
                            $r = $asset->derivatives['r'] ?? (
                                ($asset->width && $asset->height)
                                    ? round($asset->width / $asset->height, 2)
                                    : 1.5
                            );
                            $grad = $asset->derivatives['grad'] ?? ('g' . (($asset->id % 8) + 1));
                            $isSelected = in_array($asset->id, $selectedIds, true);
                            $stackCount = $asset->derivatives['stack'] ?? null;
                            $isStackCover = $stackCount && $stackCount > 0;
                            $isExpanded = $expandedStackId === $asset->id;

                            // Computed status label & color
                            if ($asset->embargo_until && $asset->embargo_until->isFuture()) {
                                $statusLabel = 'Embargoed';
                                $statusColor = '#16204a';
                            } elseif ($asset->stories->where('status', 'published')->count() > 0) {
                                $statusLabel = 'Published';
                                $statusColor = '#16a34a';
                            } elseif ($asset->packages->count() > 0) {
                                $statusLabel = 'Packaged';
                                $statusColor = '#7c3aed';
                            } elseif ($asset->status === 'field' || !$asset->approved_at) {
                                $statusLabel = 'Needs review';
                                $statusColor = '#f0a832';
                            } else {
                                $statusLabel = 'In library';
                                $statusColor = '#3b6fe0';
                            }
                        @endphp

                        <!-- Main Item -->
                        <div wire:click="selectAsset({{ $asset->id }})"
                             class="dam-item {{ $isSelected ? 'selected' : '' }}"
                             style="--r: {{ $r }};"
                             title="{{ $asset->caption ?: $asset->title }}">
                            
                            <div class="dam-thumb {{ $grad }}" @if($asset->thumbUrl()) style="background-image: url('{{ $asset->thumbUrl() }}'); background-size: cover; background-position: center;" @endif>
                                <svg class="ph" viewBox="0 0 24 24" fill="none" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="3" y="3" width="18" height="18" rx="2"/>
                                    <circle cx="8.5" cy="8.5" r="1.5"/>
                                    <path d="m21 15-5-5L5 21"/>
                                </svg>
                            </div>

                            <input type="checkbox"
                                   @checked($isSelected)
                                   wire:click.stop="toggleSelect({{ $asset->id }})"
                                   class="dam-check">

                            @if($isStackCover)
                                <button wire:click.stop="toggleStack({{ $asset->id }})"
                                        class="dam-stack-badge"
                                        style="{{ $isExpanded ? 'top:auto;bottom:8px;' : '' }}">
                                    {{ $isExpanded ? 'Collapse ▴' : '▤ +' . $stackCount }}
                                </button>
                            @else
                                <span class="dam-status" style="background: {{ $statusColor }};">
                                    {{ $statusLabel }}
                                </span>
                            @endif

                            @if($asset->kind === 'video')
                                <span class="dam-vid">
                                    <svg viewBox="0 0 24 24"><polygon points="7 4 20 12 7 20 7 4"/></svg>
                                    {{ $asset->duration_ms ? sprintf('%02d:%02d', floor($asset->duration_ms / 60000), floor(($asset->duration_ms % 60000) / 1000)) : '00:48' }}
                                </span>
                            @endif

                            <div class="dam-overlay">
                                {{ $asset->caption ?: $asset->title }}
                            </div>
                        </div>

                        <!-- Expanded Burst Stack Child Frames -->
                        @if($isExpanded && $stackCount)
                            @for($frame = 2; $frame <= min(12, $stackCount + 1); $frame++)
                                @php
                                    $childR = [1.5, 1.33, 1.78, 1.5, 0.8][($frame - 1) % 5];
                                    $childGrad = 'g' . (($frame % 8) + 1);
                                @endphp
                                <div wire:click.stop="setStackCover({{ $asset->id }}, {{ $frame }})"
                                     class="dam-item in-stack"
                                     style="--r: {{ $childR }};"
                                     title="{{ $asset->caption }} — frame {{ $frame }} (Click to set as cover)">
                                    <div class="dam-thumb {{ $childGrad }}" @if($asset->thumbUrl()) style="background-image: url('{{ $asset->thumbUrl() }}'); background-size: cover; background-position: center;" @endif>
                                        <svg class="ph" viewBox="0 0 24 24" fill="none" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round">
                                            <rect x="3" y="3" width="18" height="18" rx="2"/>
                                            <circle cx="8.5" cy="8.5" r="1.5"/>
                                            <path d="m21 15-5-5L5 21"/>
                                        </svg>
                                    </div>
                                    <span class="dam-status" style="background: rgba(15,23,48,0.75);">
                                        Frame {{ $frame }}
                                    </span>
                                    <div class="dam-overlay">
                                        {{ $asset->caption }} — frame {{ $frame }} (Click to set as cover)
                                    </div>
                                </div>
                            @endfor
                        @endif

                    @endforeach
                @endif
            </div>

            <!-- Custom Pagination -->
            @if($assets && $assets->hasPages())
                <div class="mt-4">
                    {{ $assets->links() }}
                </div>
            @endif
        @endif

        <!-- ============ Sticky Inspector Panel ============ -->
        @if($selected)
            @php
                $selGrad = $selected->derivatives['grad'] ?? ('g' . (($selected->id % 8) + 1));
                if ($selected->embargo_until && $selected->embargo_until->isFuture()) {
                    $selStatusLabel = 'Embargoed';
                    $selStatusColor = '#16204a';
                } elseif ($selected->stories->where('status', 'published')->count() > 0) {
                    $selStatusLabel = 'Published';
                    $selStatusColor = '#16a34a';
                } elseif ($selected->packages->count() > 0) {
                    $selStatusLabel = 'Packaged';
                    $selStatusColor = '#7c3aed';
                } elseif ($selected->status === 'field' || !$selected->approved_at) {
                    $selStatusLabel = 'Needs review';
                    $selStatusColor = '#f0a832';
                } else {
                    $selStatusLabel = 'In library';
                    $selStatusColor = '#3b6fe0';
                }
            @endphp
            <aside class="insp-panel" id="inspPanel">
                <div class="insp-head">
                    <div class="insp-title">Asset details</div>
                    <button wire:click="closeInspector" class="insp-close" id="inspClose">✕</button>
                </div>

                <div class="insp-preview {{ $selGrad }}">
                    <svg class="ph" viewBox="0 0 24 24" fill="none" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="3" y="3" width="18" height="18" rx="2"/>
                        <circle cx="8.5" cy="8.5" r="1.5"/>
                        <path d="m21 15-5-5L5 21"/>
                    </svg>
                </div>

                <div class="insp-body">
                    <div class="insp-status-row">
                        <span class="status-pill" style="background: {{ $selStatusColor }};">
                            {{ $selStatusLabel }}
                        </span>
                        @if($selected->embargo_until && $selected->embargo_until->isFuture())
                            <span style="font-size:11.5px;color:var(--muted)">
                                ⏱ lifts {{ $selected->embargo_until->format('M j, g:i A') }}
                            </span>
                        @endif
                    </div>

                    <div class="f-group">
                        <label class="f-label">Caption</label>
                        <textarea wire:model.defer="inspCaption" class="f-ta" id="iCap"></textarea>
                    </div>

                    <div class="f-row">
                        <div class="f-group">
                            <label class="f-label">Photographer</label>
                            <input wire:model.defer="inspPhotographer" class="f-inp" id="iBy">
                        </div>
                        <div class="f-group">
                            <label class="f-label">Location</label>
                            <input wire:model.defer="inspLocation" class="f-inp" id="iLoc">
                        </div>
                        <div class="f-group">
                            <label class="f-label">Embargo until (client hold)</label>
                            <input type="datetime-local" wire:model.defer="inspEmbargo" class="f-inp" id="iEmbargo">
                        </div>
                    </div>

                    <div class="f-group">
                        <label class="f-label">Keywords (IPTC)</label>
                        <input wire:model.defer="inspKeywords" class="f-inp" id="iKw">
                    </div>

                    <div class="f-group">
                        <label class="f-label">Package</label>
                        <select wire:model.defer="inspPackage" class="f-sel" id="iPkg">
                            <option value="—">—</option>
                            <option value="Standard">Standard</option>
                            <option value="Exclusive">Exclusive</option>
                        </select>
                    </div>

                    <div class="f-group">
                        <label class="f-label">Attached story</label>
                        @if($selected->stories->isNotEmpty())
                            @foreach($selected->stories as $story)
                                <a class="story-link" href="{{ route('admin.news', 'en') }}">
                                    📰 {{ $story->headline }}
                                </a>
                            @endforeach
                        @else
                            <div class="story-none">Not attached to any story yet</div>
                            <div style="display:flex;gap:7px;">
                                <input wire:model.defer="inspStoryInput" class="f-inp" id="iStory" placeholder="Paste story title or ID…">
                                <button wire:click="linkAssetStory" class="btn btn-outline sm" id="iLink">Link</button>
                            </div>
                        @endif
                    </div>

                    <div class="f-group">
                        <label class="f-label">Stored formats</label>
                        <div class="usage-box" style="display:flex;flex-direction:column;gap:6px;font-size:12px;">
                            <div style="display:flex;justify-content:space-between;align-items:center;">
                                <span><b>Original</b> ({{ strtoupper(pathinfo((string) $selected->original_path, PATHINFO_EXTENSION) ?: ($selected->mime ?: 'FILE')) }})</span>
                                @if($selected->staffUrl('original'))
                                    <a href="{{ $selected->staffUrl('original') }}" target="_blank" style="color:var(--blue);font-weight:600;text-decoration:none;">Open original ↗</a>
                                @endif
                            </div>
                            <div style="display:flex;justify-content:space-between;align-items:center;">
                                <span><b>WebP version</b> ({{ !empty($selected->derivatives['webp']) ? 'Ready' : ($selected->mime === 'image/webp' ? 'Native WebP' : 'Generating…') }})</span>
                                @if(!empty($selected->derivatives['webp']) && $selected->staffUrl('webp'))
                                    <a href="{{ $selected->staffUrl('webp') }}" target="_blank" style="color:var(--green);font-weight:600;text-decoration:none;">Open WebP ↗</a>
                                @elseif($selected->mime === 'image/webp' && $selected->staffUrl('original'))
                                    <a href="{{ $selected->staffUrl('original') }}" target="_blank" style="color:var(--green);font-weight:600;text-decoration:none;">Open WebP ↗</a>
                                @endif
                            </div>
                        </div>
                    </div>

                    <div class="f-group">
                        <label class="f-label">Client usage</label>
                        <div class="usage-box">
                            <div class="usage-total">
                                {{ $selected->download_count }} downloads <span>all time</span>
                            </div>
                            @php
                                $clientsList = $clientUsage;
                            @endphp
                            @if(count($clientUsage) > 0)
                                @foreach($clientsList as $c)
                                    @if($c[1] > 0)
                                        <div class="client-row">
                                            <span>{{ $c[0] }}</span>
                                            <b>{{ $c[1] }}</b>
                                        </div>
                                    @endif
                                @endforeach
                            @else
                                <div style="font-size:12px;color:var(--muted-2)">
                                    {{ $selected->download_count > 0 ? 'Historical downloads recorded — client breakdown unavailable.' : 'No client downloads yet' }}
                                </div>
                            @endif
                        </div>
                    </div>

                    <div class="f-group">
                        <label class="f-label">AI suggestions</label>
                        <button type="button" wire:click="suggestAiMetadata" class="btn btn-outline btn-sm" id="iAiSuggest" wire:loading.attr="disabled">Suggest with AI</button>
                        @if(count($aiSuggestions))
                            <div style="margin-top:8px;font-size:12px">
                                @if(!empty($aiSuggestions['caption']))
                                    <div><b>Caption:</b> {{ $aiSuggestions['caption'] }} <button type="button" class="aid-use" wire:click="applyAiSuggestion('caption')">Use</button></div>
                                @endif
                                @if(!empty($aiSuggestions['tags']))
                                    <div style="margin-top:6px"><b>Tags:</b> @foreach($aiSuggestions['tags'] as $t)<span class="tag-chip" style="cursor:default">#{{ $t }}</span> @endforeach <button type="button" class="aid-use" wire:click="applyAiSuggestion('tags')">Use</button></div>
                                @endif
                            </div>
                        @endif
                    </div>

                    <div class="insp-actions">
                        @if($selected->status === 'field' || !$selected->approved_at)
                            <button wire:click="approveInspected" class="btn btn-navy" id="iApprove">
                                ✓ Approve → library
                            </button>
                        @endif
                        <button wire:click="saveAssetMetadata" class="btn btn-primary" id="iSave" wire:loading.attr="disabled">
                          <span wire:loading.remove wire:target="saveAssetMetadata">Save changes</span>
                          <span wire:loading wire:target="saveAssetMetadata">Saving…</span>
                        </button>
                    </div>
                </div>
            </aside>
        @endif

    </div>

    <!-- ============ 460px Field Intake Decision Modal ============ -->
    @if($modalOpen)
        <div class="fq-overlay open" id="fqOverlay">
            <div class="fq-modal">
                <div class="fq-mhead">
                    <div class="fq-mtitle" id="fqTitle">{{ $modalTitle }}</div>
                    <button wire:click="closeModal" class="insp-close" id="fqClose">✕</button>
                </div>
                <div class="fq-mbody">
                    <div id="fqReasons">
                        @php
                            $reasons = str_contains($modalType, 'reedit') ? [
                                'Captions need names / places filled in',
                                'Crop tighter on the lead frames',
                                'Exposure or color needs correction',
                                'Remove banner / watermark visible in frame',
                            ] : [
                                'Out of focus / soft at full size',
                                'Duplicate of frames already in the library',
                                'Weak composition — not publishable',
                                'Caption inaccurate or names missing',
                            ];
                        @endphp
                        @foreach($reasons as $idx => $r)
                            <label class="fq-reason {{ $selectedReason === $r ? 'sel' : '' }}">
                                <input type="radio" wire:model.live="selectedReason" name="fqReason" value="{{ $r }}">
                                <span>{{ $r }}</span>
                            </label>
                        @endforeach
                    </div>

                    <div class="f-group" style="margin-bottom:0;margin-top:14px;">
                        <label class="f-label">Note to photographer (optional)</label>
                        <textarea wire:model.defer="reasonNote" class="f-ta" id="fqNote" placeholder="Anything specific to fix or know…"></textarea>
                    </div>
                </div>
                <div class="fq-mfoot">
                    <button wire:click="closeModal" class="btn btn-outline" id="fqCancel">Cancel</button>
                    <button wire:click="confirmModalAction" class="btn btn-primary" id="fqConfirm">Confirm</button>
                </div>
            </div>
        </div>
    @endif

    <!-- Toast Component -->
    <div x-show="toastMsg" x-cloak class="toast-msg show" x-text="toastMsg"></div>

</div>
