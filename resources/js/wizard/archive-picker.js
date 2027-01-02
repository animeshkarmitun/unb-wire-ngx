/**
 * Featured image drag & drop, photo archive picker modal,
 * Cropper.js edit media modal, and SortableJS reorder grid.
 */

const GRAD_COLORS = {
  g1: ['#3b6fe0', '#16204a'], g2: ['#e5484d', '#7a1f2b'], g3: ['#16a34a', '#0b3d24'],
  g4: ['#f0a832', '#8a5410'], g5: ['#7c3aed', '#2e1065'], g6: ['#0ea5e9', '#0c4a6e'],
  g7: ['#db2777', '#831843'], g8: ['#64748b', '#1e293b']
};

function gradientImage(grad, w, h) {
  w = w || 800;
  h = h || 500;
  const c = document.createElement('canvas');
  c.width = w;
  c.height = h;
  const ctx = c.getContext('2d');
  const cols = GRAD_COLORS[grad] || GRAD_COLORS.g1;
  const g = ctx.createLinearGradient(0, 0, w, h);
  g.addColorStop(0, cols[0]);
  g.addColorStop(1, cols[1]);
  ctx.fillStyle = g;
  ctx.fillRect(0, 0, w, h);
  return c.toDataURL('image/jpeg', 0.92);
}

function cardRecord(c) {
  return {
    id: String(c.dataset.id),
    cap: c.dataset.cap,
    kind: c.dataset.type || 'photo',
    src: c.dataset.src || null
  };
}

export function initArchivePicker(ctx) {
  const { esc, miniToast, getWireComponent, state, signal, syncPreview, scheduleAutosave } = ctx;

  // Featured image drag & drop
  const featuredPreview = document.getElementById('featuredPreview');
  const fileInput = document.getElementById('fileInput');
  if (featuredPreview && fileInput) {
    ['dragenter', 'dragover'].forEach(ev =>
      featuredPreview.addEventListener(ev, e => {
        e.preventDefault();
        if (featuredPreview.classList.contains('has-photo')) return;
        featuredPreview.classList.add('drag');
      }));
    ['dragleave', 'drop'].forEach(ev =>
      featuredPreview.addEventListener(ev, e => {
        e.preventDefault();
        featuredPreview.classList.remove('drag');
      }));
    featuredPreview.addEventListener('drop', e => {
      e.preventDefault();
      const files = e.dataTransfer && e.dataTransfer.files;
      if (!files || !files.length || featuredPreview.classList.contains('has-photo')) return;
      const img = [...files].find(f => f.type.startsWith('image/'));
      if (!img) {
        miniToast('Featured image needs a JPG / PNG / WEBP file');
        return;
      }
      const dt = new DataTransfer();
      dt.items.add(img);
      fileInput.files = dt.files;
      const wc = getWireComponent();
      if (wc) wc.uploadMode = 'featured';
      fileInput.dispatchEvent(new Event('change', { bubbles: true }));
    });
    featuredPreview.addEventListener('click', () => {
      if (featuredPreview.classList.contains('has-photo')) return;
      const wc = getWireComponent();
      if (wc) wc.uploadMode = 'featured';
      fileInput.click();
    });
  }

  // Photo Archive Modal
  const mediaOverlay = document.getElementById('mediaOverlay');
  const insertPhoto = document.getElementById('insertPhoto');
  const selectedCount = document.getElementById('selectedCount');
  let archiveMode = 'featured';
  let inlineCursor = null;

  function openArchiveModal(mode) {
    archiveMode = mode;
    if (mode === 'inline' && state.quill) {
      inlineCursor = (state.quill.getSelection(true) || {}).index ?? state.quill.getLength();
      if (insertPhoto) insertPhoto.textContent = 'Insert inline';
    } else if (insertPhoto) {
      inlineCursor = null;
      insertPhoto.textContent = 'Insert photo';
    }
    document.querySelectorAll('.photo-card').forEach(c => c.classList.remove('selected'));
    if (selectedCount) selectedCount.textContent = 'No photo selected';
    if (insertPhoto) insertPhoto.disabled = true;
    mediaOverlay?.classList.add('open');
  }

  function applyArchiveSelection(recs) {
    const wireComponent = getWireComponent();

    if (archiveMode === 'featured') {
      const rec = recs[0];
      const id = +rec.id;
      const cap = rec.cap;
      const src = rec.src;
      const fp = document.getElementById('featuredPreview');
      if (fp) {
        fp.className = 'featured-preview has-photo';
        if (src) {
          fp.innerHTML = '<div class="fp-photo g' + ((id % 8) + 1) + '"><img src="' + esc(src) + '" alt="' + esc(cap) + '" style="width:100%;height:100%;object-fit:cover;border-radius:inherit"></div><div class="fp-cap">' + esc(cap) + '</div>';
        } else {
          fp.innerHTML = '<div class="fp-photo g' + ((id % 8) + 1) + '"><svg viewBox="0 0 24 24" fill="none" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/></svg></div><div class="fp-cap">' + esc(cap) + '</div>';
        }
      }
      if (wireComponent) wireComponent.setFeatured(id, cap, src);
    } else if (archiveMode === 'inline') {
      const rec = recs[0];
      const id = +rec.id;
      const cap = rec.cap;
      const kind = rec.kind || 'photo';
      const src = rec.src;
      if (state.quill && src) {
        const at = inlineCursor != null ? inlineCursor : state.quill.getLength();
        state.quill.insertEmbed(at, 'image', src, 'user');
        state.quill.setSelection(at + 1, 0, 'silent');
        state.quill.root.querySelectorAll('img').forEach(im => {
          if (im.getAttribute('src') === src && !im.getAttribute('data-media-id')) {
            im.setAttribute('data-media-id', String(id));
            im.setAttribute('alt', cap || 'Inline photo');
          }
        });
        if (wireComponent) wireComponent.syncBody(state.quill.root.innerHTML);
        syncPreview();
        scheduleAutosave();
        if (wireComponent) wireComponent.attachInline(id, cap, kind, src);
      } else if (wireComponent) {
        wireComponent.attachInline(id, cap, kind, src);
        miniToast('That item has no image file yet — it was attached without an inline preview');
      }
    } else {
      recs.forEach(rec => {
        if (wireComponent) wireComponent.toggleMedia(+rec.id, rec.cap, rec.kind || 'photo', rec.src);
      });
    }
  }

  document.addEventListener('click', (e) => {
    const openArchiveBtn = e.target.closest('#openArchive');
    if (openArchiveBtn) {
      openArchiveModal('featured');
      return;
    }

    const quickArchiveBtn = e.target.closest('.js-open-archive');
    if (quickArchiveBtn) {
      openArchiveModal(quickArchiveBtn.dataset.archiveMode || 'featured');
      return;
    }

    const openAttachBtn = e.target.closest('#openAttachArchive');
    if (openAttachBtn) {
      openArchiveModal('attach');
      return;
    }

    const closeBtn = e.target.closest('#closeModal') || e.target.closest('#cancelModal');
    if (closeBtn) {
      mediaOverlay?.classList.remove('open');
      return;
    }

    const card = e.target.closest('.photo-card');
    if (card) {
      if (archiveMode === 'featured' || archiveMode === 'inline') {
        document.querySelectorAll('.photo-card').forEach(c => c.classList.remove('selected'));
        card.classList.add('selected');
      } else {
        card.classList.toggle('selected');
      }
      const sel = document.querySelectorAll('.photo-card.selected');
      if (selectedCount) selectedCount.textContent = sel.length ? sel.length + ' item(s) selected' : 'No photo selected';
      const insBtn = document.getElementById('insertPhoto');
      if (insBtn) insBtn.disabled = !sel.length;
      return;
    }

    const insertBtn = e.target.closest('#insertPhoto');
    if (insertBtn) {
      const sel = [...document.querySelectorAll('.photo-card.selected')];
      if (!sel.length) return;
      applyArchiveSelection(sel.map(cardRecord));
      mediaOverlay?.classList.remove('open');
    }
  }, { signal });

  ctx.applyArchiveSelection = applyArchiveSelection;
  if (window.Livewire && !window.__addNewsArchiveListenerBound) {
    window.__addNewsArchiveListenerBound = true;
    window.Livewire.on('archive-uploaded', (e) => {
      if (!e || !e.id) return;
      window.__addNewsActiveCtx?.applyArchiveSelection?.([{ id: String(e.id), cap: e.cap, kind: e.kind, src: e.src }]);
      document.getElementById('mediaOverlay')?.classList.remove('open');
      miniToast('Uploaded from your computer');
    });
  }

  // Edit Media Modal & Cropper.js
  const editOverlay = document.getElementById('editOverlay');
  const editCaption = document.getElementById('editCaption');
  const editRights = document.getElementById('editRights');
  const editMeta = document.getElementById('editMeta');
  const editStage = document.getElementById('editStage');
  let cropper = null;
  let editIndex = -1;
  let flipX = 1;

  function openEditModal(idx) {
    const wc = getWireComponent();
    if (!wc) return;
    const media = wc.get('attachedMedia');
    if (!media || !media[idx]) return;
    const item = media[idx];
    editIndex = idx;
    flipX = 1;

    if (editCaption) editCaption.value = item.cap || '';
    if (editRights) editRights.value = item.rights || 'story';
    if (editMeta) editMeta.textContent = (item.type === 'video' ? 'Video' : 'Photo') + ' · item ' + (idx + 1) + ' of ' + media.length;

    const freeRadio = document.querySelector('#aspectChips input[value="free"]');
    if (freeRadio) freeRadio.checked = true;

    const isVideo = item.type === 'video';
    const editTools = document.getElementById('editTools');
    if (editTools) editTools.style.display = isVideo ? 'none' : '';
    const editHint = document.getElementById('editHint');
    if (editHint) {
      editHint.textContent = isVideo
        ? 'Video trimming is not available yet — you can still edit caption & package'
        : 'Drag on the image to set the crop area';
    }

    if (editStage) {
      editStage.innerHTML = '';
      if (isVideo && item.src) {
        const v = document.createElement('video');
        v.src = item.src;
        v.controls = true;
        editStage.appendChild(v);
      } else {
        const imgSrc = item.src || gradientImage(item.grad || 'g1');
        const img = document.createElement('img');
        img.alt = item.cap || 'Photo';
        img.src = imgSrc;
        editStage.appendChild(img);
        img.addEventListener('load', () => {
          if (cropper) { cropper.destroy(); cropper = null; }
          if (window.Cropper) {
            cropper = new window.Cropper(img, { viewMode: 1, autoCropArea: 0.9, background: false });
          }
        }, { once: true });
      }
    }
    editOverlay?.classList.add('open');
  }

  function closeEditModal() {
    editOverlay?.classList.remove('open');
    if (cropper) { cropper.destroy(); cropper = null; }
    if (editStage) editStage.innerHTML = '';
    editIndex = -1;
  }

  document.addEventListener('click', (e) => {
    const thumb = e.target.closest('.attach-thumb');
    if (thumb && document.getElementById('addNewsApp')?.contains(thumb)) {
      const idx = thumb.dataset.i;
      if (idx !== undefined) openEditModal(+idx);
      return;
    }

    const removeBtn = e.target.closest('.attach-remove');
    if (removeBtn && document.getElementById('addNewsApp')?.contains(removeBtn)) {
      const idx = +removeBtn.dataset.i;
      const wc = getWireComponent();
      if (!wc) return;
      const media = wc.get('attachedMedia');
      if (media && media[idx]) {
        wc.toggleMedia(media[idx].id);
      }
    }
  }, { signal });

  const closeEdit = document.getElementById('closeEdit');
  if (closeEdit) closeEdit.onclick = closeEditModal;
  const cancelEdit = document.getElementById('cancelEdit');
  if (cancelEdit) cancelEdit.onclick = closeEditModal;

  const aspectChips = document.getElementById('aspectChips');
  if (aspectChips) {
    aspectChips.addEventListener('change', e => {
      if (!cropper) return;
      const v = e.target.value;
      cropper.setAspectRatio(v === 'free' ? NaN : parseFloat(v));
    });
  }

  document.querySelectorAll('.edit-tool-btn').forEach(b => {
    b.addEventListener('click', () => {
      if (!cropper) return;
      const t = b.dataset.tool;
      if (t === 'zoom-in') cropper.zoom(0.1);
      else if (t === 'zoom-out') cropper.zoom(-0.1);
      else if (t === 'rotate-left') cropper.rotate(-90);
      else if (t === 'rotate-right') cropper.rotate(90);
      else if (t === 'flip') { flipX = -flipX; cropper.scaleX(flipX); }
      else if (t === 'reset') { flipX = 1; cropper.reset(); }
    });
  });

  const applyEdit = document.getElementById('applyEdit');
  if (applyEdit) {
    applyEdit.onclick = () => {
      if (editIndex < 0) return;
      const wc = getWireComponent();
      if (!wc) return;
      const cap = editCaption ? editCaption.value : '';
      const rights = editRights ? editRights.value : 'story';
      wc.updateAttachedMedia(editIndex, cap, rights);
      closeEditModal();
      miniToast('Media details updated');
    };
  }

  const promoteBtn = document.getElementById('promoteToFeatured');
  if (promoteBtn) {
    promoteBtn.onclick = () => {
      if (editIndex < 0) return;
      const wc = getWireComponent();
      if (!wc) return;
      const cap = editCaption ? editCaption.value : '';
      const rights = editRights ? editRights.value : 'story';
      wc.updateAttachedMedia(editIndex, cap, rights);
      wc.promoteToFeatured(editIndex);
      closeEditModal();
    };
  }

  // SortableJS Drag-to-reorder for attached media
  function initAttachGridSortable() {
    const attachGrid = document.getElementById('attachGrid');
    if (!attachGrid || !window.Sortable) return;
    if (attachGrid._sortable) {
      attachGrid._sortable.destroy();
    }
    attachGrid._sortable = new window.Sortable(attachGrid, {
      animation: 150,
      handle: '.attach-thumb',
      onEnd: () => {
        const tiles = attachGrid.querySelectorAll('.attach-tile');
        const order = Array.from(tiles).map(t => {
          const thumb = t.querySelector('.attach-thumb');
          return thumb ? parseInt(thumb.dataset.i, 10) : -1;
        }).filter(i => i >= 0);
        const wc = getWireComponent();
        if (wc && typeof wc.reorderMedia === 'function') {
          wc.reorderMedia(order);
        }
      }
    });
  }

  initAttachGridSortable();
  if (window.Livewire && !window.__addNewsSortableHookBound) {
    window.__addNewsSortableHookBound = true;
    window.Livewire.hook('morph.updated', () => initAttachGridSortable());
  }

  return { openArchiveModal };
}
