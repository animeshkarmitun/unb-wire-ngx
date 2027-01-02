/**
 * In-editor Find & Replace bar for the Add News Quill editor.
 */

export function initFindReplace(ctx) {
  const { state } = ctx;

  const frBar = document.getElementById('frBar');
  const frFind = document.getElementById('frFind');
  const frCount = document.getElementById('frCount');
  let frMatches = [];
  let frIdx = -1;

  function jumpToMatch() {
    if (!state.quill || frIdx < 0 || frIdx >= frMatches.length) return;
    state.quill.setSelection(frMatches[frIdx], frFind.value.length, 'user');
    if (frCount) frCount.textContent = (frIdx + 1) + ' of ' + frMatches.length;
  }

  function runFind() {
    if (!state.quill || !frFind) return;
    const q = frFind.value;
    frMatches = [];
    if (q) {
      const lower = state.quill.getText().toLowerCase();
      const needle = q.toLowerCase();
      let i = 0;
      while ((i = lower.indexOf(needle, i)) !== -1) {
        frMatches.push(i);
        i += needle.length;
      }
    }
    frIdx = frMatches.length ? 0 : -1;
    if (frCount) frCount.textContent = frMatches.length ? frMatches.length + ' found' : (q ? 'No matches' : '0 found');
    if (frIdx >= 0) jumpToMatch();
  }

  function toggleFindBar(show) {
    if (!frBar) return;
    const willShow = show !== undefined ? show : frBar.hidden;
    frBar.hidden = !willShow;
    if (willShow && frFind) {
      frFind.focus();
      frFind.select();
      runFind();
    } else if (state.quill) {
      state.quill.focus();
    }
  }

  if (frFind) frFind.oninput = runFind;
  const frNext = document.getElementById('frNext');
  if (frNext) frNext.onclick = () => { if (!frMatches.length) return; frIdx = (frIdx + 1) % frMatches.length; jumpToMatch(); };
  const frPrev = document.getElementById('frPrev');
  if (frPrev) frPrev.onclick = () => { if (!frMatches.length) return; frIdx = (frIdx - 1 + frMatches.length) % frMatches.length; jumpToMatch(); };
  const frClose = document.getElementById('frClose');
  if (frClose) frClose.onclick = () => toggleFindBar(false);

  return { toggleFindBar };
}
