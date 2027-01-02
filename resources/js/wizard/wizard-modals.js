/**
 * Related story modal, table generator modal, local revision snapshots,
 * local autosave / restore banner, and DOCX drag-and-drop bridge.
 */

const WIRE_STORIES = [
  { id: 4821, head: 'Padma Bridge toll revenue crosses Tk 800cr in first quarter', cat: 'Business', date: 'Aug 24' },
  { id: 4817, head: 'Met office forecasts heavy rain in 8 divisions this week', cat: 'Bangladesh', date: 'Aug 24' },
  { id: 4809, head: 'Tigers name squad for home Test series against New Zealand', cat: 'Sports', date: 'Aug 23' },
  { id: 4802, head: 'Exports rebound in July as RMG orders pick up', cat: 'Business', date: 'Aug 23' },
  { id: 4796, head: 'Dengue cases decline for third straight week: DGHS', cat: 'Health', date: 'Aug 22' },
  { id: 4788, head: 'New terminal to double airport capacity by December', cat: 'Bangladesh', date: 'Aug 21' }
];

const AUTOSAVE_KEY = 'unb_draft_v1';
const AUTOSAVE_IDLE_LABEL = 'Autosave on — stays in this browser';

export function initWizardModalsAndAutosave(ctx) {
  const { esc, fmtDateTime, fmtTime, miniToast, getWireComponent, state } = ctx;

  // Related story modal
  const relOverlay = document.getElementById('relOverlay');
  const relList = document.getElementById('relList');
  const relSearch = document.getElementById('relSearch');
  const relInsert = document.getElementById('relInsert');
  let relSel = null;

  function renderRelList() {
    if (!relList) return;
    const q = (relSearch?.value || '').trim().toLowerCase();
    const list = WIRE_STORIES.filter(s => !q || s.head.toLowerCase().includes(q) || s.cat.toLowerCase().includes(q));
    relList.innerHTML = list.length ? list.map(s =>
      '<div class="rel-item ' + (relSel === s.id ? 'sel' : '') + '" data-id="' + s.id + '">' +
        '<span class="rel-cat">' + esc(s.cat) + '</span>' +
        '<div><div class="rel-head">' + esc(s.head) + '</div><div class="rel-date">#' + s.id + ' · ' + s.date + '</div></div>' +
      '</div>'
    ).join('') : '<div class="his-empty">No stories match search query</div>';

    relList.querySelectorAll('.rel-item').forEach(el => {
      el.onclick = () => {
        relSel = +el.dataset.id;
        relList.querySelectorAll('.rel-item').forEach(x => x.classList.toggle('sel', +x.dataset.id === relSel));
        if (relInsert) relInsert.disabled = false;
      };
    });
  }

  function openRelatedModal() {
    relSel = null;
    if (relInsert) relInsert.disabled = true;
    if (relSearch) relSearch.value = '';
    renderRelList();
    relOverlay?.classList.add('open');
  }

  if (relSearch) relSearch.oninput = renderRelList;
  const closeRel = document.getElementById('closeRel');
  if (closeRel) closeRel.onclick = () => relOverlay?.classList.remove('open');
  const cancelRel = document.getElementById('cancelRel');
  if (cancelRel) cancelRel.onclick = () => relOverlay?.classList.remove('open');
  if (relInsert) {
    relInsert.onclick = () => {
      const story = WIRE_STORIES.find(s => s.id === relSel);
      if (!story || !state.quill) return;
      const range = state.quill.getSelection(true) || { index: 0, length: 0 };
      const at = range.index + range.length;
      state.quill.insertText(at, '\nAlso read: ', { italic: true }, 'user');
      state.quill.insertText(at + 11, story.head + '\n', { link: '#story-' + story.id }, 'user');
      state.quill.setSelection(at + 12 + story.head.length, 0);
      relOverlay?.classList.remove('open');
      miniToast('Related story link embedded');
    };
  }

  // Table generator modal
  const tblOverlay = document.getElementById('tblOverlay');
  function tableLines(rows, cols, header) {
    const w = 12;
    const pad = s => (s + ' '.repeat(w)).slice(0, w);
    const heads = [];
    for (let c = 0; c < cols; c++) heads.push('Column ' + (c + 1));
    const lines = [];
    if (header) {
      const h = heads.map(pad).join(' | ');
      lines.push(h, '-'.repeat(h.length).replace(/\|/g, '+'));
    }
    for (let r = 0; r < rows; r++) lines.push(Array(cols).fill('·').map(pad).join(' | '));
    return lines;
  }
  function syncTblPreview() {
    const rows = Math.min(10, Math.max(1, +document.getElementById('tblRows')?.value || 3));
    const cols = Math.min(5, Math.max(2, +document.getElementById('tblCols')?.value || 3));
    const header = document.getElementById('tblHeader')?.checked !== false;
    const prev = document.getElementById('tblPrev');
    if (prev) prev.textContent = tableLines(rows, cols, header).join('\n');
  }
  function openTableModal() {
    syncTblPreview();
    tblOverlay?.classList.add('open');
  }
  ['tblRows', 'tblCols', 'tblHeader'].forEach(id => {
    const el = document.getElementById(id);
    if (el) el.oninput = syncTblPreview;
  });
  const closeTbl = document.getElementById('closeTbl');
  if (closeTbl) closeTbl.onclick = () => tblOverlay?.classList.remove('open');
  const cancelTbl = document.getElementById('cancelTbl');
  if (cancelTbl) cancelTbl.onclick = () => tblOverlay?.classList.remove('open');
  const tblInsert = document.getElementById('tblInsert');
  if (tblInsert) {
    tblInsert.onclick = () => {
      const rows = Math.min(10, Math.max(1, +document.getElementById('tblRows')?.value || 3));
      const cols = Math.min(5, Math.max(2, +document.getElementById('tblCols')?.value || 3));
      const header = document.getElementById('tblHeader')?.checked !== false;
      const lines = tableLines(rows, cols, header);
      if (state.quill) {
        const range = state.quill.getSelection(true) || { index: 0, length: 0 };
        const at = range.index + range.length;
        state.quill.insertText(at, '\n' + lines.join('\n') + '\n', {}, 'user');
        let pos = at + 1;
        lines.forEach(l => {
          state.quill.formatLine(pos, l.length, { 'code-block': true }, 'user');
          pos += l.length + 1;
        });
        state.quill.setSelection(at + 1, 0);
      }
      tblOverlay?.classList.remove('open');
      miniToast('Table inserted');
    };
  }

  // Revision history modal
  let revisions = [];
  try { revisions = JSON.parse(localStorage.getItem('unb_rev_v1') || '[]'); } catch (e) { revisions = []; }
  function snapRevision() {
    if (!state.quill) return;
    const txt = state.quill.getText().trim();
    if (!txt) return;
    revisions.unshift({ t: Date.now(), words: txt.split(/\s+/).length, delta: state.quill.getContents() });
    if (revisions.length > 8) revisions.length = 8;
    try { localStorage.setItem('unb_rev_v1', JSON.stringify(revisions)); } catch (e) {}
  }
  if (window.__addNewsRevInterval) clearInterval(window.__addNewsRevInterval);
  window.__addNewsRevInterval = setInterval(snapRevision, 60000);

  const hisOverlay = document.getElementById('hisOverlay');
  function openHistoryModal() {
    snapRevision();
    const hisList = document.getElementById('hisList');
    if (!hisList) return;
    if (!revisions.length) {
      hisList.innerHTML = '<div class="his-empty">No snapshots recorded yet in this session.</div>';
    } else {
      hisList.innerHTML = revisions.map((r, i) => {
        const firstLine = (r.delta.ops || []).map(o => typeof o.insert === 'string' ? o.insert : '').join('').trim().split('\n').find(Boolean) || '(empty)';
        return '<div class="his-row">' +
          '<div><span class="his-time">' + fmtDateTime(r.t) + '</span><span class="his-words">' + r.words + ' words</span></div>' +
          '<span class="his-preview">' + esc(firstLine) + '</span>' +
          '<button type="button" class="btn btn-outline btn-sm his-restore" data-i="' + i + '">Restore</button>' +
        '</div>';
      }).join('');
      hisList.querySelectorAll('.his-restore').forEach(b => {
        b.onclick = () => {
          if (state.quill) {
            state.quill.setContents(revisions[+b.dataset.i].delta, 'user');
            ctx.updateEditorStats?.();
            ctx.syncPreview?.();
            hisOverlay?.classList.remove('open');
            miniToast('Snapshot restored');
          }
        };
      });
    }
    hisOverlay?.classList.add('open');
  }
  const closeHis = document.getElementById('closeHis');
  if (closeHis) closeHis.onclick = () => hisOverlay?.classList.remove('open');
  const cancelHis = document.getElementById('cancelHis');
  if (cancelHis) cancelHis.onclick = () => hisOverlay?.classList.remove('open');

  // Local autosave (stays in this browser) + restore banner
  const efSaved = document.getElementById('efSaved');
  const efSavedTxt = document.getElementById('efSavedTxt');
  const headlineInput = document.getElementById('headlineInput');
  const briefInput = document.getElementById('briefInput');
  const briefCount = document.getElementById('briefCount');

  let asTimer = null;
  function saveDraftLocal() {
    const data = {
      t: Date.now(),
      headline: headlineInput ? headlineInput.value : '',
      subhead: document.getElementById('subheadInput')?.value || '',
      brief: briefInput ? briefInput.value : '',
      delta: state.quill ? state.quill.getContents() : null
    };
    const hasBody = data.delta && (data.delta.ops || []).some(o => typeof o.insert === 'string' && o.insert.trim());
    if (!data.headline.trim() && !hasBody) {
      if (efSaved) efSaved.classList.remove('saving');
      if (efSavedTxt) efSavedTxt.textContent = AUTOSAVE_IDLE_LABEL;
      return;
    }
    try { localStorage.setItem(AUTOSAVE_KEY, JSON.stringify(data)); } catch (e) {}
    if (efSaved) efSaved.classList.remove('saving');
    if (efSavedTxt) efSavedTxt.textContent = 'Saved ' + fmtTime(data.t);
  }

  function scheduleAutosave() {
    clearTimeout(asTimer);
    if (efSaved) efSaved.classList.add('saving');
    if (efSavedTxt) efSavedTxt.textContent = 'Saving…';
    asTimer = setTimeout(saveDraftLocal, 1200);
  }

  (function checkSavedDraft() {
    let d = null;
    try { d = JSON.parse(localStorage.getItem(AUTOSAVE_KEY) || 'null'); } catch (e) { d = null; }
    if (!d) return;
    const hasBody = d.delta && (d.delta.ops || []).some(o => typeof o.insert === 'string' && o.insert.trim());
    if (!d.headline && !hasBody) return;
    if (Date.now() - d.t > 7 * 864e5) return;
    const banner = document.getElementById('draftBanner');
    const bannerText = document.getElementById('draftBannerText');
    if (!banner || !bannerText) return;
    bannerText.textContent =
      'Unsaved draft from ' + fmtDateTime(d.t) +
      (d.headline ? ' — "' + (d.headline.length > 48 ? d.headline.slice(0, 48) + '…' : d.headline) + '"' : '') +
      ' was autosaved in this browser.';
    banner.hidden = false;

    const restoreBtn = document.getElementById('draftRestore');
    if (restoreBtn) {
      restoreBtn.onclick = () => {
        if (headlineInput) {
          headlineInput.value = d.headline || '';
          headlineInput.dispatchEvent(new Event('input'));
        }
        const subEl = document.getElementById('subheadInput');
        if (subEl) {
          subEl.value = d.subhead || '';
          subEl.dispatchEvent(new Event('input'));
        }
        if (briefInput) {
          briefInput.value = d.brief || '';
          briefInput.dispatchEvent(new Event('input'));
        }
        if (briefCount) briefCount.textContent = String((d.brief || '').length);
        if (state.quill && d.delta) {
          state.quill.setContents(d.delta, 'silent');
          const wc = getWireComponent();
          if (wc) wc.syncBody(state.quill.root.innerHTML);
        }
        banner.hidden = true;
        ctx.updateEditorStats?.();
        ctx.syncPreview?.();
        miniToast('Draft restored');
      };
    }
    const discardBtn = document.getElementById('draftDiscard');
    if (discardBtn) {
      discardBtn.onclick = () => {
        try { localStorage.removeItem(AUTOSAVE_KEY); } catch (e) {}
        banner.hidden = true;
      };
    }
  })();

  if (window.Livewire && !window.__addNewsAutosaveListenerBound) {
    window.__addNewsAutosaveListenerBound = true;
    window.Livewire.on('draft-autosaved', (e) => {
      const time = e && e.time ? e.time : fmtTime(Date.now());
      const savedEl = document.getElementById('efSaved');
      const savedTxt = document.getElementById('efSavedTxt');
      if (savedEl) savedEl.classList.remove('saving');
      if (savedTxt) savedTxt.textContent = 'Saved ' + time;
      miniToast('Draft saved');
    });
  }

  // Document Importer drag & drop bridge
  const docDrop = document.getElementById('docDrop');
  const docFile = document.getElementById('docFile');
  if (docDrop && docFile) {
    ['dragover', 'dragleave', 'drop'].forEach(ev => {
      docDrop.addEventListener(ev, e => {
        e.preventDefault();
        docDrop.classList.toggle('drag', ev === 'dragover');
        if (ev === 'drop' && e.dataTransfer.files.length) {
          try { docFile.files = e.dataTransfer.files; } catch (err) {
            const dt = new DataTransfer();
            dt.items.add(e.dataTransfer.files[0]);
            docFile.files = dt.files;
          }
          docFile.dispatchEvent(new Event('change', { bubbles: true }));
        }
      });
    });
  }

  return { openRelatedModal, openTableModal, openHistoryModal, scheduleAutosave };
}
