namespace ScanMate;

static class Program
{
    [STAThread]
    static void Main()
    {
        using var mutex = new Mutex(true, @"Local\ScanMate-single-instance", out bool first);
        if (!first)
        {
            MessageBox.Show("ScanMate is already running.", "ScanMate", MessageBoxButtons.OK, MessageBoxIcon.Information);
            return;
        }

        ApplicationConfiguration.Initialize();
        Application.ThreadException += (_, e) => ShowFatal(e.Exception);
        AppDomain.CurrentDomain.UnhandledException += (_, e) => ShowFatal(e.ExceptionObject as Exception);
        Log.Write("ScanMate started");
        Application.Run(new MainForm());
    }

    static void ShowFatal(Exception? ex)
    {
        Log.Write($"Unhandled error: {ex}");
        MessageBox.Show($"Something unexpected went wrong:\n\n{ex?.Message}\n\nDetails are in {Log.PathOnDisk}",
            "ScanMate", MessageBoxButtons.OK, MessageBoxIcon.Error);
    }
}
