<?php
declare(strict_types=1);

/**
 * Patient folders named SURNAMES_Forenames_dd-mm-yyyy, e.g. SMITH_JONES_Mary_Ann_01-02-1950.
 * Leading all-caps parts are surnames, the rest forenames (same rules as the desktop app).
 */
final class Patients
{
    /** @return array{surnames:string, forenames:string, dob:string}|null */
    public static function parse(string $name): ?array
    {
        $parts = array_values(array_filter(explode('_', $name), fn($p) => $p !== ''));
        if (count($parts) < 3) return null;
        $date = array_pop($parts);
        if (!preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', $date, $m) || !checkdate((int)$m[2], (int)$m[1], (int)$m[3])) return null;

        $n = 0;
        while ($n < count($parts) && self::isUpper($parts[$n])) $n++;
        if ($n === count($parts)) $n = count($parts) - 1; // forenames in caps too
        if ($n === 0) $n = 1;                              // surname not in caps
        return [
            'surnames' => implode(' ', array_slice($parts, 0, $n)),
            'forenames' => implode(' ', array_slice($parts, $n)),
            'dob' => $date,
        ];
    }

    private static function isUpper(string $s): bool
    {
        $letters = preg_replace('/[^\p{L}]/u', '', $s) ?? '';
        return $letters !== '' && !preg_match('/\p{Ll}/u', $letters);   // no mbstring needed
    }

    /** @return array{patients: list<array>, skipped:int} */
    public static function all(string $archive): array
    {
        if ($archive === '' || !is_dir($archive)) {
            throw new Problem("The patient archive \"$archive\" can't be reached. Check archive_path in config.php and that the web server's account can read it.");
        }
        $list = [];
        $skipped = 0;
        foreach (new DirectoryIterator($archive) as $f) {
            if ($f->isDot() || !$f->isDir()) continue;
            $name = $f->getFilename();
            $p = self::parse($name);
            if ($p === null) { $skipped++; continue; }
            $list[] = ['id' => $name] + $p;
        }
        usort($list, fn($a, $b) =>
            strcasecmp($a['surnames'], $b['surnames'])
            ?: strcasecmp($a['forenames'], $b['forenames'])
            ?: strcmp(self::sortableDob($a['dob']), self::sortableDob($b['dob'])));
        return ['patients' => $list, 'skipped' => $skipped];
    }

    private static function sortableDob(string $d): string
    {
        return substr($d, 6, 4) . substr($d, 3, 2) . substr($d, 0, 2);
    }

    /** Full path of a patient folder, after checking the name is a real patient folder in the archive. */
    public static function patientPath(string $archive, string $patient): string
    {
        if ($patient === '' || self::parse($patient) === null || !self::isSafeName($patient)) {
            throw new Problem('Choose a patient first.');
        }
        $path = rtrim($archive, '\\/') . DIRECTORY_SEPARATOR . $patient;
        if (!is_dir($path)) throw new Problem("The folder for $patient is no longer in the archive.");
        return $path;
    }

    public static function subfolderPath(string $archive, string $patient, string $sub): string
    {
        $base = self::patientPath($archive, $patient);
        if (!self::isSafeName($sub)) throw new Problem('Choose a folder for the document.');
        $path = $base . DIRECTORY_SEPARATOR . $sub;
        if (!is_dir($path)) throw new Problem("The folder \"$sub\" is no longer in $patient.");
        return $path;
    }

    /** @return list<string> */
    public static function subfolders(string $archive, string $patient): array
    {
        $base = self::patientPath($archive, $patient);
        $out = [];
        foreach (new DirectoryIterator($base) as $f) {
            if (!$f->isDot() && $f->isDir() && $f->getFilename()[0] !== '.') $out[] = $f->getFilename();
        }
        natcasesort($out);
        return array_values($out);
    }

    public static function createSubfolder(string $archive, string $patient, string $name): string
    {
        $base = self::patientPath($archive, $patient);
        $name = trim($name);
        if (!self::isSafeName($name)) {
            throw new Problem('Folder names can\'t be empty or contain \\ / : * ? " < > | and can\'t start or end with a dot.');
        }
        $path = $base . DIRECTORY_SEPARATOR . $name;
        if (is_dir($path)) return $name;
        if (!@mkdir($path)) {
            throw new Problem("Couldn't create \"$name\". Check the web server's account can write to the patient archive.");
        }
        scanmate_log("Created folder $patient\\$name");
        return $name;
    }

    /** One plain folder or file name: no separators, no traversal, nothing Windows rejects. */
    public static function isSafeName(string $n): bool
    {
        return $n !== '' && strlen($n) <= 200
            && !preg_match('#[\\\\/:*?"<>|\x00-\x1F]#', $n)
            && $n[0] !== '.' && !str_ends_with($n, '.') && !str_ends_with($n, ' ')
            && !preg_match('/^(CON|PRN|AUX|NUL|COM\d|LPT\d)(\..*)?$/i', $n);
    }

    public static function cleanForFile(string $s): string
    {
        $s = preg_replace('#[\\\\/:*?"<>|\x00-\x1F]#', '_', $s) ?? '';
        return trim($s, ' .');
    }
}
