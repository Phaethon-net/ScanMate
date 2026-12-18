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
    if (!$cfg['work_dir']) $cfg['work_dir'] = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'scanmate';
    if (!is_dir($cfg['work_dir'])) @mkdir($cfg['work_dir'], 0770, true);
    if (!$cfg['log_file']) $cfg['log_file'] = $cfg['work_dir'] . DIRECTORY_SEPARATOR . 'scanmate.log';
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
