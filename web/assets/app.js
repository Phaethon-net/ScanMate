'use strict';
(() => {
  const $ = (id) => document.getElementById(id);
  const els = {
    search: $('search'), patients: $('patients'), count: $('patient-count'), refresh: $('refresh-patients'),
    chosen: $('chosen-patient'), folders: $('folders'), nfBtn: $('newfolder-btn'), nfForm: $('newfolder'),
    nfName: $('newfolder-name'), nfCancel: $('newfolder-cancel'), go: $('go'), placeHint: $('place-hint'),
    result: $('result'), rTitle: $('result-title'), rText: $('result-text'), previews: $('previews'),
    retry: $('retry'), retrySave: $('retry-save'), addPage: $('addpage'),
    scanner: $('scanner'), scannerSel: $('scanner-select'),
  };

  let patients = [];      // [{id, surnames, forenames, dob}]
  let shown = [];         // filtered patients
  let patient = null;     // selected patient id
  let folders = [];
  let folder = null;      // selected subfolder name
  let lastDoc = null;     // {token, patient, subfolder, pages, file} of last saved document
  let failedToken = null; // token of a scan that was made but not saved
  let busy = false;
  let config = {};
  let scanner = null;     // selected scanner {id, name, source, ...}

  // ------------------------------------------------------------------ server calls
  // Sign-in: every call is checked. Calls the page makes by itself (timers) are sent as
  // "background" so they don't count as activity - an unattended page still times out.
  // When the sign-in has ended (idle, time limit, signed out elsewhere) the server answers
  // 401 and we go to the sign-in page, which brings the person back here afterwards.
  let lastActive = Date.now();       // last call that counted as activity
  const PING_MS = 5 * 60 * 1000;     // typing/clicking tells the server at most this often
  let signingIn = false;

  function goSignIn(reply) {
    if (signingIn) return;
    signingIn = true;
    const u = new URL((reply && reply.login) || '/auth/login.php', location.href);
    u.searchParams.set('r', location.pathname + location.search);
    location.assign(u.href);
  }

  async function api(action, body, params = {}, { background = false } = {}) {
    const q = new URLSearchParams({ action, ...params });
    const headers = background ? { 'X-Background': '1' } : {};
    const opts = body
      ? { method: 'POST', headers: { ...headers, 'Content-Type': 'application/json', 'X-ScanMate': '1' }, body: JSON.stringify(body) }
      : { headers };
    let res;
    try { res = await fetch('api.php?' + q, opts); }
    catch { return { ok: false, stage: 'network', message: 'Lost contact with the ScanMate server. Check this computer is on the network, then try again.' }; }
    if (res.status === 401) {
      let j = null;
      try { j = await res.json(); } catch { /* still sign in */ }
      goSignIn(j);
      return { ok: false, stage: 'auth', message: 'Your sign-in has ended. Taking you to the sign-in page...' };
    }
    if (!background) lastActive = Date.now();
    try { return await res.json(); }
    catch { return { ok: false, stage: 'error', message: 'The ScanMate server sent an unexpected reply (HTTP ' + res.status + ').' }; }
  }

  // Typing or clicking counts as activity even when it needs nothing from the server.
  ['keydown', 'pointerdown'].forEach((ev) => document.addEventListener(ev, () => {
    if (Date.now() - lastActive > PING_MS) { lastActive = Date.now(); api('ping'); }
  }, { capture: true, passive: true }));

  // ------------------------------------------------------------------ patients
  // Patient folders are added to the archive by other people and programs while
  // the page stays open, so the list is reloaded: on Refresh / F5, every couple
  // of minutes, when the tab comes back into view, and once when a search finds
  // nothing (the patient may have been added since the last load).
  const AUTO_RELOAD_MS = 120000;     // background reload while the page is open
  const STALE_MS = 30000;            // reload on returning to the tab if older than this
  const NO_MATCH_RELOAD_MS = 15000;  // at most one "search found nothing" reload this often
  let loadSeq = 0;
  let lastLoadStart = 0;

  // quiet: background reload - keep the current list and count on screen while
  // loading, and keep the current list if the reload fails.
  async function loadPatients({ quiet = false } = {}) {
    const seq = ++loadSeq;
    lastLoadStart = Date.now();
    els.refresh.disabled = true;
    if (!quiet) els.count.textContent = 'Loading patients...';
    const r = await api('patients', null, {}, { background: quiet });
    if (seq !== loadSeq) return;   // a newer load was started while we waited
    els.refresh.disabled = false;
    if (!r.ok) {
      if (!quiet || !patients.length) { patients = []; filter(); }
      els.count.textContent = (quiet && patients.length ? "Couldn't refresh the list: " : '') + r.message;
      return;
    }
    patients = r.patients;
    filter();
    const t = new Date();
    els.count.textContent = patients.length + ' patients' + (r.skipped ? ' (' + r.skipped + ' other folders ignored)' : '')
      + ' - updated ' + String(t.getHours()).padStart(2, '0') + ':' + String(t.getMinutes()).padStart(2, '0');
  }

  function matches(p, terms) {
    const hay = (p.surnames + ' ' + p.forenames + ' ' + p.dob).toUpperCase().replace(/-/g, ' ');
    return terms.every((t) => {
      t = t.toUpperCase();
      const asDate = t.replace(/[/.]/g, '-');
      return asDate.includes('-') ? p.dob.includes(asDate) : hay.includes(t);
    });
  }

  function filter() {
    const terms = els.search.value.split(/[\s,_]+/).filter(Boolean);
    shown = patients.filter((p) => matches(p, terms));
    renderPatients();
    if (terms.length && !shown.length && patients.length && Date.now() - lastLoadStart > NO_MATCH_RELOAD_MS) {
      loadPatients({ quiet: true });
    }
  }

  function li(text, extra, selected, onClick) {
    const el = document.createElement('li');
    const a = document.createElement('span'); a.textContent = text; el.appendChild(a);
    if (extra) { const b = document.createElement('span'); b.className = 'dob'; b.textContent = extra; el.appendChild(b); }
    if (selected) el.classList.add('sel');
    el.addEventListener('click', onClick);
    el.setAttribute('role', 'option');
    return el;
  }

  function renderPatients() {
    els.patients.replaceChildren();
    const max = 300;
    shown.slice(0, max).forEach((p) => els.patients.appendChild(
      li(p.surnames + ', ' + p.forenames, p.dob, p.id === patient, () => { selectPatient(p.id); els.patients.focus(); })));
    if (!shown.length) { const e = li(patients.length ? 'No matching patients' : 'No patients', '', false, () => {}); e.className = 'empty'; els.patients.appendChild(e); }
    if (shown.length > max) { const e = li((shown.length - max) + ' more - keep typing to narrow down', '', false, () => {}); e.className = 'empty'; els.patients.appendChild(e); }
    els.patients.querySelector('.sel')?.scrollIntoView({ block: 'nearest' });
  }

  async function selectPatient(id) {
    if (id === patient) { renderPatients(); return; }
    patient = id; folder = null; folders = []; lastDoc = null;
    renderPatients(); renderFolders(); hideResult();
    const p = patients.find((x) => x.id === id);
    els.chosen.textContent = p ? p.surnames + ', ' + p.forenames + ' (' + p.dob + ')' : id;
    const r = await api('subfolders', null, { patient: id });
    if (patient !== id) return;
    if (!r.ok) { els.chosen.textContent = r.message; return; }
    folders = r.subfolders;
    const last = localStorage.getItem('scanmate.lastFolder');
    folder = folders.includes(last) ? last : null;
    renderFolders();
  }

  // ------------------------------------------------------------------ folders
  function renderFolders() {
    els.folders.replaceChildren();
    folders.forEach((f) => els.folders.appendChild(li(f, '', f === folder, () => { selectFolder(f); els.folders.focus(); })));
    if (patient && !folders.length) { const e = li('No folders yet - use New folder', '', false, () => {}); e.className = 'empty'; els.folders.appendChild(e); }
    els.folders.querySelector('.sel')?.scrollIntoView({ block: 'nearest' });
    els.nfBtn.disabled = !patient;
    updateGo();
  }

  function selectFolder(f) {
    if (f !== folder) { lastDoc = null; hideResult(); }
    folder = f;
    localStorage.setItem('scanmate.lastFolder', f);
    renderFolders();
  }

  els.nfBtn.addEventListener('click', () => { els.nfForm.hidden = false; els.nfBtn.hidden = true; els.nfName.value = ''; els.nfName.focus(); });
  els.nfCancel.addEventListener('click', closeNewFolder);
  function closeNewFolder() { els.nfForm.hidden = true; els.nfBtn.hidden = false; }
  els.nfForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const name = els.nfName.value.trim();
    if (!name || !patient) return;
    const r = await api('mkdir', { patient, name });
    if (!r.ok) { alertResult('bad', 'Could not create folder', r.message); return; }
    folders = r.subfolders; closeNewFolder(); selectFolder(r.name); els.folders.focus();
  });

  // ------------------------------------------------------------------ scanning
  function updateGo() {
    els.go.disabled = busy || !patient || !folder;
    els.addPage.disabled = busy;
    els.retry.disabled = busy;
    els.retrySave.disabled = busy;
  }

  function hideResult() { els.result.hidden = true; failedToken = null; }

  function alertResult(kind, title, text) {
    els.result.hidden = false;
    els.result.className = kind;
    els.rTitle.textContent = title;
    els.rText.textContent = text;
    els.retry.hidden = els.retrySave.hidden = els.addPage.hidden = true;
    els.previews.replaceChildren();
  }

  function showPreviews(token, pages) {
    els.previews.replaceChildren();
    for (let n = 1; n <= pages; n++) {
      const img = document.createElement('img');
      img.alt = 'Page ' + n;
      img.src = 'api.php?' + new URLSearchParams({ action: 'page', token, n, t: Date.now() });
      els.previews.appendChild(img);
    }
  }

  async function run(action, body, workingText) {
    if (busy) return;
    busy = true; updateGo();
    els.go.classList.add('working'); els.go.textContent = 'Scanning...';
    alertResult('working', workingText, 'Please wait - leave the lid closed until this finishes.');
    const r = await api(action, body);
    busy = false;
    els.go.classList.remove('working'); els.go.textContent = 'Go';
    if (r.ok) {
      failedToken = null;
      lastDoc = r;
      alertResult('ok', 'Saved', r.file + (r.pages > 1 ? '  (' + r.pages + ' pages)' : '') + '\nin ' + r.patient + ' \\ ' + r.subfolder
        + (r.warning ? '\n\nNote: ' + r.warning + ' Please tell IT.' : ''));
      els.rText.style.whiteSpace = 'pre-line';
      if (config.format !== 'jpg') els.addPage.hidden = false;
      showPreviews(r.token, r.pages);
      refreshStatus();
    } else if (r.stage === 'save' && r.token) {
      failedToken = r.token;
      alertResult('bad', 'Scanned, but not saved', r.message);
      els.retrySave.hidden = false;
      showPreviews(r.token, 1);
    } else {
      alertResult('bad', 'Problem', r.message);
      els.retry.hidden = false;
      els.retry.dataset.action = action;
      refreshStatus();
    }
    updateGo();
    (r.ok ? els.go : (els.retrySave.hidden ? els.retry : els.retrySave)).focus();
  }

  els.go.addEventListener('click', () => {
    lastDoc = null;
    run('scan', { patient, subfolder: folder, scanner: scanner && scanner.id }, 'Scanning on ' + (scanner ? scanner.name : 'the scanner') + '...');
  });
  els.addPage.addEventListener('click', () => {
    if (!lastDoc) return;
    run('addpage', { token: lastDoc.token, scanner: scanner && scanner.id }, 'Scanning the next page...');
  });
  els.retry.addEventListener('click', () => {
    if (els.retry.dataset.action === 'addpage' && lastDoc) els.addPage.click();
    else els.go.click();
  });
  els.retrySave.addEventListener('click', () => { if (failedToken) run('save', { token: failedToken }, 'Saving...'); });

  // ------------------------------------------------------------------ scanner status light
  let statusSeq = 0;
  async function refreshStatus({ background = false } = {}) {
    const seq = ++statusSeq;
    const r = await api('status', null, { scanner: scanner ? scanner.id : '' }, { background });
    if (seq !== statusSeq) return;   // scanner changed while we waited
    els.scanner.className = '';
    if (!r.ok) { els.scanner.classList.add('bad'); els.scanner.title = r.message; return; }
    const ready = r.state === 'Idle';
    els.scanner.classList.add(ready ? 'ok' : r.state === 'Processing' ? 'busy' : 'bad');
    els.scanner.title = (r.model || (scanner && scanner.name)) + ': ' + r.state + (r.adf ? ' / feeder ' + r.adf.replace('ScannerAdf', '') : '');
  }

  // ------------------------------------------------------------------ keyboard
  function moveSel(list, items, current, delta, select) {
    if (!items.length) return;
    let i = items.indexOf(current);
    i = i < 0 ? 0 : Math.max(0, Math.min(items.length - 1, i + delta));
    select(items[i]);
  }

  els.search.addEventListener('input', filter);
  els.search.addEventListener('keydown', (e) => {
    if (e.key === 'ArrowDown') { e.preventDefault(); if (shown.length) { if (!shown.some((p) => p.id === patient)) selectPatient(shown[0].id); els.patients.focus(); } }
    if (e.key === 'Enter') {
      e.preventDefault();
      if (shown.length === 1) { selectPatient(shown[0].id); els.folders.focus(); }
      else if (shown.length) { if (!shown.some((p) => p.id === patient)) selectPatient(shown[0].id); els.patients.focus(); }
    }
  });
  els.patients.addEventListener('keydown', (e) => {
    const ids = shown.map((p) => p.id);
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); moveSel(els.patients, ids, patient, e.key === 'ArrowDown' ? 1 : -1, selectPatient); }
    else if (e.key === 'Enter' && patient) { e.preventDefault(); els.folders.focus(); }
  });
  els.folders.addEventListener('keydown', (e) => {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); moveSel(els.folders, folders, folder, e.key === 'ArrowDown' ? 1 : -1, selectFolder); }
    else if (e.key === 'Enter' && folder) { e.preventDefault(); els.go.focus(); }
  });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') { closeNewFolder(); els.search.focus(); els.search.select(); }
    if (e.key === 'F5') { e.preventDefault(); loadPatients(); }   // Ctrl+F5 still reloads the whole page
    // Typing a letter anywhere (outside inputs) jumps to search.
    if (e.key.length === 1 && !e.ctrlKey && !e.altKey && !e.metaKey && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName)
        && document.activeElement !== els.go && !e.target.closest('button')) {
      els.search.focus();
    }
  });

  function selectScanner(id) {
    scanner = ((config && config.scanners) || []).find((x) => x.id === id) || null;
    if (!scanner) return;
    els.scannerSel.value = scanner.id;
    localStorage.setItem('scanmate.scanner', scanner.id);
    els.placeHint.textContent = scanner.source === 'Feeder'
      ? 'Load the pages face up in the document feeder of the ' + scanner.name + '.'
      : 'Place the document face down on the glass of the ' + scanner.name + ' and close the lid.';
  }

  // ------------------------------------------------------------------ start
  (async () => {
    config = await api('config');
    const list = (config.ok && config.scanners) || [];
    const saved = localStorage.getItem('scanmate.scanner');
    selectScanner((list.find((x) => x.id === saved) || list[0] || {}).id);
    els.scannerSel.disabled = list.length < 2;
    els.scannerSel.addEventListener('change', () => { selectScanner(els.scannerSel.value); refreshStatus(); });
    els.refresh.addEventListener('click', () => loadPatients());
    await loadPatients();
    refreshStatus();
    setInterval(() => { if (!busy) refreshStatus({ background: true }); }, 30000);
    setInterval(() => { if (!busy && !document.hidden) loadPatients({ quiet: true }); }, AUTO_RELOAD_MS);
    document.addEventListener('visibilitychange', () => {
      if (!document.hidden && !busy && Date.now() - lastLoadStart > STALE_MS) loadPatients({ quiet: true });
    });
  })();
})();
