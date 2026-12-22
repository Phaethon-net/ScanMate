<?php
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';

header('Cache-Control: no-store');
$cfg = scanmate_config();
$user = scanmate_require_user(true);   // 401 JSON if not signed in (the page then goes to the sign-in page)
$action = $_GET['action'] ?? '';
$in = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    // Simple CSRF guard: browsers only send this header from our own page's fetch().
    if (($_SERVER['HTTP_X_SCANMATE'] ?? '') !== '1') { http_response_code(403); exit; }
}

function reply(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function job_reply(array $job): never
{
    reply(['ok' => true, 'token' => $job['token'], 'pages' => $job['pages'], 'file' => $job['file'],
           'patient' => $job['patient'], 'subfolder' => $job['subfolder'], 'warning' => $job['warning'] ?? null]);
}

/** Only one scan at a time across all browsers: the scanner can't do two. */
function with_scanner_lock(string $scannerId, callable $fn): mixed
{
    $cfg = scanmate_config();
    $h = fopen($cfg['work_dir'] . DIRECTORY_SEPARATOR . 'scanner-' . md5($scannerId) . '.lock', 'c');
    $until = time() + 30;
    while (!flock($h, LOCK_EX | LOCK_NB)) {
        if (time() > $until) throw new Problem('Someone else is scanning right now. Wait for them to finish, then try again.', 'scan');
        usleep(500_000);
    }
    try { return $fn(); } finally { flock($h, LOCK_UN); fclose($h); }
}

try {
    if (($missing = scanmate_missing_extensions()) && $action !== 'config') {
        throw new Problem(scanmate_extension_help($missing), 'setup');
    }
    switch ($action) {
        case 'ping':   // the person is using the page (typing, clicking): keeps their sign-in alive
            reply(['ok' => true]);

        case 'config':
            reply(['ok' => true, 'configured' => $cfg['configured'], 'setup_problem' => ($m = scanmate_missing_extensions()) ? scanmate_extension_help($m) : null, 'scanners' => array_map(fn($id) => (function ($c) {
                       return ['id' => $c['scanner_id'], 'name' => $c['scanner_name'], 'source' => $c['source'], 'dpi' => $c['dpi'], 'colour' => $c['colour']];
                   })(scanmate_scanner_config((string)$id)), array_keys(scanmate_scanners())),
                   'format' => $cfg['format']]);

        case 'patients':
            reply(['ok' => true] + Patients::all($cfg['archive_path']));

        case 'subfolders':
            reply(['ok' => true, 'subfolders' => Patients::subfolders($cfg['archive_path'], (string)($_GET['patient'] ?? ''))]);

        case 'mkdir':
            $name = Patients::createSubfolder($cfg['archive_path'], (string)($in['patient'] ?? ''), (string)($in['name'] ?? ''));
            reply(['ok' => true, 'name' => $name, 'subfolders' => Patients::subfolders($cfg['archive_path'], (string)$in['patient'])]);

        case 'status':
            $e = new Escl(scanmate_scanner_config((string)($_GET['scanner'] ?? '')));
            $caps = $e->capabilities();
            $st = $e->status();
            reply(['ok' => true, 'state' => $st['state'], 'adf' => $st['adf'], 'model' => $caps['make_model'],
                   'sources' => array_keys($caps['sources'])]);

        case 'scan':
            set_time_limit((int)$cfg['scan_timeout'] + 60);
            $patient = (string)($in['patient'] ?? '');
            $sub = (string)($in['subfolder'] ?? '');
            Patients::subfolderPath($cfg['archive_path'], $patient, $sub);   // check before scanning
            $sc = scanmate_scanner_config((string)($in['scanner'] ?? ''));
            [$pages, $dpi] = with_scanner_lock($sc['scanner_id'], function () use ($sc) {
                $e = new Escl($sc);
                $p = $e->scan();
                return [$p, $e->lastDpi];
            });
            $job = Jobs::create($patient, $sub, $pages, $dpi, $sc['scanner_id'], $user);
            $job = Jobs::save($job, $user);
            job_reply($job);

        case 'addpage':
            set_time_limit((int)$cfg['scan_timeout'] + 60);
            $job = Jobs::load((string)($in['token'] ?? ''));
            if ($cfg['format'] === 'jpg') throw new Problem('Extra pages need format pdf in config.php.');
            // Same scanner as the first page, unless the page now asks for a different one.
            $sc = scanmate_scanner_config((string)($in['scanner'] ?? $job['scanner'] ?? ''));
            $pages = with_scanner_lock($sc['scanner_id'], fn() => (new Escl($sc))->scan());
            $job = Jobs::addPages($job, $pages);
            $job = Jobs::save($job, $user);
            job_reply($job);

        case 'save':   // retry a failed save without re-scanning
            $job = Jobs::save(Jobs::load((string)($in['token'] ?? '')), $user);
            job_reply($job);

        case 'page':   // preview image of a scanned page
            $f = Jobs::page((string)($_GET['token'] ?? ''), (int)($_GET['n'] ?? 1));
            header('Content-Type: image/jpeg');
            header('Content-Length: ' . filesize($f));
            readfile($f);
            exit;

        default:
            reply(['ok' => false, 'message' => 'Unknown action'], 404);
    }
} catch (Problem $p) {
    if ($p->stage !== 'input') scanmate_log("Problem ($p->stage): " . $p->getMessage());
    reply(['ok' => false, 'stage' => $p->stage, 'message' => $p->getMessage(), 'token' => $p->token]);
} catch (Throwable $t) {
    scanmate_log('Error: ' . $t);
    reply(['ok' => false, 'stage' => 'error', 'message' => 'Something went wrong inside ScanMate: ' . $t->getMessage()], 500);
}
