namespace ScanMate;

/// <summary>Tiny append-only log next to the settings file, for troubleshooting.</summary>
public static class Log
{
    static readonly object Gate = new();

    public static string PathOnDisk
    {
        get
        {
            var dir = Path.GetDirectoryName(AppSettings.PortablePath)!;
            try
            {
                var test = Path.Combine(dir, "ScanMate.log");
                using (File.Open(test, FileMode.Append, FileAccess.Write)) { }
                return test;
            }
            catch
            {
                var fallbackDir = Path.GetDirectoryName(AppSettings.FallbackPath)!;
                Directory.CreateDirectory(fallbackDir);
                return Path.Combine(fallbackDir, "ScanMate.log");
            }
        }
    }

    static string? _path;

    public static void Write(string message)
    {
        try
        {
            lock (Gate)
            {
                _path ??= PathOnDisk;
                File.AppendAllText(_path, $"{DateTime.Now:yyyy-MM-dd HH:mm:ss} {message}{Environment.NewLine}");
            }
        }
        catch { /* logging must never break scanning */ }
    }
}
