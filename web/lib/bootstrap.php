<?php
declare(strict_types=1);

require __DIR__ . '/Patients.php';
require __DIR__ . '/Escl.php';
require __DIR__ . '/PdfWriter.php';
require __DIR__ . '/Jobs.php';

final class Problem extends RuntimeException
{
    /** @param string $stage 'scan' | 'save' | 'input' */
    public function __construct(string $message, public string $stage = 'input', public ?string $token = null)
    {
        parent::__construct($message);
    }
}

function scanmate_config(): array
{
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $defaults = require __DIR__ . '/../config.sample.php';
    $file = getenv('SCANMATE_CONFIG') ?: __DIR__ . '/../config.php';
    $user = is_file($file) ? require $file : [];
    $cfg = array_merge($defaults, is_array($user) ? $user : []);
    $cfg['configured'] = is_file($file);
    // Scanner list: the user's 'scanners', else their single scanner_url, else the sample's list.
    if (is_array($user) && isset($user['scanners']) && is_array($user['scanners'])) {
        $cfg['scanners'] = $user['scanners'];
    } elseif (is_array($user) && isset($user['scanner_url'])) {
        $cfg['scanners'] = ['default' => ['name' => $user['scanner_name'] ?? 'Scanner', 'url' => $user['scanner_url']]];
    }
    if (!$cfg['work_dir']) $cfg['work_dir'] = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'scanmate';
    if (!is_dir($cfg['work_dir'])) @mkdir($cfg['work_dir'], 0770, true);
    if (!$cfg['log_file']) $cfg['log_file'] = $cfg['work_dir'] . DIRECTORY_SEPARATOR . 'scanmate.log';
    return $cfg;
}

/** @return array<string, array{name:string, url:string}> scanner id => settings */
function scanmate_scanners(): array
{
    $out = [];
    foreach (scanmate_config()['scanners'] ?? [] as $id => $sc) {
        if (!is_array($sc) || empty($sc['url'])) continue;
        $out[(string)$id] = ['name' => (string)($sc['name'] ?? $id)] + $sc;
    }
    return $out;
}

/** Config with the chosen scanner's address and any per-scanner overrides applied (unknown/empty id = first scanner). */
function scanmate_scanner_config(?string $id): array
{
    $cfg = scanmate_config();
    $all = scanmate_scanners();
    if (!$all) throw new Problem('No scanners are set up. Add them under \'scanners\' in config.php.', 'setup');
    if ($id === null || $id === '' || !isset($all[$id])) $id = array_key_first($all);
    $sc = $all[$id];
    foreach (['source', 'duplex', 'dpi', 'colour', 'paper', 'jpeg_quality', 'scanner_verify_tls', 'scan_timeout'] as $k) {
        if (array_key_exists($k, $sc)) $cfg[$k] = $sc[$k];
    }
    if (array_key_exists('verify_tls', $sc)) $cfg['scanner_verify_tls'] = $sc['verify_tls'];
    $cfg['scanner_id'] = $id;
    $cfg['scanner_url'] = $sc['url'];
    $cfg['scanner_name'] = $sc['name'];
    return $cfg;
}

/** PHP extensions the app needs that are missing in this PHP (the web server's PHP can differ from the command line's). */
function scanmate_missing_extensions(): array
{
    $missing = [];
    if (!function_exists('curl_init')) $missing[] = 'curl';
    if (!class_exists('DOMDocument')) $missing[] = 'dom';
    return $missing;
}

function scanmate_extension_help(array $missing): string
{
    $ini = php_ini_loaded_file() ?: '(no php.ini loaded - create one next to php-cgi.exe)';
    $lines = implode(' and ', array_map(fn($e) => "extension=$e", $missing));
    return 'PHP on this server is missing the ' . implode(' and ', $missing) . ' extension' . (count($missing) > 1 ? 's' : '')
        . ". Turn on $lines in $ini, then recycle the IIS application pool.";
}

// ------------------------------------------------------------------ sign-in (LecAuth)

/**
 * Requires a signed-in user via LecAuth (config 'auth_guard'), or stops the request:
 * pages go to the sign-in page, API calls ($api) get a 401 JSON reply.
 * Returns null when sign-in is turned off ('auth_guard' => null).
 * Requests sent with "X-Background: 1" (the page's own timers) don't count as activity.
 */
function scanmate_require_user(bool $api): ?array
{
    $guard = scanmate_config()['auth_guard'] ?? null;
    if (!$guard) return null;
    if (!is_file($guard)) {
        $msg = "ScanMate is set to require sign-in, but the sign-in component is missing ($guard). Check auth_guard in config.php.";
        scanmate_log($msg);
        http_response_code(500);
        if ($api) {
            header('Content-Type: application/json; charset=utf-8');
            exit(json_encode(['ok' => false, 'stage' => 'setup', 'message' => $msg]));
        }
        header('Content-Type: text/plain; charset=utf-8');
        exit($msg);
    }
    require_once $guard;
    return lec_auth_require(['api' => $api]);
}

/** The signed-in user (username, name, ...) or null. */
function scanmate_user(): ?array
{
    return function_exists('lec_auth_user') ? lec_auth_user() : null;
}

// ------------------------------------------------------------------ archive scan log

/** One CSV line. Cells that Excel would treat as a formula are prefixed with ' so they stay text. */
function scanmate_csv_line(array $cells): string
{
    $out = [];
    foreach ($cells as $c) {
        $c = preg_replace('/[\r\n]+/', ' ', (string)$c) ?? '';
        if ($c !== '' && strpbrk($c[0], "=+-@\t") !== false) $c = "'" . $c;
        $out[] = preg_match('/[",;]|^\s|\s$/', $c) ? '"' . str_replace('"', '""', $c) . '"' : $c;
    }
    return implode(',', $out) . "\r\n";
}

const SCANMATE_SCAN_LOG_HEADER = ['Date', 'Time', 'Name', 'Username', 'Action', 'Patient', 'Folder', 'File', 'Pages', 'Scanner'];

/**
 * Adds a line to the scan log in the archive (config 'scan_log', relative to archive_path).
 * Returns an error message if it could not be written, else null. Never throws:
 * the document is already saved by the time this runs.
 */
function scanmate_scan_log(array $row): ?string
{
    $cfg = scanmate_config();
    if (empty($cfg['scan_log'])) return null;
    return scanmate_scan_log_to(scanmate_scan_log_path($cfg), $row);
}

/** Full path of the scan log: as given if absolute, else relative to the archive (older configs). */
function scanmate_scan_log_path(array $cfg): string
{
    $log = (string)$cfg['scan_log'];
    if (preg_match('#^([A-Za-z]:[\\\\/]|[\\\\/])#', $log)) return $log;
    return rtrim($cfg['archive_path'], '\\/') . DIRECTORY_SEPARATOR . $log;
}

function scanmate_scan_log_to(string $file, array $row): ?string
{
    $ok = false;
    $dir = dirname($file);
    if (!is_dir($dir)) @mkdir($dir, 0770, true);
    $h = @fopen($file, 'a');
    if ($h === false) {
        $err = error_get_last()['message'] ?? 'cannot open';
        scanmate_log("Scan log not written ($file): $err");
        return 'The document was saved, but the scan log in the archive could not be updated.';
    }
    try {
        flock($h, LOCK_EX);
        clearstatcache(true, $file);
        $text = (fstat($h)['size'] ?? 0) === 0 ? "\xEF\xBB\xBF" . scanmate_csv_line(SCANMATE_SCAN_LOG_HEADER) : '';
        $text .= scanmate_csv_line($row);
        $ok = fwrite($h, $text) === strlen($text);
        fflush($h);
    } finally {
        flock($h, LOCK_UN);
        fclose($h);
    }
    if (!$ok) {
        scanmate_log("Scan log write incomplete ($file)");
        return 'The document was saved, but the scan log in the archive could not be updated.';
    }
    return null;
}

function scanmate_log(string $msg): void
{
    $cfg = scanmate_config();
    $u = scanmate_user();
    $who = $u ? $u['username'] : ($_SERVER['AUTH_USER'] ?? $_SERVER['REMOTE_USER'] ?? '');
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
    @file_put_contents($cfg['log_file'], date('Y-m-d H:i:s') . " [$ip" . ($who ? " $who" : '') . "] $msg\r\n", FILE_APPEND | LOCK_EX);
}
