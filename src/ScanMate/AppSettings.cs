using System.Text.Json;
using System.Text.Json.Serialization;

namespace ScanMate;

public enum OutputFormat { Pdf, Jpeg, Png }
public enum ColourMode { Colour, Greyscale, BlackAndWhite }
public enum PaperSize { A4, Letter }
public enum Source { Glass, Feeder }

/// <summary>
/// All user settings. Stored as JSON next to the exe so the app stays portable;
/// falls back to %LOCALAPPDATA%\ScanMate if the exe's folder is read-only.
/// </summary>
public class AppSettings
{
    public string ArchivePath { get; set; } = "";

    // Scanner
    public string ScannerDriver { get; set; } = "Wia";   // "Wia" or "Escl"
    public string ScannerId { get; set; } = "";
    public string ScannerName { get; set; } = "";

    // Scan quality (defaults are guesses - see README "Open questions")
    public int Dpi { get; set; } = 300;
    public ColourMode Colour { get; set; } = ColourMode.Colour;
    public PaperSize Paper { get; set; } = PaperSize.A4;
    /// <summary>Glass (flatbed) by default; Feeder takes every sheet in the ADF as one document.</summary>
    public Source Source { get; set; } = Source.Glass;
    public OutputFormat Format { get; set; } = OutputFormat.Pdf;
    public int JpegQuality { get; set; } = 85;

    /// <summary>
    /// File name pattern without extension. Tokens: {date} yyyy-MM-dd, {time} HHmmss,
    /// {subfolder}, {patient} (the whole patient folder name).
    /// </summary>
    public string FileNamePattern { get; set; } = DefaultPattern;
    public const string DefaultPattern = "{patient}_{subfolder}_{date}_{time}";

    /// <summary>Subfolder name used last time; pre-selected for the next patient if it exists.</summary>
    public string LastSubfolder { get; set; } = "";

    [JsonIgnore] public string? LoadedFrom { get; private set; }

    static readonly JsonSerializerOptions JsonOpts = new()
    {
        WriteIndented = true,
        Converters = { new JsonStringEnumConverter() },
    };

    public static string PortablePath => Path.Combine(AppContext.BaseDirectory, "ScanMate.settings.json");
    public static string FallbackPath => Path.Combine(
        Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "ScanMate", "ScanMate.settings.json");

    public static AppSettings Load()
    {
        foreach (var path in new[] { PortablePath, FallbackPath })
        {
            try
            {
                if (!File.Exists(path)) continue;
                var s = JsonSerializer.Deserialize<AppSettings>(File.ReadAllText(path), JsonOpts) ?? new AppSettings();
                s.LoadedFrom = path;
                return s;
            }
            catch (Exception ex)
            {
                Log.Write($"Could not read settings from {path}: {ex.Message}");
            }
        }
        return new AppSettings();
    }

    public void Save()
    {
        var json = JsonSerializer.Serialize(this, JsonOpts);
        foreach (var path in new[] { LoadedFrom ?? PortablePath, PortablePath, FallbackPath }.Distinct())
        {
            try
            {
                Directory.CreateDirectory(Path.GetDirectoryName(path)!);
                File.WriteAllText(path, json);
                LoadedFrom = path;
                return;
            }
            catch (Exception ex)
            {
                Log.Write($"Could not save settings to {path}: {ex.Message}");
            }
        }
        throw new IOException("Settings could not be saved next to ScanMate.exe or in your user profile.");
    }

    public bool HasScanner => !string.IsNullOrWhiteSpace(ScannerId);
    public bool HasArchive => !string.IsNullOrWhiteSpace(ArchivePath);
}
