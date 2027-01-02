/**
 * Stepper navigation, validation, Step 4 review rows, tags, access control,
 * and live preview sync for the Add News wizard.
 */

const STEP_NAMES = { 1: 'Write', 2: 'Media', 3: 'Organize & access', 4: 'Review & publish' };

const SAVED_TAGS = [
  ['bangladesh', '3,421'], ['dhaka', '1,284'], ['cricket', '1,678'], ['world', '1,120'],
  ['politics', '986'], ['crime', '842'], ['economy', '764'], ['education', '655'],
  ['t20', '530'], ['health', '489'], ['parliament', '412'], ['weather', '301'],
  ['europe', '265'], ['loadshedding', '218'], ['airport', '143'], ['stem', '54']
];

export function initStepperAndReview(ctx) {
  const { esc, miniToast, getWireComponent, state, signal, scheduleAutosave } = ctx;

  let currentStep = 1;
  const headlineInput = document.getElementById('headlineInput');
  const headlineError = document.getElementById('headlineError');
  const briefInput = document.getElementById('briefInput');
  const briefCount = document.getElementById('briefCount');

  function stepDone(num) {
    if (num === 1) return !!(headlineInput && headlineInput.value.trim());
    if (num === 2) {
      const fp = document.getElementById('featuredPreview');
      return !!(fp && fp.classList.contains('has-photo')) || document.querySelectorAll('.attach-tile').length > 0;
    }
    if (num === 3) {
      const catEl = document.getElementById('catSelect');
      return !!(catEl && catEl.value);
    }
    return false;
  }

  function syncLivewireStep(n) {
    const wireComponent = getWireComponent();
    if (wireComponent) wireComponent.call('go', n);
  }

  function renderReview() {
    const briefVal = briefInput ? briefInput.value : '';
    const bodyTxt = state.quill ? state.quill.getText() : '';
    const words = bodyTxt.trim() ? bodyTxt.trim().split(/\s+/).length : 0;
    const catEl = document.getElementById('catSelect');
    const catText = catEl && catEl.selectedIndex >= 0 && catEl.value ? catEl.options[catEl.selectedIndex].text : '';
    const excChecked = document.querySelector('input[name="access"]:checked')?.value === 'exclusive';

    const featuredPreview = document.getElementById('featuredPreview');
    const featuredCap = featuredPreview && featuredPreview.classList.contains('has-photo')
      ? (featuredPreview.querySelector('.fp-cap')?.textContent || 'Featured Image')
      : '';
    const attachTiles = document.querySelectorAll('.attach-tile');

    function row(k, v, opts) {
      opts = opts || {};
      const cls = 'v' + (opts.missing ? ' missing' : '') + (opts.serif ? ' serif' : '');
      return '<div class="rv-row"><span class="k">' + k + '</span><span class="' + cls + '">' + v + '</span></div>';
    }

    const tags = [...document.querySelectorAll('.tag-chip')].map(c => c.textContent.replace('✕', '').trim());

    const reviewContainer = document.getElementById('reviewRows');
    if (reviewContainer) {
      reviewContainer.innerHTML =
        '<div class="rv-section">' +
          '<div class="rv-group-title">Story <button type="button" class="rv-edit" data-goto="1">Edit</button></div>' +
          (headlineInput && headlineInput.value.trim()
            ? row('Headline', esc(headlineInput.value), { serif: true })
            : row('Headline', 'Missing — required', { missing: true })) +
          row('Sub head', esc(document.getElementById('subheadInput')?.value) || '—') +
          row('Brief', briefVal.length ? briefVal.length + ' / 280 characters' : 'Missing — required', { missing: !briefVal.length }) +
          row('Body', words ? words.toLocaleString() + ' words' : 'Empty', { missing: !words }) +

          '<div class="rv-group-title">Media <button type="button" class="rv-edit" data-goto="2">Edit</button></div>' +
          (featuredCap
            ? row('Featured image', esc(featuredCap))
            : row('Featured image', 'Not set — can add later')) +
          row('Attachments', attachTiles.length ? attachTiles.length + ' items attached' : 'None') +

          '<div class="rv-group-title">Organize &amp; access <button type="button" class="rv-edit" data-goto="3">Edit</button></div>' +
          row('Category', catText ? esc(catText) : 'Not selected', { missing: !catText }) +
          row('Tags', tags.length ? esc(tags.join(', ')) : '—') +
          row('Access', excChecked ? 'Exclusive distribution' : 'Standard — all subscribers') +
        '</div>';

      reviewContainer.querySelectorAll('.rv-edit').forEach(b => {
        b.onclick = () => showStep(+b.dataset.goto);
      });
    }
  }

  function showStep(n) {
    const clamped = Math.min(4, Math.max(1, Number(n) || 1));
    currentStep = clamped;
    document.querySelectorAll('.step-panel').forEach(p =>
      p.classList.toggle('active', +p.dataset.step === clamped));

    document.querySelectorAll('.stp').forEach(s => {
      const num = +s.dataset.go;
      s.classList.toggle('active', num === clamped);
      s.classList.toggle('done', num < clamped && stepDone(num));
    });
    document.querySelectorAll('.stp-line').forEach(l =>
      l.classList.toggle('done', +l.dataset.line < clamped && stepDone(+l.dataset.line)));

    const progressText = document.getElementById('progressText');
    if (progressText) progressText.textContent = 'Step ' + clamped + ' of 4 — ' + STEP_NAMES[clamped];

    const backBtn = document.getElementById('backBtn');
    if (backBtn) backBtn.style.visibility = clamped === 1 ? 'hidden' : 'visible';

    const nextBtn = document.getElementById('nextBtn');
    if (nextBtn) {
      nextBtn.style.display = clamped === 4 ? 'none' : '';
      nextBtn.textContent = clamped === 3 ? 'Review →' : 'Continue →';
    }

    const publishBtn = document.getElementById('publishBtn');
    if (publishBtn) publishBtn.style.display = clamped === 4 ? '' : 'none';

    const quickPublishBtn = document.getElementById('quickPublishBtn');
    if (quickPublishBtn) quickPublishBtn.style.display = clamped === 4 ? 'none' : '';

    if (clamped === 4) renderReview();
    syncLivewireStep(clamped);
  }

  function getCurrentStep() {
    const activeStp = document.querySelector('.stp.active');
    if (activeStp && activeStp.dataset.go) {
      return +activeStp.dataset.go;
    }
    const activePanel = document.querySelector('.step-panel.active');
    if (activePanel && activePanel.dataset.step) {
      return +activePanel.dataset.step;
    }
    return currentStep;
  }

  function validateStep(n) {
    if (n === 1) {
      const hInput = document.getElementById('headlineInput');
      const hError = document.getElementById('headlineError');
      if (!hInput || !hInput.value.trim()) {
        if (hInput) hInput.classList.add('input-error');
        if (hError) hError.classList.add('show');
        if (hInput) hInput.focus();
        return false;
      }
    }
    return true;
  }

  function syncPreview() {
    const head = headlineInput ? headlineInput.value : '';
    const sub = document.getElementById('subheadInput')?.value || '';
    const brf = briefInput ? briefInput.value : '';
    const catEl = document.getElementById('catSelect');
    const cat = catEl && catEl.selectedIndex >= 0 && catEl.value ? catEl.options[catEl.selectedIndex].text : '';
    const author = document.getElementById('authorInput')?.value || 'UNB Desk';
    const isExc = document.querySelector('input[name="access"]:checked')?.value === 'exclusive';

    const paras = state.quill ? state.quill.getText().split(/\n+/).map(p => p.trim()).filter(Boolean) : [];
    const words = paras.join(' ').split(/\s+/).filter(Boolean).length;
    const readMin = Math.max(1, Math.round(words / 200));

    const tags = [...document.querySelectorAll('.tag-chip')].map(c => c.textContent.replace('✕', '').trim());

    const pvHtml =
      '<div class="pv-card">' +
        '<div class="pv-meta">' +
          '<span class="pv-cat ' + (cat && !cat.startsWith('Select') ? '' : 'empty') + '">' + esc(cat && !cat.startsWith('Select') ? cat : 'Category') + '</span>' +
          '<span class="pv-time">Just now</span>' +
          (isExc ? ' <span class="pv-badge exc">★ Exclusive</span>' : '') +
        '</div>' +
        '<div class="pv-headline ' + (head ? '' : 'ph') + '">' + (head ? esc(head) : 'Your headline will appear here as you type…') + '</div>' +
        (sub ? '<div class="pv-subhead">' + esc(sub) + '</div>' : '') +
        '<div class="pv-brief ' + (brf ? '' : 'ph') + '">' + (brf ? esc(brf) : 'Intro / brief shown on the wire feed…') + '</div>' +
        (tags.length ? '<div class="pv-tags">' + tags.map(t => '<span class="pv-tag">' + esc(t) + '</span>').join('') + '</div>' : '') +
        '<div class="pv-actions">' +
          '<span class="pv-btn primary">Wire Feed View</span><span class="pv-btn">Copy text</span>' +
        '</div>' +
      '</div>' +
      '<div class="pv-divider"><span>Article reader view</span></div>' +
      '<div class="pv-article">' +
        '<div class="pv-art-head ' + (head ? '' : 'ph') + '">' + (head ? esc(head) : 'Article Headline…') + '</div>' +
        (sub ? '<div class="pv-art-sub">' + esc(sub) + '</div>' : '') +
        '<div class="pv-art-byline">' + esc(author) + ' · ' + esc(cat || 'Category') + ' · Just now</div>' +
        '<div class="pv-art-body">' +
          (paras.length ? paras.slice(0, 3).map(p => '<p>' + esc(p) + '</p>').join('') : '<p class="ph">Story body paragraphs will flow in here from the editor…</p>') +
        '</div>' +
        '<div class="pv-stats"><span>' + words + ' words</span><span>~' + readMin + ' min read</span></div>' +
      '</div>';

    const pvBody = document.getElementById('pvBody');
    const pvFocusBody = document.getElementById('pvFocusBody');
    if (pvBody) pvBody.innerHTML = pvHtml;
    if (pvFocusBody && document.getElementById('pvOverlay')?.classList.contains('open')) pvFocusBody.innerHTML = pvHtml;
  }

  if (headlineInput) {
    headlineInput.addEventListener('input', () => {
      headlineInput.classList.remove('input-error');
      if (headlineError) headlineError.classList.remove('show');
    });
  }

  if (briefInput && briefCount) {
    briefInput.addEventListener('input', () => {
      briefCount.textContent = String(briefInput.value.length);
    });
  }

  [headlineInput, document.getElementById('subheadInput'), briefInput].forEach(el => {
    if (el) el.addEventListener('input', scheduleAutosave);
  });

  document.addEventListener('click', (e) => {
    const stp = e.target.closest('.stp');
    if (stp && document.getElementById('addNewsApp')?.contains(stp)) {
      const target = +stp.dataset.go;
      if (target) showStep(target);
      return;
    }

    const next = e.target.closest('#nextBtn');
    if (next && document.getElementById('addNewsApp')?.contains(next)) {
      const cur = getCurrentStep();
      if (cur < 4 && validateStep(cur)) showStep(cur + 1);
      return;
    }

    const back = e.target.closest('#backBtn');
    if (back && document.getElementById('addNewsApp')?.contains(back)) {
      const cur = getCurrentStep();
      if (cur > 1) showStep(cur - 1);
    }
  }, { signal });

  window.showAddNewsStep = showStep;

  // Notes thread & post-publish resets
  const ntSend = document.getElementById('ntSend');
  if (ntSend) {
    ntSend.onclick = () => {
      const ta = document.getElementById('ntInput');
      const text = ta ? ta.value.trim() : '';
      if (!text) { if (ta) ta.focus(); return; }
      const ntList = document.getElementById('ntList');
      if (ntList) {
        const item = document.createElement('div');
        item.className = 'nt-item sub';
        item.innerHTML = '<div class="nt-head"><b>Staff</b><span class="nt-role sub">Desk</span><span class="nt-time">Just now</span></div><div class="nt-body">' + esc(text) + '</div>';
        ntList.appendChild(item);
      }
      if (ta) ta.value = '';
      miniToast('Note added to newsroom thread');
    };
  }

  const addMediaAfter = document.getElementById('addMediaAfter');
  if (addMediaAfter) {
    addMediaAfter.onclick = () => {
      const rc = document.getElementById('reviewCard');
      if (rc) rc.style.display = '';
      const wn = document.getElementById('wizardNav');
      if (wn) wn.style.display = '';
      const sc = document.getElementById('successCard');
      if (sc) sc.classList.remove('show');
      showStep(2);
    };
  }

  const sentBackBtn = document.getElementById('sentBackBtn');
  if (sentBackBtn) {
    sentBackBtn.onclick = () => {
      const rc = document.getElementById('reviewCard');
      if (rc) rc.style.display = '';
      const wn = document.getElementById('wizardNav');
      if (wn) wn.style.display = '';
      const sentCard = document.getElementById('sentCard');
      if (sentCard) sentCard.classList.remove('show');
      showStep(1);
    };
  }

  // Tags autocomplete
  const tagBox = document.getElementById('tagBox');
  const tagInput = document.getElementById('tagInput');
  const tagSuggest = document.getElementById('tagSuggest');
  let hlIndex = -1;

  function renderTagSuggest(q) {
    if (!tagSuggest) return;
    const matches = SAVED_TAGS.filter(t => t[0].includes(q)).slice(0, 7);
    let html = matches.map(t =>
      '<div class="tag-opt" data-name="' + t[0] + '"><span class="hash">#' + t[0] + '</span><span class="uses">' + t[1] + ' stories</span></div>'
    ).join('');
    if (q && !SAVED_TAGS.some(t => t[0] === q)) {
      html += '<div class="tag-opt" data-name="' + q + '"><span class="hash">Create #' + q + '</span><span class="uses">new tag</span></div>';
    }
    if (!html) {
      tagSuggest.classList.remove('open');
      return;
    }
    tagSuggest.innerHTML = html;
    tagSuggest.classList.add('open');
    hlIndex = -1;
    tagSuggest.querySelectorAll('.tag-opt').forEach(opt => {
      opt.onmousedown = e => {
        e.preventDefault();
        commitTag(opt.dataset.name);
      };
    });
  }

  function commitTag(name) {
    if (!name) return;
    name = name.replace(/^#/, '').trim().toLowerCase();
    if (tagInput) tagInput.value = '';
    if (tagSuggest) tagSuggest.classList.remove('open');

    if (tagBox) {
      const chip = document.createElement('span');
      chip.className = 'tag-chip';
      chip.dataset.name = name;
      chip.innerHTML = '#' + esc(name) + ' <button type="button" aria-label="Remove">✕</button>';
      const btn = chip.querySelector('button');
      if (btn) btn.onclick = () => chip.remove();
      tagBox.insertBefore(chip, tagInput);
    }

    const wireComponent = getWireComponent();
    if (wireComponent) wireComponent.addTag(name);
    syncPreview();
  }

  if (tagInput) {
    tagInput.oninput = () => {
      const v = tagInput.value;
      if (v.startsWith('#')) renderTagSuggest(v.slice(1).toLowerCase());
      else if (tagSuggest) tagSuggest.classList.remove('open');
    };

    tagInput.onkeydown = e => {
      const opts = tagSuggest ? tagSuggest.querySelectorAll('.tag-opt') : [];
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        if (!opts.length) return;
        e.preventDefault();
        hlIndex = e.key === 'ArrowDown' ? (hlIndex + 1) % opts.length : (hlIndex - 1 + opts.length) % opts.length;
        opts.forEach((o, i) => o.classList.toggle('hl', i === hlIndex));
      } else if (e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        if (tagSuggest && tagSuggest.classList.contains('open') && hlIndex >= 0 && opts[hlIndex]) {
          commitTag(opts[hlIndex].dataset.name);
        } else if (tagInput.value.trim()) {
          commitTag(tagInput.value);
        }
      } else if (e.key === 'Escape') {
        if (tagSuggest) tagSuggest.classList.remove('open');
      }
    };
  }

  // Access segmented control
  document.querySelectorAll('input[name="access"]').forEach(radio => {
    radio.onchange = () => {
      const isExc = document.querySelector('input[name="access"]:checked')?.value === 'exclusive';
      document.getElementById('exclusiveOpts')?.classList.toggle('show', isExc);
      syncPreview();
    };
  });

  // Live preview fullscreen focus overlay
  const pvOverlay = document.getElementById('pvOverlay');
  const pvFocus = document.getElementById('pvFocus');
  const pvExpand = document.getElementById('pvExpand');
  if (pvExpand) {
    pvExpand.onclick = () => {
      syncPreview();
      const pvBody = document.getElementById('pvBody');
      const pvFocusBody = document.getElementById('pvFocusBody');
      if (pvFocusBody && pvBody) pvFocusBody.innerHTML = pvBody.innerHTML;
      pvOverlay?.classList.add('open');
    };
  }
  const pvFocusClose = document.getElementById('pvFocusClose');
  if (pvFocusClose) pvFocusClose.onclick = () => pvOverlay?.classList.remove('open');
  document.querySelectorAll('#pvDevSeg button').forEach(b => {
    b.onclick = () => {
      document.querySelectorAll('#pvDevSeg button').forEach(x => x.classList.toggle('active', x === b));
      if (pvFocus) pvFocus.className = 'pv-focus dev-' + b.dataset.dev;
    };
  });

  document.querySelectorAll('#headlineInput, #subheadInput, #briefInput, #catSelect, #authorInput')
    .forEach(el => el.addEventListener('input', syncPreview));

  return { showStep, syncPreview };
}
