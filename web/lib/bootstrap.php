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

function scanmate_log(string $msg): void
{
    $cfg = scanmate_config();
    $who = $_SERVER['AUTH_USER'] ?? $_SERVER['REMOTE_USER'] ?? '';
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
    @file_put_contents($cfg['log_file'], date('Y-m-d H:i:s') . " [$ip" . ($who ? " $who" : '') . "] $msg\r\n", FILE_APPEND | LOCK_EX);
}
