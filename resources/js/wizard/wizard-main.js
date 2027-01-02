/**
 * UNB Wire — Add News Wizard Client Controller
 * Orchestrates modular Vite ES controllers under resources/js/wizard/.
 */

import { initStepperAndReview } from './stepper-review';
import { initQuillToolbar } from './quill-toolbar';
import { initFindReplace } from './find-replace';
import { initWizardModalsAndAutosave } from './wizard-modals';
import { initArchivePicker } from './archive-picker';

function esc(s) {
  if (!s) return '';
  return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

function fmtDateTime(ts) {
  const time = new Intl.DateTimeFormat('en-US', { hour: 'numeric', minute: '2-digit', hour12: true }).format(new Date(ts));
  return new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short' }).format(new Date(ts)) + ', ' + time;
}

function fmtTime(ts) {
  return new Intl.DateTimeFormat('en-US', { hour: 'numeric', minute: '2-digit', hour12: true }).format(new Date(ts));
}

function miniToast(msg) {
  let t = document.querySelector('.mini-toast');
  if (!t) {
    t = document.createElement('div');
    t.className = 'mini-toast';
    document.body.appendChild(t);
  }
  t.textContent = msg;
  t.classList.add('show');
  clearTimeout(t._tm);
  t._tm = setTimeout(() => t.classList.remove('show'), 2400);
}

function getWireComponent() {
  const app = document.getElementById('addNewsApp');
  const wireEl = app ? app.closest('[wire\\:id]') : null;
  return wireEl && window.Livewire ? window.Livewire.find(wireEl.getAttribute('wire:id')) : null;
}

let activeController = null;
let activeCtx = null;
let initializedRoot = null;
const sharedState = { quill: null };

window.initAddNewsClientController = function () {
  const editorEl = document.getElementById('editorBody');
  if (!editorEl) return;
  if (window.__addNewsInitialized) return;
  window.__addNewsInitialized = true;
  initializedRoot = editorEl;

  if (activeController) activeController.abort();
  activeController = new AbortController();
  sharedState.quill = null;

  const ctx = {
    esc,
    fmtDateTime,
    fmtTime,
    miniToast,
    getWireComponent,
    state: sharedState,
    signal: activeController.signal,
    scheduleAutosave: () => {},
    syncPreview: () => {},
    updateEditorStats: () => {}
  };
  activeCtx = ctx;
  window.__addNewsActiveCtx = activeCtx;

  const modals = initWizardModalsAndAutosave(ctx);
  ctx.openRelatedModal = modals.openRelatedModal;
  ctx.openTableModal = modals.openTableModal;
  ctx.openHistoryModal = modals.openHistoryModal;
  ctx.scheduleAutosave = modals.scheduleAutosave;

  const stepper = initStepperAndReview(ctx);
  ctx.showStep = stepper.showStep;
  ctx.syncPreview = stepper.syncPreview;

  const findReplace = initFindReplace(ctx);
  ctx.toggleFindBar = findReplace.toggleFindBar;

  const archive = initArchivePicker(ctx);
  ctx.openArchiveModal = archive.openArchiveModal;

  const toolbar = initQuillToolbar(ctx);
  ctx.updateEditorStats = toolbar.updateEditorStats;

  ctx.syncPreview();
  ctx.updateEditorStats();
};

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', () => {
    if (document.getElementById('addGrid')) window.initAddNewsClientController();
  });
} else {
  if (document.getElementById('addGrid')) window.initAddNewsClientController();
}

document.addEventListener('livewire:navigated', () => {
  const currentEditor = document.getElementById('editorBody');
  if (initializedRoot !== null && currentEditor === initializedRoot) {
    return;
  }
  if (activeController) {
    activeController.abort();
    activeController = null;
  }
  initializedRoot = null;
  window.__addNewsInitialized = false;
  if (document.getElementById('addGrid')) window.initAddNewsClientController();
});
