<?php
// ScanMate Web settings. Copy this file to config.php and edit it.
// config.php is never served to browsers (web.config blocks it) and is not committed.
return [
    // Patient archive: the folder that holds SURNAMES_Forenames_dd-mm-yyyy folders.
    // On IIS use a UNC path, not a mapped drive letter: the IIS app pool cannot see
    // drive letters mapped in someone's login session. Example: '\\\\fileserver\\Patients'
    'archive_path' => 'C:\\ScanMateArchive',

    // Scanner eSCL address. Brother: http://<scanner-ip>/eSCL  (or https://<ip>/eSCL)
    'scanner_url' => 'http://192.168.1.50/eSCL',
    // Brother's https port uses a self-signed certificate; leave false to accept it.
    'scanner_verify_tls' => false,
    // A name shown on the page.
    'scanner_name' => 'Brother MFC-J6540DWE',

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
];
