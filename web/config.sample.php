<?php
// ScanMate Web settings. Copy this file to config.php and edit it.
// config.php is never served to browsers (web.config blocks it) and is not committed.
return [
    // Patient archive: the folder that holds SURNAMES_Forenames_dd-mm-yyyy folders.
    // On IIS use a UNC path, not a mapped drive letter: the IIS app pool cannot see
    // drive letters mapped in someone's login session. Example: '\\\\fileserver\\Patients'
    'archive_path' => 'C:\\ScanMateArchive',

    // Scanners. Each one has a short id (the array key), a name shown on the page and its eSCL
    // address. Brother: http://<scanner-ip>/eSCL (or https://<ip>/eSCL). The first is the default;
    // each browser remembers the one last picked. Any of the scan settings below (source, duplex,
    // dpi, colour, paper, jpeg_quality) can also be set per scanner to override them.
    'scanners' => [
        'j6540' => ['name' => 'Brother MFC-J6540DWE', 'url' => 'http://192.168.0.60/eSCL'],
        'l2710' => ['name' => 'Brother MFC-L2710DW', 'url' => 'http://192.168.0.96/eSCL'],
    ],
    // Brother's https port uses a self-signed certificate; leave false to accept it.
    'scanner_verify_tls' => false,

    // (Older single-scanner settings 'scanner_url' and 'scanner_name' still work if 'scanners' is not set.)

    // Scan settings
    'source' => 'Platen',       // 'Platen' (glass) or 'Feeder' (ADF: every sheet in one PDF)
    'duplex' => false,          // Feeder only: scan both sides if the scanner supports it
    'dpi' => 300,
    'colour' => 'RGB24',        // 'RGB24' (colour) or 'Grayscale8'
    'paper' => 'A4',            // 'A4' or 'Letter'
    'format' => 'pdf',          // 'pdf' or 'jpg' (jpg = single page only)
    'jpeg_quality' => null,     // null = scanner default; otherwise 0-100 (eSCL CompressionFactor is used)

    // File name pattern without extension.
    // {patient} whole patient folder name, {subfolder}, {date} yyyy-mm-dd, {time} HHMMSS
    'filename_pattern' => '{patient}_{subfolder}_{date}_{time}',

    // Where scans wait between scanning and saving (and for "add a page").
    // Default: the system temp folder. The app pool must be able to write here.
    'work_dir' => null,

    // Seconds to wait for the scanner (warm-up + scan + transfer) before giving up.
    'scan_timeout' => 120,

    // Log file (null = work_dir\scanmate.log)
    'log_file' => null,

    // Sign-in: path to LecAuth's guard.php, the site-wide sign-in
    // (github.com/Phaethon-net/LecAuth). Everyone must sign in before using ScanMate, and
    // the scan log and PDFs record who scanned. null = no sign-in (anyone who can reach
    // the page can use it, and nobody is recorded).
    'auth_guard' => 'D:\\WebRoot\\auth\\lib\\guard.php',

    // Scan log: a CSV with one line per saved document - date, time, name and username of
    // who saved it, patient, folder, file, pages, scanner. Kept on the web server, outside
    // the web root (it names patients); the folder is created if missing and the app pool
    // needs Modify there. A plain file name (no folder) means the archive root.
    // null = no scan log.
    'scan_log' => 'C:\\ProgramData\\ScanMate\\logs\\ScanMate-log.csv',
];
