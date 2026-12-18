# ScanMate

A portable Windows 11 app that scans a document from a flatbed scanner straight into the right patient folder.

1. **Find the patient** - type part of the surname, forename or date of birth. Only folders named `SURNAMES_Forenames_dd-mm-yyyy` in the archive are listed.
2. **Choose the folder** - pick a subfolder inside that patient's folder (the last one you used is pre-selected).
3. **Place the document face down, close the lid, press Go.**
4. ScanMate shows **Saved** (green, with a preview) or a **Problem** (red, with a plain-English reason and a **Try again** button). If the scan worked but saving failed (for example the mapped drive dropped), Try again only re-saves; it doesn't re-scan.
5. Type the next patient's name and repeat. For multi-page letters, press **Add another page to this document** after a page is saved, and the PDF is rewritten with the extra page.

ScanMate is one `ScanMate.exe` (about 50 MB). It needs no install and no .NET runtime. Settings are kept in `ScanMate.settings.json` next to the exe (or in `%LOCALAPPDATA%\ScanMate` if that folder is read-only), and a troubleshooting log in `ScanMate.log` beside it.

## Keyboard

| Key | Does |
|---|---|
| Type | Search patients |
| Down / Enter in search | Move into the patient list (Enter jumps straight to folders when only one patient matches) |
| Enter in patient list | Move to folders |
| Enter in folder list | Move to the Go button; Enter again scans |
| Esc | Back to the search box |
| F5 | Re-read the archive (after new patient folders are created) |

## Settings

- **Patient archive folder** - for example `P:\Patients` on the mapped drive.
- **Connection** - *WIA* uses the Windows scanner driver (works for USB and for network scanners whose driver is installed). *eSCL / AirScan* talks to network scanners directly with no driver. Try WIA first.
- **Scanner** - press *Find scanners* and pick yours.
- **Resolution, Colour, Paper size, File type, JPEG quality.**
- **File name** - pattern with `{date}` (yyyy-MM-dd), `{time}` (HHmmss), `{subfolder}`, `{patient}`. If a name is taken, `_2`, `_3` ... is added. Files are never overwritten.

## Getting the exe

### Option A: download it from GitHub (no tools needed)

Every push builds the exe on GitHub's Windows machines. Open the repository's **Actions** tab, click the latest green **Build ScanMate.exe** run, and download **ScanMate-exe** under *Artifacts* (it arrives as a zip containing `ScanMate.exe`).

### Option B: build it yourself on Windows

1. Install the [.NET 10 SDK](https://dotnet.microsoft.com/download/dotnet/10.0) (x64).
2. In this folder run `build.cmd` (or `dotnet publish src\ScanMate\ScanMate.csproj -c Release -o publish`).
3. The exe is `publish\ScanMate.exe`. Copy it anywhere (USB stick, a network share, the desktop) and run it.

Run the tests with `dotnet test tests\ScanMate.Tests`. The tests and the build also run on Linux/macOS (`EnableWindowsTargeting` is on), though the exe only runs on Windows.

The first time Windows sees the exe, SmartScreen may say "Windows protected your PC" because it isn't code-signed. Click *More info* then *Run anyway*.

## How it works

- C# / .NET 10, Windows Forms, published as a self-contained single file for `win-x64`.
- Scanning uses [NAPS2.Sdk](https://www.naps2.com/sdk) (LGPL-2.1), which drives WIA and eSCL scanners and writes the PDFs. TWAIN is deliberately not used: it needs a 32-bit helper process and WIA covers the test scanner.
- Saves go to a temporary `~scanmate_*.tmp` file in the destination folder, then are renamed, so a half-written file never appears in a patient folder. The file is checked to exist and be non-empty before *Saved* is shown.

| File | What it holds |
|---|---|
| `src/ScanMate/MainForm.cs` | The main screen and the scan/save/retry flow |
| `src/ScanMate/SettingsForm.cs` | Settings screen and scanner discovery |
| `src/ScanMate/ScanService.cs` | NAPS2 wrapper: scan one flatbed page, friendly error messages, safe save |
| `src/ScanMate/PatientFolder.cs` | Parses `SURNAMES_Forenames_dd-mm-yyyy` and does the search |
| `src/ScanMate/AppSettings.cs` | Settings file |

## Defaults that are guesses (please confirm)

| Setting | Default | Why |
|---|---|---|
| File type | PDF | Opens anywhere and holds multi-page letters |
| Colour | Greyscale | Small files, readable; switch to Colour for photos or coloured forms |
| Resolution | 300 dpi | Standard for archiving text; 200 dpi halves the size |
| Paper | A4 | UK date format in the folder names suggests UK paper |
| File name | `{date}_{time}`, e.g. `2026-12-18_141502.pdf` | Unique and sorts by date |
| Subfolders | Only existing subfolders are offered; ScanMate never creates folders | Avoids adding folders to the archive by mistake |
| Patient folder naming | Leading ALL-CAPS parts are surnames, the rest are forenames, the last part is the date | Matches `SURNAMES_Forenames_dd-mm-yyyy` |
