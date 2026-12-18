using NAPS2.Images;
using NAPS2.Images.Gdi;
using NAPS2.Pdf;
using NAPS2.Scan;
using NAPS2.Scan.Exceptions;

namespace ScanMate;

/// <summary>Raised for scan/save problems, with a message written for the person at the scanner.</summary>
public class ScanProblemException(string friendlyMessage, Exception? inner = null)
    : Exception(friendlyMessage, inner);

/// <summary>Wraps NAPS2.Sdk: list scanners, scan one flatbed page, save to the archive.</summary>
public sealed class ScanService : IDisposable
{
    readonly ScanningContext _context = new(new GdiImageContext());
    readonly ScanController _controller;

    public ScanService()
    {
        _controller = new ScanController(_context) { PropagateErrors = true };
    }

    public static Driver ParseDriver(string name) =>
        Enum.TryParse<Driver>(name, true, out var d) && d is Driver.Wia or Driver.Escl ? d : Driver.Wia;

    public async Task<List<ScanDevice>> ListScanners(Driver driver)
    {
        try
        {
            return await _controller.GetDeviceList(driver);
        }
        catch (Exception ex)
        {
            Log.Write($"Listing {driver} scanners failed: {ex}");
            throw new ScanProblemException($"Could not list {driver} scanners: {ex.Message}", ex);
        }
    }

    /// <summary>
    /// Scans from the glass (one page) or the feeder (every sheet in it).
    /// Throws ScanProblemException with a friendly message.
    /// </summary>
    public async Task<List<ProcessedImage>> ScanPages(AppSettings s, CancellationToken ct)
    {
        if (!s.HasScanner)
            throw new ScanProblemException("No scanner is chosen yet. Open Settings and pick your scanner.");

        var driver = ParseDriver(s.ScannerDriver);
        var options = new ScanOptions
        {
            Driver = driver,
            Device = new ScanDevice(driver, s.ScannerId, s.ScannerName),
            PaperSource = s.Source == Source.Feeder ? PaperSource.Feeder : PaperSource.Flatbed,
            Dpi = s.Dpi,
            PageSize = s.Paper == PaperSize.Letter ? PageSize.Letter : PageSize.A4,
            BitDepth = s.Colour switch
            {
                ColourMode.Colour => BitDepth.Color,
                ColourMode.BlackAndWhite => BitDepth.BlackAndWhite,
                _ => BitDepth.Grayscale,
            },
            Quality = s.JpegQuality,
        };

        try
        {
            try
            {
                return await RunScan(options, s, ct);
            }
            catch (DeviceNotFoundException)
            {
                // Windows can renumber a scanner (e.g. after replugging USB). Look it up again by name.
                var again = (await _controller.GetDeviceList(driver))
                    .FirstOrDefault(d => d.Name.Equals(s.ScannerName, StringComparison.OrdinalIgnoreCase));
                if (again is null || again.ID == s.ScannerId) throw;
                Log.Write($"Scanner '{s.ScannerName}' moved from {s.ScannerId} to {again.ID}; retrying");
                s.ScannerId = again.ID;
                try { s.Save(); } catch { /* still scan */ }
                options.Device = again;
                return await RunScan(options, s, ct);
            }
        }
        catch (ScanProblemException) { throw; }
        catch (OperationCanceledException) { throw; }
        catch (Exception ex)
        {
            Log.Write($"Scan failed ({s.ScannerDriver} '{s.ScannerName}', {s.Source}): {ex}");
            throw new ScanProblemException(Explain(ex, s.Source), ex);
        }
    }

    async Task<List<ProcessedImage>> RunScan(ScanOptions options, AppSettings s, CancellationToken ct)
    {
        var pages = new List<ProcessedImage>();
        try
        {
            await foreach (var img in _controller.Scan(options, ct))
            {
                if (s.Source == Source.Glass && pages.Count > 0) img.Dispose(); // glass gives one page
                else pages.Add(img);
            }
        }
        catch
        {
            foreach (var p in pages) p.Dispose();
            throw;
        }
        if (pages.Count == 0)
            throw new ScanProblemException(s.Source == Source.Feeder
                ? "There's no paper in the document feeder. Load the pages face up in the feeder, then try again."
                : "The scanner finished but sent no page. Check the document is on the glass and the lid is closed, then try again.");
        return pages;
    }

    static string Explain(Exception ex, Source source) => ex switch
    {
        DeviceOfflineException => "The scanner is offline. Check it is switched on and connected (USB cable or network), then try again.",
        DeviceNotFoundException => "The chosen scanner can't be found. Check it is switched on and connected, or pick it again in Settings.",
        DeviceBusyException => "The scanner is busy (maybe printing, copying or scanning for someone else). Wait a moment, then try again.",
        DeviceWarmingUpException => "The scanner is warming up. Wait a few seconds, then try again.",
        DeviceCoverOpenException => "The scanner lid or a cover is open. Close it, then try again.",
        DevicePaperJamException => "The scanner reports a paper jam. Clear it, then try again.",
        DeviceFeederEmptyException when source == Source.Feeder => "There's no paper in the document feeder. Load the pages face up in the feeder, then try again.",
        DeviceFeederEmptyException => "The scanner says there is no paper. Place the document face down on the glass, then try again.",
        DeviceCommunicationException => "ScanMate lost contact with the scanner. Check the cable or network connection, then try again.",
        DriverNotSupportedException => "This scanner driver isn't supported on this PC. Try the other connection type in Settings.",
        _ => $"The scan failed: {ex.Message}",
    };

    /// <summary>
    /// Writes the page(s) to the destination folder. Writes to a temporary file first and renames it,
    /// so a half-written file never appears in the archive. Returns the final path.
    /// </summary>
    public async Task<string> Save(IReadOnlyList<ProcessedImage> pages, string folder, string baseName,
        AppSettings s, string? overwritePath = null)
    {
        var ext = s.Format switch { OutputFormat.Jpeg => ".jpg", OutputFormat.Png => ".png", _ => ".pdf" };
        if (s.Format != OutputFormat.Pdf && pages.Count != 1)
            throw new ScanProblemException("Multi-page documents can only be saved as PDF. Change File type in Settings, or scan one page at a time.");

        string finalPath = overwritePath ?? UniquePath(folder, baseName, ext);
        string tempPath = Path.Combine(folder, $"~scanmate_{Guid.NewGuid():N}{ext}.tmp");

        try
        {
            if (!Directory.Exists(folder))
                throw new ScanProblemException($"The folder {folder} can't be reached. Check the archive drive is connected.");

            if (s.Format == OutputFormat.Pdf)
            {
                var ok = await new PdfExporter(_context).Export(tempPath, pages.ToList());
                if (!ok) throw new ScanProblemException("Saving the PDF was cancelled.");
            }
            else
            {
                pages[0].Save(tempPath, s.Format == OutputFormat.Jpeg ? ImageFileFormat.Jpeg : ImageFileFormat.Png,
                    new ImageSaveOptions { Quality = s.JpegQuality });
            }

            if (new FileInfo(tempPath).Length == 0)
                throw new ScanProblemException("The saved file was empty.");

            File.Move(tempPath, finalPath, overwrite: overwritePath is not null);

            if (!File.Exists(finalPath) || new FileInfo(finalPath).Length == 0)
                throw new ScanProblemException("The file could not be confirmed in the archive after saving.");

            Log.Write($"Saved {pages.Count} page(s) to {finalPath}");
            return finalPath;
        }
        catch (ScanProblemException) { TryDelete(tempPath); throw; }
        catch (Exception ex)
        {
            TryDelete(tempPath);
            Log.Write($"Save to {folder} failed: {ex}");
            throw new ScanProblemException(ex switch
            {
                UnauthorizedAccessException => $"Windows refused permission to write in {folder}.",
                IOException io when IsDiskFull(io) => "The archive drive is full.",
                IOException => $"Could not write to {folder}. Check the archive drive is connected. ({ex.Message})",
                _ => $"Saving failed: {ex.Message}",
            }, ex);
        }
    }

    static bool IsDiskFull(IOException ex) => (ex.HResult & 0xFFFF) is 0x70 or 0x27;

    static void TryDelete(string path)
    {
        try { if (File.Exists(path)) File.Delete(path); } catch { }
    }

    static string UniquePath(string folder, string baseName, string ext)
    {
        var path = Path.Combine(folder, baseName + ext);
        for (int i = 2; File.Exists(path); i++)
            path = Path.Combine(folder, $"{baseName}_{i}{ext}");
        return path;
    }

    public static string BuildBaseName(string pattern, DateTime when, string subfolder, string patientFolder)
    {
        if (string.IsNullOrWhiteSpace(pattern)) pattern = AppSettings.DefaultPattern;
        var name = pattern
            .Replace("{date}", when.ToString("yyyy-MM-dd"), StringComparison.OrdinalIgnoreCase)
            .Replace("{time}", when.ToString("HHmmss"), StringComparison.OrdinalIgnoreCase)
            .Replace("{subfolder}", subfolder, StringComparison.OrdinalIgnoreCase)
            .Replace("{patient}", patientFolder, StringComparison.OrdinalIgnoreCase);
        foreach (var c in Path.GetInvalidFileNameChars()) name = name.Replace(c, '_');
        // An empty token (e.g. no subfolder) must not leave doubled or dangling underscores.
        while (name.Contains("__")) name = name.Replace("__", "_");
        return name.Trim().Trim('_').TrimEnd('.');
    }

    public void Dispose() => _context.Dispose();
}
