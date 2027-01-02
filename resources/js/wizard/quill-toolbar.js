/**
 * Quill editor initialization, wire toolbar actions, and fullscreen toggle.
 */

const DATELINE_FMT = new Intl.DateTimeFormat('en-US', {
  timeZone: 'Asia/Dhaka',
  month: 'short',
  day: 'numeric'
});

export function initQuillToolbar(ctx) {
  const { esc, miniToast, getWireComponent, state, signal, syncPreview, scheduleAutosave } = ctx;

  function updateEditorStats() {
    const txt = state.quill ? state.quill.getText().trim() : '';
    const words = txt ? txt.split(/\s+/).filter(Boolean).length : 0;
    const efWords = document.getElementById('efWords');
    const efRead = document.getElementById('efRead');
    if (efWords) efWords.textContent = words.toLocaleString() + ' words';
    if (efRead) efRead.textContent = '~' + Math.max(1, Math.round(words / 200)) + ' min read';
  }

  function insertDateline() {
    const city = document.getElementById('datelineCity')?.value || 'DHAKA';
    const d = DATELINE_FMT.format(new Date());
    const lead = city.toUpperCase() + ', ' + d + ' — ';
    if (state.quill) {
      const range = state.quill.getSelection(true) || { index: 0, length: 0 };
      state.quill.insertText(range.index, lead, { bold: true }, 'user');
      state.quill.setSelection(range.index + lead.length, 0);
    } else {
      const qlEditor = document.querySelector('.ql-editor');
      if (qlEditor) qlEditor.innerHTML = '<p><strong>' + esc(lead) + '</strong> ' + qlEditor.innerHTML + '</p>';
    }
    miniToast('Dateline inserted');
  }

  function insertSignoff() {
    const num = 1000 + Math.floor(Math.random() * 9000);
    const sign = '\nEND/UNB/' + num + '\n';
    if (state.quill) {
      state.quill.insertText(state.quill.getLength() - 1, sign, {}, 'user');
      state.quill.setSelection(state.quill.getLength(), 0);
    } else {
      const qlEditor = document.querySelector('.ql-editor');
      if (qlEditor) qlEditor.innerHTML += '<p>' + esc(sign) + '</p>';
    }
    miniToast('UNB signoff added');
  }

  function insertPullQuote() {
    if (!state.quill) return;
    const range = state.quill.getSelection(true) || { index: 0, length: 0 };
    const sel = range.length ? state.quill.getText(range.index, range.length).trim() : '';
    const quote = sel || 'Pull quote from the story';
    const at = range.index + range.length;
    state.quill.insertText(at, '\n“' + quote + '”\n', {}, 'user');
    state.quill.formatText(at + 1, quote.length + 2, { italic: true }, 'user');
    state.quill.formatLine(at + 1, quote.length + 2, { blockquote: true }, 'user');
    state.quill.setSelection(at + quote.length + 4, 0);
  }

  function wireCleanup() {
    if (!state.quill) return;
    let count = 0;
    const ops = (state.quill.getContents().ops || []).map(op => {
      if (typeof op.insert !== 'string') return op;
      const cleaned = op.insert
        .replace(/[ \t]{2,}/g, () => { count++; return ' '; })
        .replace(/"([^"\n]+)"/g, (m, g) => { count++; return '“' + g + '”'; })
        .replace(/ ?-- ?/g, () => { count++; return '—'; })
        .replace(/ +([,.;:!?])/g, (m, g) => { count++; return g; });
      return Object.assign({}, op, { insert: cleaned });
    });
    if (count) {
      state.quill.setContents({ ops }, 'user');
      miniToast('Cleaned formatting');
    } else {
      miniToast('Already clean');
    }
  }

  function initQuill() {
    if (state.quill) return;
    if (signal.aborted) return;
    const editorEl = document.getElementById('editorBody');
    if (!editorEl) return;
    if (editorEl.__quill || editorEl.classList.contains('ql-container')) {
      state.quill = editorEl.__quill || state.quill;
      return;
    }
    if (!window.Quill) {
      setTimeout(initQuill, 50);
      return;
    }
    try {
      state.quill = new window.Quill('#editorBody', {
        theme: 'snow',
        placeholder: 'Write the full story…',
        modules: {
          toolbar: {
            container: '#editorToolbar',
            handlers: {
              dateline: () => insertDateline(),
              signoff: () => insertSignoff(),
              pullquote: () => insertPullQuote(),
              related: () => ctx.openRelatedModal?.(),
              table: () => ctx.openTableModal?.(),
              image: () => ctx.openArchiveModal?.('inline'),
              cleanup: () => wireCleanup(),
              findreplace: () => ctx.toggleFindBar?.(),
              history: () => ctx.openHistoryModal?.()
            }
          }
        }
      });
      editorEl.__quill = state.quill;

      state.quill.on('text-change', (delta, oldDelta, source) => {
        updateEditorStats();
        syncPreview();
        scheduleAutosave();
        if (source === 'user') {
          const html = state.quill.root.innerHTML;
          const wireComponent = getWireComponent();
          if (wireComponent) wireComponent.syncBody(html);
        }
      });

      if (window.Livewire && !window.__addNewsQuillListenerBound) {
        window.__addNewsQuillListenerBound = true;
        window.Livewire.on('quill-set-content', ({ html }) => {
          const cur = window.__addNewsActiveCtx;
          if (cur?.state?.quill && html) {
            cur.state.quill.root.innerHTML = html;
            cur.updateEditorStats?.();
            cur.syncPreview?.();
          }
        });
      }
    } catch (e) {
      console.error('Quill initialization:', e);
    }
  }

  initQuill();

  // Prevent toolbar wire buttons from stealing editor focus before Quill's
  // toolbar.handlers fire (Quill already binds click handlers for all .ql-* buttons).
  document.querySelectorAll('#editorToolbar button.qlc').forEach(btn => {
    btn.addEventListener('mousedown', e => e.preventDefault());
  });

  // Fullscreen toggle & full canvas focus delegation
  const editorWrap = document.getElementById('editorWrap');
  const fsBtn = document.getElementById('fsBtn');
  function toggleFullscreen(force) {
    if (!editorWrap) return;
    const on = force !== undefined ? force : !editorWrap.classList.contains('fullscreen');
    editorWrap.classList.toggle('fullscreen', on);
    if (fsBtn) {
      fsBtn.textContent = on ? '✕' : '⛶';
      fsBtn.title = on ? 'Exit fullscreen (Esc)' : 'Fullscreen (Esc to exit)';
    }
    document.body.style.overflow = on ? 'hidden' : '';
    if (state.quill) {
      setTimeout(() => {
        state.quill.focus();
      }, 50);
    }
  }

  if (fsBtn) {
    fsBtn.addEventListener('mousedown', e => e.preventDefault());
    fsBtn.onclick = () => toggleFullscreen();
  }
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && editorWrap && editorWrap.classList.contains('fullscreen')) {
      toggleFullscreen(false);
    }
  }, { signal });

  if (editorWrap) {
    const qlCont = editorWrap.querySelector('.ql-container');
    if (qlCont) {
      qlCont.addEventListener('click', e => {
        if (e.target === qlCont && state.quill) {
          state.quill.focus();
        }
      });
    }
  }

  return { updateEditorStats };
}
