<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
$cfg = scanmate_config();
$user = scanmate_require_user(false);   // not signed in: off to the sign-in page, then back here
$v = filemtime(__DIR__ . '/assets/app.js') . filemtime(__DIR__ . '/assets/app.css');
?><!DOCTYPE html>
<html lang="en-GB">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ScanMate</title>
<link rel="stylesheet" href="assets/app.css?v=<?= $v ?>">
</head>
<body>
<header>
  <h1>ScanMate</h1>
  <div id="scanner" title="Scanner status"><span class="dot"></span>
    <label for="scanner-select" class="sr">Scanner</label>
    <select id="scanner-select" aria-label="Scanner">
<?php foreach (scanmate_scanners() as $id => $sc): ?>
      <option value="<?= htmlspecialchars($id) ?>"><?= htmlspecialchars($sc['name']) ?></option>
<?php endforeach; ?>
    </select></div>
<?php if ($user): ?>
  <div id="user"><?= lec_auth_badge_html() ?></div>
<?php endif; ?>
</header>
<?php if ($missing = scanmate_missing_extensions()): ?>
<p class="warn"><?= htmlspecialchars(scanmate_extension_help($missing)) ?></p>
<?php endif; ?>
<?php if (!$cfg['configured']): ?>
<p class="warn">ScanMate isn't set up yet: copy <code>config.sample.php</code> to <code>config.php</code> on the server and set the archive and scanner addresses.</p>
<?php endif; ?>
<main>
  <section id="col-patient">
    <h2><span class="step">1</span> Patient</h2>
    <input id="search" type="search" placeholder="Type surname, forename or date of birth" autocomplete="off" autofocus>
    <ul id="patients" class="list" tabindex="0" role="listbox" aria-label="Patients"></ul>
    <div class="list-foot">
      <span id="patient-count" class="hint"></span>
      <button id="refresh-patients" class="plain small" type="button" title="Reload the patient list from the archive (F5)">Refresh</button>
    </div>
  </section>
  <section id="col-folder">
    <h2><span class="step">2</span> Folder</h2>
    <div id="chosen-patient" class="hint">Choose a patient first.</div>
    <ul id="folders" class="list" tabindex="0" role="listbox" aria-label="Folders"></ul>
    <form id="newfolder" hidden>
      <input id="newfolder-name" placeholder="New folder name" autocomplete="off">
      <button type="submit">Create</button>
      <button type="button" id="newfolder-cancel" class="plain">Cancel</button>
    </form>
    <button id="newfolder-btn" class="plain" disabled>New folder...</button>
  </section>
  <section id="col-go">
    <h2><span class="step">3</span> Scan</h2>
    <p class="hint" id="place-hint">Place the document face down on the glass and close the lid.</p>
    <button id="go" disabled>Go</button>
    <div id="result" hidden>
      <div id="result-title"></div>
      <div id="result-text"></div>
      <div id="result-actions">
        <button id="retry" class="secondary" hidden>Try again</button>
        <button id="retry-save" class="secondary" hidden>Try saving again</button>
        <button id="addpage" class="secondary" hidden>Add another page to this document</button>
      </div>
      <div id="previews"></div>
    </div>
  </section>
</main>
<footer class="hint">Keys: type to search, Enter moves on, Esc goes back to search, F5 or Refresh reloads the patient list (it also reloads by itself every couple of minutes).</footer>
<script src="assets/app.js?v=<?= $v ?>"></script>
</body>
</html>
