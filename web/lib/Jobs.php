<?php
declare(strict_types=1);

/**
 * A scanned document waiting to be (or already) filed. Pages are kept in the work folder so that
 * a failed save can be retried without re-scanning, and so more pages can be added to a saved PDF.
 */
final class Jobs
{
    public static function dir(string $token): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) throw new Problem('That scan has expired. Please scan again.', 'scan');
        return scanmate_config()['work_dir'] . DIRECTORY_SEPARATOR . 'job-' . $token;
    }

    public static function load(string $token): array
    {
        $f = self::dir($token) . DIRECTORY_SEPARATOR . 'job.json';
        if (!is_file($f)) throw new Problem('That scan has expired. Please scan again.', 'scan');
        return json_decode((string)file_get_contents($f), true);
    }

    private static function store(array $job): void
    {
        file_put_contents(self::dir($job['token']) . DIRECTORY_SEPARATOR . 'job.json', json_encode($job, JSON_PRETTY_PRINT));
    }

    /** @param list<string> $pages */
    public static function create(string $patient, string $sub, array $pages, int $dpi, string $scanner = '', ?array $user = null): array
    {
        self::cleanup();
        $token = bin2hex(random_bytes(16));
        $dir = self::dir($token);
        if (!@mkdir($dir, 0770, true)) {
            throw new Problem('ScanMate could not keep the scan in its work folder (' . scanmate_config()['work_dir'] . '). Check the web server can write there.', 'scan');
        }
        $job = ['token' => $token, 'patient' => $patient, 'subfolder' => $sub, 'dpi' => $dpi,
                'scanner' => $scanner, 'pages' => 0, 'file' => null, 'saved_pages' => 0, 'created' => time(),
                // who scanned it: their full name goes in the PDF's Author field
                'user' => $user['username'] ?? '', 'user_name' => $user['name'] ?? ''];
        return self::addPages($job, $pages);
    }

    /** @param list<string> $pages */
    public static function addPages(array $job, array $pages): array
    {
        $dir = self::dir($job['token']);
        foreach ($pages as $jpg) {
            $job['pages']++;
            file_put_contents($dir . DIRECTORY_SEPARATOR . sprintf('page-%03d.jpg', $job['pages']), $jpg);
        }
        self::store($job);
        return $job;
    }

    public static function page(string $token, int $n): string
    {
        $f = self::dir($token) . DIRECTORY_SEPARATOR . sprintf('page-%03d.jpg', $n);
        if (!is_file($f)) throw new Problem('No such page.');
        return $f;
    }

    /**
     * Writes the document into the patient's folder and adds a line to the archive scan log.
     * $user is whoever is saving now (for the log); the PDF's Author stays the person who
     * scanned the first page. Throws Problem(stage 'save') on failure. A scan-log problem
     * doesn't fail the save: it comes back as $job['warning'].
     */
    public static function save(array $job, ?array $user = null): array
    {
        $cfg = scanmate_config();
        try {
            $target = Patients::subfolderPath($cfg['archive_path'], $job['patient'], $job['subfolder']);
        } catch (Problem $p) {
            throw new Problem($p->getMessage() . ' The scan is kept: fix this, then press Try saving again.', 'save', $job['token']);
        }
        $dir = self::dir($job['token']);
        $jpegs = [];
        for ($i = 1; $i <= $job['pages']; $i++) $jpegs[] = (string)file_get_contents($dir . DIRECTORY_SEPARATOR . sprintf('page-%03d.jpg', $i));

        $isPdf = $cfg['format'] !== 'jpg';
        if (!$isPdf && count($jpegs) > 1) {
            throw new Problem('Several pages can only be saved as one PDF. Set format to pdf in config.php, or scan one page at a time.', 'save', $job['token']);
        }
        $data = $isPdf ? PdfWriter::build($jpegs, (int)$job['dpi'], $job['patient'] . ' - ' . $job['subfolder'], (string)($job['user_name'] ?? '')) : $jpegs[0];

        $firstSave = $job['file'] === null;
        $name = $job['file'];
        if ($name === null) {
            $base = Patients::cleanForFile(strtr($cfg['filename_pattern'], [
                '{patient}' => $job['patient'],
                '{subfolder}' => $job['subfolder'],
                '{date}' => date('Y-m-d', $job['created']),
                '{time}' => date('His', $job['created']),
            ])) ?: 'scan';
            $ext = $isPdf ? '.pdf' : '.jpg';
            $name = $base . $ext;
            for ($n = 2; file_exists($target . DIRECTORY_SEPARATOR . $name); $n++) $name = "{$base}_$n$ext";
        }
        $final = $target . DIRECTORY_SEPARATOR . $name;
        $tmp = $final . '.saving';
        $ok = @file_put_contents($tmp, $data) === strlen($data);
        if ($ok) $ok = @rename($tmp, $final);
        if (!$ok) {
            @unlink($tmp);
            $err = error_get_last()['message'] ?? '';
            scanmate_log("Save failed {$job['patient']}\\{$job['subfolder']}\\$name: $err");
            throw new Problem('The scan worked but could not be saved to the patient archive (the network drive may be unavailable or full, or the web server may not have permission to write there). The scan is kept: press Try saving again.', 'save', $job['token']);
        }
        $job['file'] = $name;
        $job['saved_pages'] = $job['pages'];
        self::store($job);
        scanmate_log("Saved {$job['patient']}\\{$job['subfolder']}\\$name ({$job['pages']} page(s), " . strlen($data) . ' bytes)');

        $who = $user ?? ['username' => $job['user'] ?? '', 'name' => $job['user_name'] ?? ''];
        $scanners = scanmate_scanners();
        $job['warning'] = scanmate_scan_log([
            date('Y-m-d'), date('H:i:s'), $who['name'] ?? '', $who['username'] ?? '',
            $firstSave ? 'Saved' : 'Pages added',
            $job['patient'], $job['subfolder'], $name, $job['pages'],
            $scanners[$job['scanner'] ?? '']['name'] ?? ($job['scanner'] ?? ''),
        ]);
        return $job;
    }

    /** Removes scans older than a day. */
    public static function cleanup(): void
    {
        $root = scanmate_config()['work_dir'];
        foreach (glob($root . DIRECTORY_SEPARATOR . 'job-*', GLOB_ONLYDIR) ?: [] as $d) {
            if (filemtime($d) < time() - 86400) {
                foreach (glob($d . DIRECTORY_SEPARATOR . '*') ?: [] as $f) @unlink($f);
                @rmdir($d);
            }
        }
    }
}
