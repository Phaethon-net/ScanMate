using NAPS2.Images;
using NAPS2.Images.Gdi;

namespace ScanMate;

/// <summary>
/// The one-screen workflow: 1) find patient  2) pick subfolder  3) Go  4) see result, retry or carry on.
/// </summary>
public sealed class MainForm : Form
{
    readonly AppSettings _settings = AppSettings.Load();
    readonly ScanService _scanner = new();

    List<PatientFolder> _patients = new();
    const int MaxShown = 500;

    // Step 1
    readonly TextBox _search = new() { Dock = DockStyle.Top, Font = new Font("Segoe UI", 13f), PlaceholderText = "Type surname, forename or date of birth" };
    readonly ListBox _patientList = new() { Dock = DockStyle.Fill, IntegralHeight = false, Font = new Font("Segoe UI", 11f) };
    readonly Label _patientCount = new() { Dock = DockStyle.Bottom, AutoSize = true, ForeColor = SystemColors.GrayText };

    // Step 2
    readonly ListBox _subfolderList = new() { Dock = DockStyle.Fill, IntegralHeight = false, Font = new Font("Segoe UI", 11f) };
    readonly Button _newFolder = new() { Dock = DockStyle.Bottom, Text = "New folder...", Height = 36, Enabled = false };

    // Step 3/4
    readonly Label _destination = new() { Dock = DockStyle.Top, AutoSize = false, Height = 64, ForeColor = SystemColors.GrayText };
    readonly Button _go = new() { Dock = DockStyle.Top, Height = 90, Text = "Scan  (Go)", Font = new Font("Segoe UI", 18f, FontStyle.Bold), BackColor = Color.FromArgb(0, 120, 212), ForeColor = Color.White, FlatStyle = FlatStyle.Flat };
    readonly Label _status = new() { Dock = DockStyle.Top, AutoSize = false, Height = 110, Padding = new Padding(10), Font = new Font("Segoe UI", 11f), TextAlign = ContentAlignment.MiddleLeft };
    readonly FlowLayoutPanel _actions = new() { Dock = DockStyle.Top, AutoSize = true, WrapContents = true };
    readonly Button _retry = new() { Text = "Try again", AutoSize = true, Visible = false };
    readonly Button _cancel = new() { Text = "Cancel scan", AutoSize = true, Visible = false };
    readonly Button _addPage = new() { Text = "Add another page to this document", AutoSize = true, Visible = false };
    readonly Button _openFile = new() { Text = "Open file", AutoSize = true, Visible = false };
    readonly Button _openFolder = new() { Text = "Open folder", AutoSize = true, Visible = false };
    readonly PictureBox _preview = new() { Dock = DockStyle.Fill, SizeMode = PictureBoxSizeMode.Zoom, BorderStyle = BorderStyle.FixedSingle };

    // Top bar
    readonly Label _archiveLabel = new() { AutoSize = true, Anchor = AnchorStyles.Left, ForeColor = SystemColors.GrayText, Margin = new Padding(12, 10, 0, 0) };

    // State of the current document (kept so "Add page" and "Try again" can reuse it)
    readonly List<ProcessedImage> _pages = new();
    string? _savedPath;          // set once the current document is in the archive
    string? _docFolder;          // folder the current document goes to
    string? _docBaseName;
    Func<Task>? _retryAction;
    CancellationTokenSource? _cts;
    bool _busy;

    public MainForm()
    {
        Text = "ScanMate";
        Font = new Font("Segoe UI", 10f);
        AutoScaleMode = AutoScaleMode.Dpi;
        MinimumSize = new Size(1000, 600);
        ClientSize = new Size(1200, 720);
        StartPosition = FormStartPosition.CenterScreen;
        KeyPreview = true;

        BuildLayout();
        WireEvents();
        SetIdleStatus();
        UpdateGoState();

        Shown += async (_, _) =>
        {
            if (!_settings.HasArchive || !_settings.HasScanner)
            {
                MessageBox.Show(this, "Welcome to ScanMate. Please choose the patient archive folder and your scanner.",
                    "ScanMate", MessageBoxButtons.OK, MessageBoxIcon.Information);
                OpenSettings();
            }
            await LoadPatients();
        };
        FormClosed += (_, _) => { ClearDocument(); _scanner.Dispose(); };
    }

    void BuildLayout()
    {
        var top = new FlowLayoutPanel { Dock = DockStyle.Top, AutoSize = true, Padding = new Padding(8) };
        var settings = new Button { Text = "Settings", AutoSize = true };
        var refresh = new Button { Text = "Refresh list (F5)", AutoSize = true };
        settings.Click += async (_, _) => { if (OpenSettings()) await LoadPatients(); };
        refresh.Click += async (_, _) => await LoadPatients();
        top.Controls.AddRange(new Control[] { settings, refresh, _archiveLabel });

        var cols = new TableLayoutPanel { Dock = DockStyle.Fill, ColumnCount = 3, Padding = new Padding(8) };
        cols.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 40));
        cols.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 25));
        cols.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 35));
        cols.RowStyles.Add(new RowStyle(SizeType.Percent, 100));

        cols.Controls.Add(Step("1. Find the patient", _patientList, _search, _patientCount), 0, 0);
        cols.Controls.Add(Step("2. Choose the folder", _subfolderList, _newFolder), 1, 0);

        _actions.Controls.AddRange(new Control[] { _retry, _cancel, _addPage, _openFile, _openFolder });
        _go.FlatAppearance.BorderSize = 0;
        var right = new Panel { Dock = DockStyle.Fill };
        right.Controls.Add(_preview);      // Fill: added first so it takes the space left over
        right.Controls.Add(_actions);
        right.Controls.Add(_status);
        right.Controls.Add(Spacer());
        right.Controls.Add(_go);
        right.Controls.Add(_destination);
        _step3 = Step("", right);
        cols.Controls.Add(_step3, 2, 0);
        UpdateStep3Title();

        Controls.Add(cols);
        Controls.Add(top);
    }

    GroupBox? _step3;

    void UpdateStep3Title()
    {
        if (_step3 is not null)
            _step3.Text = _settings.Source == Source.Feeder
                ? "3. Load the pages face up in the feeder, press Go"
                : "3. Place the document face down, close the lid, press Go";
    }

    static Control Spacer() => new Panel { Dock = DockStyle.Top, Height = 8 };

    static GroupBox Step(string title, Control fill, params Control[] extras)
    {
        var box = new GroupBox { Text = title, Dock = DockStyle.Fill, Padding = new Padding(8), Font = new Font("Segoe UI", 11f, FontStyle.Bold) };
        var inner = new Panel { Dock = DockStyle.Fill, Font = new Font("Segoe UI", 10f) };
        inner.Controls.Add(fill);
        foreach (var e in extras)
        {
            if (e.Dock == DockStyle.Top) inner.Controls.Add(Spacer());
            inner.Controls.Add(e);
        }
        box.Controls.Add(inner);
        return box;
    }

    void WireEvents()
    {
        _search.TextChanged += (_, _) => FilterPatients();
        _search.KeyDown += (_, e) =>
        {
            if (e.KeyCode is Keys.Down or Keys.Enter && _patientList.Items.Count > 0)
            {
                if (_patientList.SelectedIndex < 0) _patientList.SelectedIndex = 0;
                (e.KeyCode == Keys.Enter && _patientList.Items.Count == 1 ? (Control)_subfolderList : _patientList).Focus();
                e.SuppressKeyPress = true;
            }
        };
        _patientList.SelectedIndexChanged += (_, _) => LoadSubfolders();
        _patientList.KeyDown += (_, e) => { if (e.KeyCode == Keys.Enter) { _subfolderList.Focus(); e.SuppressKeyPress = true; } };
        _patientList.DoubleClick += (_, _) => _subfolderList.Focus();
        _subfolderList.SelectedIndexChanged += (_, _) => { UpdateGoState(); };
        _subfolderList.KeyDown += (_, e) => { if (e.KeyCode == Keys.Enter) { _go.Focus(); e.SuppressKeyPress = true; } };
        _subfolderList.DoubleClick += (_, _) => _go.Focus();

        _newFolder.Click += (_, _) => CreateSubfolder();
        _go.Click += async (_, _) => await StartNewDocument();
        _retry.Click += async (_, _) => { if (_retryAction is not null) await _retryAction(); };
        _cancel.Click += (_, _) => _cts?.Cancel();
        _addPage.Click += async (_, _) => await ScanAndSave(addingPage: true);
        _openFile.Click += (_, _) => { if (_savedPath is not null) Shell(_savedPath); };
        _openFolder.Click += (_, _) => { if (_docFolder is not null) Shell(_docFolder); };

        KeyDown += async (_, e) =>
        {
            if (e.KeyCode == Keys.F5 && !_busy) { e.Handled = true; await LoadPatients(); }
            if (e.KeyCode == Keys.Escape && !_busy) { e.Handled = true; _search.Focus(); _search.SelectAll(); }
        };
    }

    // ---------- Step 1: patients ----------

    async Task LoadPatients()
    {
        var keepSelected = (_patientList.SelectedItem as PatientFolder)?.FullPath;
        _archiveLabel.Text = _settings.HasArchive ? $"Archive: {_settings.ArchivePath}" : "No archive folder set - open Settings";
        _patientList.Items.Clear();
        _subfolderList.Items.Clear();
        if (!_settings.HasArchive) { UpdateGoState(); return; }

        _patientCount.Text = "Loading patient folders...";
        UseWaitCursor = true;
        try
        {
            var path = _settings.ArchivePath;
            var (list, skipped) = await Task.Run(() => PatientFolder.LoadAll(path));
            _patients = list;
            FilterPatients();
            if (skipped > 0) _patientCount.Text += $"  ({skipped} folders ignored: not named SURNAME_Forenames_dd-mm-yyyy)";
            if (keepSelected is not null)
                _patientList.SelectedItem = _patientList.Items.Cast<PatientFolder>().FirstOrDefault(p => p.FullPath == keepSelected);
        }
        catch (Exception ex)
        {
            Log.Write($"Loading archive {_settings.ArchivePath} failed: {ex}");
            _patients = new();
            _patientCount.Text = "";
            ShowProblem($"Can't read the archive folder {_settings.ArchivePath}.\n{ex.Message}\nCheck the drive is connected, then press Try again.",
                LoadPatients);
        }
        finally
        {
            UseWaitCursor = false;
            UpdateGoState();
        }
        _search.Focus();
    }

    void FilterPatients()
    {
        var terms = PatientFolder.SplitTerms(_search.Text);
        var matches = _patients.Where(p => p.Matches(terms)).ToList();
        _patientList.BeginUpdate();
        _patientList.Items.Clear();
        foreach (var p in matches.Take(MaxShown)) _patientList.Items.Add(p);
        _patientList.EndUpdate();
        if (_patientList.Items.Count == 1) _patientList.SelectedIndex = 0;
        _patientCount.Text = matches.Count > MaxShown
            ? $"Showing {MaxShown} of {matches.Count} matches - keep typing to narrow down"
            : $"{matches.Count} of {_patients.Count} patients";
        if (_patientList.SelectedIndex < 0) _subfolderList.Items.Clear();
        UpdateGoState();
    }

    // ---------- Step 2: subfolders ----------

    sealed record SubfolderItem(string Path, string Name, bool IsRoot)
    {
        public override string ToString() => IsRoot ? "(no subfolders - save in the patient folder)" : Name;
    }

    void LoadSubfolders()
    {
        _subfolderList.Items.Clear();
        if (_patientList.SelectedItem is not PatientFolder p) { UpdateGoState(); return; }
        try
        {
            var subs = Directory.GetDirectories(p.FullPath)
                .Select(d => new SubfolderItem(d, Path.GetFileName(d), false))
                .OrderBy(s => s.Name, StringComparer.OrdinalIgnoreCase).ToList();
            if (subs.Count == 0) subs.Add(new SubfolderItem(p.FullPath, "", true));
            foreach (var s in subs) _subfolderList.Items.Add(s);

            var last = subs.FirstOrDefault(s => s.Name.Equals(_settings.LastSubfolder, StringComparison.OrdinalIgnoreCase));
            if (last is not null) _subfolderList.SelectedItem = last;
            else if (subs.Count == 1) _subfolderList.SelectedIndex = 0;
        }
        catch (Exception ex)
        {
            Log.Write($"Listing subfolders of {p.FullPath} failed: {ex}");
            ShowProblem($"Can't open the folder for {p.Display}.\n{ex.Message}", () => { LoadSubfolders(); SetIdleStatus(); return Task.CompletedTask; });
        }
        UpdateGoState();
    }

    void CreateSubfolder()
    {
        if (_patientList.SelectedItem is not PatientFolder p) return;
        var name = Prompt("New folder", $"Name of the new folder inside\n{p.FolderName}:", _settings.LastSubfolder);
        if (name is null) return;
        name = name.Trim().TrimEnd('.');
        if (name.Length == 0 || name.IndexOfAny(Path.GetInvalidFileNameChars()) >= 0 || name is "." or "..")
        {
            MessageBox.Show(this, "That isn't a valid folder name. Avoid \\ / : * ? \" < > |", "ScanMate", MessageBoxButtons.OK, MessageBoxIcon.Warning);
            return;
        }
        var path = Path.Combine(p.FullPath, name);
        try
        {
            if (Directory.Exists(path))
                MessageBox.Show(this, $"{name} already exists - selecting it.", "ScanMate", MessageBoxButtons.OK, MessageBoxIcon.Information);
            else
            {
                Directory.CreateDirectory(path);
                Log.Write($"Created folder {path}");
            }
            LoadSubfolders();
            var item = _subfolderList.Items.Cast<SubfolderItem>().FirstOrDefault(i => !i.IsRoot && i.Name.Equals(name, StringComparison.OrdinalIgnoreCase));
            if (item is not null) _subfolderList.SelectedItem = item;
            _go.Focus();
        }
        catch (Exception ex)
        {
            Log.Write($"Creating {path} failed: {ex}");
            MessageBox.Show(this, $"Couldn't create the folder:\n{ex.Message}", "ScanMate", MessageBoxButtons.OK, MessageBoxIcon.Error);
        }
    }

    string? Prompt(string title, string label, string initial)
    {
        using var f = new Form
        {
            Text = title, FormBorderStyle = FormBorderStyle.FixedDialog, StartPosition = FormStartPosition.CenterParent,
            MinimizeBox = false, MaximizeBox = false, AutoScaleMode = AutoScaleMode.Dpi, Font = Font,
            ClientSize = new Size(460, 150),
        };
        var lbl = new Label { Text = label, Left = 12, Top = 12, Width = 436, Height = 44 };
        var box = new TextBox { Text = initial, Left = 12, Top = 60, Width = 436 };
        var ok = new Button { Text = "Create", DialogResult = DialogResult.OK, Left = 262, Top = 100, Width = 90 };
        var cancel = new Button { Text = "Cancel", DialogResult = DialogResult.Cancel, Left = 358, Top = 100, Width = 90 };
        f.Controls.AddRange(new Control[] { lbl, box, ok, cancel });
        f.AcceptButton = ok;
        f.CancelButton = cancel;
        f.Shown += (_, _) => { box.Focus(); box.SelectAll(); };
        return f.ShowDialog(this) == DialogResult.OK ? box.Text : null;
    }

    void UpdateGoState()
    {
        var patient = _patientList.SelectedItem as PatientFolder;
        var sub = _subfolderList.SelectedItem as SubfolderItem;
        _go.Enabled = !_busy && patient is not null && sub is not null && _settings.HasScanner;
        _newFolder.Enabled = !_busy && patient is not null;
        _go.BackColor = _go.Enabled ? Color.FromArgb(0, 120, 212) : Color.FromArgb(160, 160, 160);
        _destination.Text = patient is null ? "Pick a patient on the left."
            : sub is null ? $"{patient.Display}\nPick a folder."
            : $"Saving to:\n{(sub.IsRoot ? patient.FolderName : patient.FolderName + "\\" + sub.Name)}";
        if (!_settings.HasScanner) _destination.Text += "\nNo scanner chosen - open Settings.";
    }

    // ---------- Step 3/4: scan, save, report ----------

    async Task StartNewDocument()
    {
        if (_patientList.SelectedItem is not PatientFolder p || _subfolderList.SelectedItem is not SubfolderItem sub) return;
        ClearDocument();
        _docFolder = sub.Path;
        _docBaseName = ScanService.BuildBaseName(_settings.FileNamePattern, DateTime.Now, sub.IsRoot ? "" : sub.Name, p.FolderName);
        if (!sub.IsRoot && !sub.Name.Equals(_settings.LastSubfolder, StringComparison.OrdinalIgnoreCase))
        {
            _settings.LastSubfolder = sub.Name;
            try { _settings.Save(); } catch { /* not critical */ }
        }
        await ScanAndSave(addingPage: false);
    }

    async Task ScanAndSave(bool addingPage)
    {
        if (_docFolder is null || _docBaseName is null) return;
        SetBusy(true);
        _cts = new CancellationTokenSource();
        ShowStatus(_settings.Source == Source.Feeder ? "Scanning from the document feeder... please wait"
            : addingPage ? $"Scanning page {_pages.Count + 1}..." : "Scanning... please wait", Color.FromArgb(255, 244, 206));
        _cancel.Visible = true;

        List<ProcessedImage> scanned;
        try
        {
            scanned = await _scanner.ScanPages(_settings, _cts.Token);
        }
        catch (OperationCanceledException)
        {
            SetBusy(false);
            ShowStatus("Scan cancelled. Nothing was saved for this page.", SystemColors.Control);
            if (_savedPath is not null) ShowSavedButtons();
            return;
        }
        catch (ScanProblemException ex)
        {
            SetBusy(false);
            ShowProblem(ex.Message + "\n\nNothing was saved for this page.", () => ScanAndSave(addingPage));
            return;
        }

        _pages.AddRange(scanned);
        ShowPreview(scanned[0]);
        await SaveCurrent();
    }

    async Task SaveCurrent()
    {
        SetBusy(true);
        ShowStatus("Saving to the archive...", Color.FromArgb(255, 244, 206));
        try
        {
            _savedPath = await _scanner.Save(_pages, _docFolder!, _docBaseName!, _settings, overwritePath: _savedPath);
            SetBusy(false);
            var pages = _pages.Count == 1 ? "" : $" ({_pages.Count} pages)";
            ShowStatus($"Saved{pages}:\n{Path.GetFileName(_savedPath)}\nin {RelativeToArchive(_docFolder!)}", Color.FromArgb(214, 240, 214));
            ShowSavedButtons();
            System.Media.SystemSounds.Asterisk.Play();
            // Ready for the next patient: typing replaces the search; Go again scans another document for the same patient.
            _search.Focus();
            _search.SelectAll();
        }
        catch (ScanProblemException ex)
        {
            SetBusy(false);
            ShowProblem(ex.Message + "\n\nThe scan is kept - press Try again to save it.", SaveCurrent);
        }
    }

    void ShowSavedButtons()
    {
        _addPage.Visible = _settings.Format == OutputFormat.Pdf;
        _openFile.Visible = _openFolder.Visible = true;
    }

    void ShowPreview(ProcessedImage page)
    {
        try
        {
            using var full = page.RenderToBitmap();
            var scale = Math.Min(1.0, 900.0 / Math.Max(full.Width, full.Height));
            var thumb = new Bitmap(full, new Size((int)(full.Width * scale), (int)(full.Height * scale)));
            var old = _preview.Image;
            _preview.Image = thumb;
            old?.Dispose();
        }
        catch (Exception ex) { Log.Write($"Preview failed: {ex.Message}"); }
    }

    void ClearDocument()
    {
        foreach (var p in _pages) p.Dispose();
        _pages.Clear();
        _savedPath = null;
        _docFolder = null;
        _docBaseName = null;
        var old = _preview.Image;
        _preview.Image = null;
        old?.Dispose();
    }

    string RelativeToArchive(string folder)
    {
        var root = _settings.ArchivePath.TrimEnd('\\', '/');
        return folder.StartsWith(root, StringComparison.OrdinalIgnoreCase) ? folder[root.Length..].TrimStart('\\', '/') : folder;
    }

    void SetBusy(bool busy)
    {
        _busy = busy;
        _search.Enabled = _patientList.Enabled = _subfolderList.Enabled = !busy;
        _retry.Visible = _addPage.Visible = _openFile.Visible = _openFolder.Visible = false;
        _cancel.Visible = false;
        UseWaitCursor = busy;
        UpdateGoState();
    }

    void SetIdleStatus() => ShowStatus("Ready.", SystemColors.Control);

    void ShowStatus(string text, Color back)
    {
        _status.Text = text;
        _status.BackColor = back;
        _retry.Visible = false;
    }

    void ShowProblem(string message, Func<Task> retry)
    {
        System.Media.SystemSounds.Hand.Play();
        ShowStatus("Problem: " + message, Color.FromArgb(253, 215, 215));
        _retryAction = retry;
        _retry.Visible = true;
        _retry.Focus();
    }

    bool OpenSettings()
    {
        using var dlg = new SettingsForm(_settings, _scanner);
        var ok = dlg.ShowDialog(this) == DialogResult.OK;
        UpdateStep3Title();
        UpdateGoState();
        return ok;
    }

    static void Shell(string path)
    {
        try { System.Diagnostics.Process.Start(new System.Diagnostics.ProcessStartInfo(path) { UseShellExecute = true }); }
        catch (Exception ex) { MessageBox.Show(ex.Message, "ScanMate"); }
    }
}
