# ScanMate Web

A browser version of ScanMate. The web server talks straight to a network scanner over **eSCL** (the driverless "AirPrint scan" protocol, plain HTTP + XML), so no scanner driver is installed anywhere. Anyone on the network opens the page, picks the patient and folder, and presses Go; the server scans and files the PDF into the patient archive.

Built for the Brother MFC-J6540DWE on IIS + PHP. Not yet tested against the real scanner (see [On-site test checklist](#on-site-test-checklist)).

## How it's used

1. **Patient** - type part of the surname, forename or date of birth (e.g. `smi 1950` or `01/02/1950`). Only folders named `SURNAMES_Forenames_dd-mm-yyyy` are listed.
2. **Folder** - pick a subfolder of that patient's folder, or **New folder...** to create one. The last folder used is pre-selected (remembered per browser).
3. **Go** - place the document face down on the glass, close the lid, press Go.
4. Green **Saved** with a preview, or red **Problem** with a plain-English reason and **Try again**. If the scan worked but saving failed (archive unreachable, no permission), **Try saving again** re-saves without re-scanning.
5. The patient and folder stay selected, so Go again files the next document for the same patient. **Add another page to this document** scans another page and rewrites the same PDF.

Keys: type to search, Enter moves on (straight to folders when only one patient matches), arrows move in lists, Esc returns to search, F5 reloads the patient list.

The patient list picks up folders added to the archive while the page is open: **Refresh** (under the list) or F5 reloads it, it reloads by itself every 2 minutes and when you come back to the tab, and a search that finds nothing reloads once before saying "No matching patients". The count under the list shows when it was last updated.

Files are named `{patient}_{subfolder}_{date}_{time}.pdf`, e.g. `SMITH_Mary_01-02-1950_Letters_2026-12-18_141502.pdf`, with `_2`, `_3` added if a name is taken. Nothing is ever overwritten except when adding a page to the document just scanned. Default: colour, 300 dpi, A4, PDF.

## What's in here

| Path | What |
|---|---|
| `index.php`, `assets/` | The page |
| `api.php` | JSON endpoints the page calls (patients, subfolders, mkdir, status, scan, addpage, save, page preview) |
| `lib/Escl.php` | eSCL client: capabilities, status, scan jobs, plain-English errors |
| `lib/PdfWriter.php` | Wraps the scanner's JPEG pages into a PDF (no PDF library or extension needed) |
| `lib/Patients.php` | Patient folder parsing and safe path checks (same rules as the desktop app) |
| `lib/Jobs.php` | Keeps each scan in the work folder until saved, so saving can be retried and pages added |
| `config.sample.php` | All settings, with comments. Copy to `config.php` |
| `web.config` | IIS settings: blocks `lib`, `tools`, `tests` and `config.php` from being served |
| `tools/fake-escl.php` | A pretend eSCL scanner for testing without hardware |
| `tests/run.php` | Quick self-checks: `php tests/run.php` |

## Requirements

- IIS with PHP **8.1 or later** (FastCGI), extensions **curl** and **dom** (both normally on in the Windows PHP build; check `php -m`). GD is only needed by the fake scanner (tools/fake-escl.php).
- IIS can use a different `php.ini` from the command line, so `php tests/run.php` passing doesn't prove the site has curl. If the page shows a yellow "missing the curl extension" banner, open the php.ini it names, remove the `;` in front of `extension=curl` (and `extension_dir = "ext"` if that is commented out), then recycle the site's application pool (or run `iisreset`).
- The IIS server must reach the scanner over the network (HTTP port 80, or 443 for https) and the patient archive share.

## Installing on IIS

1. Copy the `web` folder to the server, e.g. `C:\inetpub\scanmate`, and add it as a site or application in IIS Manager.
2. Copy `config.sample.php` to `config.php` and set at least `archive_path` and the `scanners` list.
3. **Archive path: use a UNC path** such as `\\\\fileserver\\Patients` (doubled backslashes inside the PHP string). IIS runs as a service account that cannot see drive letters mapped at someone's desktop login, so `P:\Patients` will not work.
4. **Give the site's account access to the archive** (read, write, create folders):
   - Domain: the default *ApplicationPoolIdentity* reaches network shares as the server's computer account (`DOMAIN\SERVERNAME$`). Grant that account Modify on the share and folder.
   - Workgroup / no domain: set the application pool's **Identity** to a Windows user that has access to the share (Application Pools > the pool > Advanced Settings > Identity), or create a matching local user with the same name and password on both machines.
5. **Work folder**: by default scans wait in the system temp folder under `scanmate\`. If you set `work_dir`, the pool account needs Modify there. The log is `scanmate.log` in that folder.
6. **Timeouts**: a scan takes 10-60 s. In IIS Manager > server > *FastCGI Settings* > your php-cgi.exe > set **Activity Timeout** and **Request Timeout** to at least 180. The app raises PHP's own `max_execution_time` itself.
7. **Who can use it**: the pages show patient names, so do not expose the site outside the practice network, and use https if the site is reached over Wi-Fi. Everyone signs in with **LecAuth**, the site-wide sign-in (github.com/Phaethon-net/LecAuth), set by `auth_guard` in `config.php`:
   - The page sends anyone not signed in to the sign-in page. The API answers `401`, and the page then goes to the sign-in page and brings the person back afterwards.
   - The page's own timers (status light, patient-list reloads) are sent as background requests, so a page left open still times out after LecAuth's idle limit. Typing or clicking counts as activity.
   - `'auth_guard' => null` turns sign-in off (anyone can use it, nobody is recorded).
8. **Who scanned what**: each saved document gets one line in the **scan log**: `C:\ProgramData\ScanMate\logs\ScanMate-log.csv` on the web server (`scan_log` in `config.php`). It is kept outside the web root and away from the patient records. The folder is created if missing, and the app pool account needs Modify on it. Each line has the date, time, name, username, Saved or Pages added, patient, folder, file, pages and scanner.
   - The file opens in Excel. Cells that Excel would read as a formula are kept as text.
   - The PDF's *Author* property is the full name of the person who scanned it.
   - `scanmate.log` also shows the username.
   - If the scan log can't be written, the document is still saved, and the page shows a note asking to tell IT.

## Setting up the scanner (Brother MFC-J6540DWE)

1. Find its IP address: on the touchscreen, *Settings > Network > WLAN/Wired LAN > TCP/IP*, or print a Network Configuration report. Give it a fixed IP (or a DHCP reservation) so the address in `config.php` keeps working.
2. Check eSCL is on: open `http://<scanner-ip>/` in a browser (Web Based Management), log in, go to *Network > Network > Protocol* and make sure **AirPrint** (which includes AirPrint Scan / eSCL) is ticked (menu names may differ slightly by firmware).
3. Check from the IIS server: open `http://<scanner-ip>/eSCL/ScannerCapabilities` in a browser **on the server**. You should see XML mentioning `ScannerCapabilities`. If only https works, use `https://<scanner-ip>/eSCL` (leave `scanner_verify_tls` false: Brother's certificate is self-signed).
4. Add it to the `scanners` list in config.php with a short id, the name to show and its address:
   ```php
   'scanners' => [
       'j6540' => ['name' => 'Brother MFC-J6540DWE', 'url' => 'http://192.168.0.60/eSCL'],
       'l2710' => ['name' => 'Brother MFC-L2710DW', 'url' => 'http://192.168.0.96/eSCL'],
   ],
   ```
   With more than one scanner the page shows a picker top right; each browser remembers its choice, and each scanner gets its own status light and one-at-a-time queue. Scan settings (`source`, `duplex`, `dpi`, `colour`, `paper`, `jpeg_quality`) can be added to a scanner's entry to override the defaults for that scanner only. The older single `scanner_url` / `scanner_name` settings still work if `scanners` isn't set.

## On-site test checklist

Run these on the network with the MFC-J6540DWE. Each line notes what to look for; the log (`scanmate.log` in the work folder) shows every scanner request outcome.

1. `php tests/run.php` on the server passes.
2. The page loads, the dot top right turns **green**, and hovering it shows the scanner model and "Idle". (Red: scanner address wrong or blocked; the tooltip says why.)
3. Patient list shows the archive's patients; the count says how many other folders were ignored. Search by surname, forename, and date `dd/mm/yyyy`.
4. **Glass, one page**: scan a letter. Check the PDF opens, is the right way up, is A4 at 300 dpi colour, and the text is sharp. Note the file size per page.
5. **Add another page**: PDF now has 2 pages, same file name.
6. **New folder**: creates the folder in the patient folder on the share, and it's selected.
7. **Paper left in the feeder** while scanning from glass: should say to take it out (many scanners scan from the feeder whenever paper is in it, whatever was asked).
8. **Busy**: start a copy on the scanner's touchscreen, then press Go: should say the scanner is busy; Try again works after the copy.
9. **Scanner off / unplugged**: should say it can't reach the scanner within ~5 s.
10. **Save failure**: temporarily remove the pool account's write permission on one subfolder (or rename the subfolder) and scan: should say *Scanned, but not saved*; restore it and press **Try saving again**: the file appears without re-scanning.
11. **Two browsers press Go together**: the second waits, then either scans after the first or says someone else is scanning.
12. **Feeder** (optional): set `'source' => 'Feeder'` in config.php, load 3 sheets face up, Go: one 3-page PDF. Try with the feeder empty and with a jam. Try `'duplex' => true` if two-sided scanning is wanted.
13. **Greyscale / lower resolution** (optional): `'colour' => 'Grayscale8'` or `'dpi' => 200` to compare quality against file size.

Things that might need adjusting once it meets the real scanner, and where:
- Brother sometimes reports its job URL with its own hostname; ScanMate always reuses the configured address (`Escl::resolve`).
- Brother (MFC-J6540DW and MFC-L2710DW, tested) ignores the scan settings entirely if they are sent as `Content-Type: text/xml`. It still accepts the job, but scans at 200 dpi colour over a Letter-sized area. ScanMate sends `application/xml`, which both honour. PDF pages are sized from each JPEG's own dpi, so a scanner that delivers a different resolution from the one asked for still gives the right page size.
- If scans come back cropped or with a margin, the scan region (A4 = 2480 x 3508 in 1/300 inch) is in `Escl::scan`.
- If the scanner rejects the settings (HTTP 400/409), the log records the reply body; compare it with `/eSCL/ScannerCapabilities`.

## Testing without a scanner

```
php -S 127.0.0.1:8090 tools/fake-escl.php            # pretend scanner
# config.php: 'scanners' => ['test' => ['name' => 'Fake', 'url' => 'http://127.0.0.1:8090/eSCL']]
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8080 -t .   # the app (Linux/macOS; on Windows use IIS)
```

Write one word to `<temp>/fake-escl/mode` to simulate a fault: `busy`, `down`, `jam`, `loaded` (paper in feeder), `empty`, `timeout`, or `normal`.

## How it differs from the desktop app

The desktop app (`scanmate-v1` branch) is a Windows exe that scans through the PC's WIA driver (or eSCL via NAPS2). The web version needs nothing installed on the PCs, works from any browser on the network, and always uses eSCL from the server. Settings live in `config.php` on the server rather than a Settings window.
