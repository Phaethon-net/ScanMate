<?php
// php tests/run.php   - quick checks that need no scanner or web server
declare(strict_types=1);
putenv('SCANMATE_CONFIG=' . sys_get_temp_dir() . '/none.php');
require __DIR__ . '/../lib/bootstrap.php';
$fail = 0;
function check(string $what, $got, $want): void {
    global $fail;
    if ($got === $want) { echo "ok   $what\n"; return; }
    $fail++; echo "FAIL $what\n  got:  " . var_export($got, true) . "\n  want: " . var_export($want, true) . "\n";
}
// The app needs these. Note: IIS may use a different php.ini from the command line,
// so the page itself also warns if they're missing there.
echo 'php.ini: ' . (php_ini_loaded_file() ?: 'none') . "\n";
check('curl extension loaded', function_exists('curl_init'), true);
check('dom extension loaded', class_exists('DOMDocument'), true);
check('simple', Patients::parse('SMITH_Mary_01-02-1950'), ['surnames' => 'SMITH', 'forenames' => 'Mary', 'dob' => '01-02-1950']);
check('double names', Patients::parse('SMITH_JONES_Mary_Ann_03-04-1960'), ['surnames' => 'SMITH JONES', 'forenames' => 'Mary Ann', 'dob' => '03-04-1960']);
check('apostrophe', Patients::parse("O'BRIEN_Sean_12-12-1980")['surnames'], "O'BRIEN");
check('accented caps', Patients::parse('ÉLODIE_Anne_01-01-2001')['surnames'], 'ÉLODIE');
check('all caps', Patients::parse('SMITH_MARY_01-02-1950')['forenames'], 'MARY');
check('surname not caps', Patients::parse('Smith_Mary_01-02-1950')['surnames'], 'Smith');
check('bad date', Patients::parse('DOE_John_31-02-2000'), null);
check('no date', Patients::parse('DOE_John'), null);
check('safe name', Patients::isSafeName('Letters 2026'), true);
check('traversal', Patients::isSafeName('..'), false);
check('separator', Patients::isSafeName('a\\b'), false);
check('device name', Patients::isSafeName('CON'), false);
// PDF from a JPEG. Only the JPEG header is read, so a bare header is enough (no GD needed).
$jpg = "\xFF\xD8"                                            // SOI
     . "\xFF\xE0" . pack('n', 16) . "JFIF\0\x01\x01\x01" . pack('nn', 300, 300) . "\0\0"   // APP0
     . "\xFF\xC0" . pack('n', 17) . "\x08" . pack('nn', 3508, 2480) . "\x03"                // SOF0 8-bit, h, w, 3 comps
     . "\x01\x22\x00\x02\x11\x01\x03\x11\x01"
     . "\xFF\xD9";                                            // EOI
check('jpeg info', PdfWriter::jpegInfo($jpg), ['w' => 2480, 'h' => 3508, 'c' => 3, 'dpi' => 300]);
$pdf = PdfWriter::build([$jpg, $jpg], 300, 'T');
check('pdf header', substr($pdf, 0, 8), '%PDF-1.4');
check('pdf A4 page', str_contains($pdf, '/MediaBox [0 0 595.2 841.92]'), true);
check('pdf 2 pages', str_contains($pdf, '/Count 2'), true);
// A scanner that ignores the settings and sends 200 dpi (Brother did, with text/xml):
// the page must come out at its real size from the JPEG's own dpi, not shrunk to 2/3.
$jpg200 = "\xFF\xD8"
     . "\xFF\xE0" . pack('n', 16) . "JFIF\0\x01\x01\x01" . pack('nn', 200, 200) . "\0\0"
     . "\xFF\xC0" . pack('n', 17) . "\x08" . pack('nn', 2195, 1680) . "\x03"
     . "\x01\x22\x00\x02\x11\x01\x03\x11\x01"
     . "\xFF\xD9";
check('jpeg info 200 dpi', PdfWriter::jpegInfo($jpg200)['dpi'], 200);
check('pdf page uses JPEG dpi, not asked-for dpi', str_contains(PdfWriter::build([$jpg200], 300), '/MediaBox [0 0 604.8 790.2]'), true);
// No usable density (units 0 = aspect ratio only): fall back to the dpi asked for.
$jpgNoDpi = str_replace("JFIF\0\x01\x01\x01" . pack('nn', 300, 300), "JFIF\0\x01\x01\x00" . pack('nn', 1, 1), $jpg);
check('jpeg info no dpi', PdfWriter::jpegInfo($jpgNoDpi)['dpi'], null);
check('pdf page falls back to asked-for dpi', str_contains(PdfWriter::build([$jpgNoDpi], 300), '/MediaBox [0 0 595.2 841.92]'), true);
// Dots per centimetre (units 2): 118 dots/cm = 300 dpi.
$jpgCm = str_replace("JFIF\0\x01\x01\x01" . pack('nn', 300, 300), "JFIF\0\x01\x01\x02" . pack('nn', 118, 118), $jpg);
check('jpeg info dots/cm', PdfWriter::jpegInfo($jpgCm)['dpi'], 300);
// Who scanned: the PDF's Author is the person's full name; accents survive (UTF-16 text string).
$pdfA = PdfWriter::build([$jpg], 300, 'T', 'Jane Smith');
check('pdf author', str_contains($pdfA, '/Author (Jane Smith)'), true);
check('pdf no author when unknown', str_contains(PdfWriter::build([$jpg], 300, 'T'), '/Author'), false);
check('pdf string ascii', PdfWriter::str('A (b) \\c'), '(A \\(b\\) \\\\c)');
check('pdf string accents', PdfWriter::str('Siân'), '<FEFF0053006900E2006E>');
check('pdf string control chars', PdfWriter::str("a\nb"), '(a b)');
// Scan log CSV lines
check('csv plain', scanmate_csv_line(['2026-12-22', 'Jane Smith', 'SMITH_Mary_01-02-1950', 2]), "2026-12-22,Jane Smith,SMITH_Mary_01-02-1950,2\r\n");
check('csv quotes and commas', scanmate_csv_line(['a,b', 'say "hi"']), "\"a,b\",\"say \"\"hi\"\"\"\r\n");
check('csv formula made text', scanmate_csv_line(['=HYPERLINK("x")', '+1', '@a', '-2']), "\"'=HYPERLINK(\"\"x\"\")\",'+1,'@a,'-2\r\n");
check('csv newlines flattened', scanmate_csv_line(["a\r\nb"]), "a b\r\n");
check('csv header', scanmate_csv_line(SCANMATE_SCAN_LOG_HEADER), "Date,Time,Name,Username,Action,Patient,Folder,File,Pages,Scanner\r\n");
// Scan log file: BOM and header once, then one line per call.
$arch = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'scanmate-test-' . bin2hex(random_bytes(4));
mkdir($arch);
check('scan log written', scanmate_scan_log_to($arch . DIRECTORY_SEPARATOR . 'log.csv', ['d', 't', 'Jane Smith', 'jsmith', 'Saved', 'P', 'F', 'x.pdf', 1, 'S']), null);
scanmate_scan_log_to($arch . DIRECTORY_SEPARATOR . 'log.csv', ['d', 't', 'Bob', 'bob', 'Pages added', 'P', 'F', 'x.pdf', 2, 'S']);
$logText = file_get_contents($arch . DIRECTORY_SEPARATOR . 'log.csv');
check('scan log has BOM + header once', substr_count($logText, 'Date,Time,Name') === 1 && str_starts_with($logText, "\xEF\xBB\xBFDate,"), true);
check('scan log lines', substr_count($logText, "\r\n"), 3);
check('scan log unwritable reports problem', scanmate_scan_log_to($arch, ['x']) !== null, true);   // a folder, not a file
check('scan log folder created if missing', scanmate_scan_log_to($arch . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'log.csv', ['x']), null);
unlink($arch . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'log.csv');
rmdir($arch . DIRECTORY_SEPARATOR . 'logs');
array_map('unlink', glob($arch . DIRECTORY_SEPARATOR . '*'));
rmdir($arch);
check('scan log absolute path kept', scanmate_scan_log_path(['scan_log' => 'C:\\ProgramData\\ScanMate\\logs\\x.csv', 'archive_path' => '\\\\nas\\a']), 'C:\\ProgramData\\ScanMate\\logs\\x.csv');
check('scan log UNC path kept', scanmate_scan_log_path(['scan_log' => '\\\\srv\\logs\\x.csv', 'archive_path' => '\\\\nas\\a']), '\\\\srv\\logs\\x.csv');
check('scan log plain name = archive root', scanmate_scan_log_path(['scan_log' => 'x.csv', 'archive_path' => '\\\\nas\\a\\']), '\\\\nas\\a' . DIRECTORY_SEPARATOR . 'x.csv');
echo $fail ? "\n$fail failed\n" : "\nall passed\n";
exit($fail ? 1 : 0);
