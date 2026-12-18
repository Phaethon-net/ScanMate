using NAPS2.Scan;

namespace ScanMate;

/// <summary>Archive path, scanner choice and scan/file options.</summary>
public sealed class SettingsForm : Form
{
    readonly AppSettings _s;
    readonly ScanService _scanner;

    readonly TextBox _archive = new() { Dock = DockStyle.Fill };
    readonly ComboBox _driver = new() { DropDownStyle = ComboBoxStyle.DropDownList, Dock = DockStyle.Fill };
    readonly ComboBox _device = new() { DropDownStyle = ComboBoxStyle.DropDownList, Dock = DockStyle.Fill };
    readonly Button _find = new() { Text = "Find scanners", AutoSize = true };
    readonly Label _findStatus = new() { AutoSize = true, ForeColor = SystemColors.GrayText };
    readonly ComboBox _dpi = new() { DropDownStyle = ComboBoxStyle.DropDownList, Width = 120 };
    readonly ComboBox _colour = new() { DropDownStyle = ComboBoxStyle.DropDownList, Width = 160 };
    readonly ComboBox _source = new() { DropDownStyle = ComboBoxStyle.DropDownList, Width = 260 };
    readonly ComboBox _paper = new() { DropDownStyle = ComboBoxStyle.DropDownList, Width = 120 };
    readonly ComboBox _format = new() { DropDownStyle = ComboBoxStyle.DropDownList, Width = 160 };
    readonly NumericUpDown _quality = new() { Minimum = 30, Maximum = 100, Width = 80 };
    readonly TextBox _pattern = new() { Dock = DockStyle.Fill };
    readonly Label _patternPreview = new() { AutoSize = true, ForeColor = SystemColors.GrayText };

    sealed record DriverItem(string Key, string Text) { public override string ToString() => Text; }
    sealed record DeviceItem(ScanDevice Device) { public override string ToString() => Device.Name; }

    public SettingsForm(AppSettings settings, ScanService scanner)
    {
        _s = settings;
        _scanner = scanner;

        Text = "ScanMate settings";
        Font = new Font("Segoe UI", 10f);
        StartPosition = FormStartPosition.CenterParent;
        FormBorderStyle = FormBorderStyle.FixedDialog;
        MaximizeBox = MinimizeBox = false;
        AutoScaleMode = AutoScaleMode.Dpi;
        ClientSize = new Size(780, 600);

        var grid = new TableLayoutPanel
        {
            Dock = DockStyle.Fill, Padding = new Padding(16), ColumnCount = 3, AutoSize = true,
        };
        grid.ColumnStyles.Add(new ColumnStyle(SizeType.AutoSize));
        grid.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100));
        grid.ColumnStyles.Add(new ColumnStyle(SizeType.AutoSize));

        var browse = new Button { Text = "Browse...", AutoSize = true };
        browse.Click += (_, _) => BrowseArchive();
        AddRow(grid, "Patient archive folder", _archive, browse);
        AddRow(grid, "", new Label
        {
            AutoSize = true, ForeColor = SystemColors.GrayText,
            Text = @"The folder that holds the SURNAME_Forenames_dd-mm-yyyy folders, e.g. P:\Patients",
        });

        _driver.Items.Add(new DriverItem("Wia", "WIA - Windows scanner driver (USB or network)"));
        _driver.Items.Add(new DriverItem("Escl", "eSCL / AirScan - network scanner, no driver needed"));
        AddRow(grid, "Connection", _driver);
        AddRow(grid, "Scanner", _device, _find);
        AddRow(grid, "", _findStatus);

        foreach (var d in new[] { 150, 200, 300, 400, 600 }) _dpi.Items.Add(d);
        _colour.Items.AddRange(new object[] { ColourMode.Colour, ColourMode.Greyscale, ColourMode.BlackAndWhite });
        _paper.Items.AddRange(new object[] { PaperSize.A4, PaperSize.Letter });
        _source.Items.AddRange(new object[] { Source.Glass, Source.Feeder });
        _format.Items.AddRange(new object[] { OutputFormat.Pdf, OutputFormat.Jpeg, OutputFormat.Png });
        AddRow(grid, "Scan from", _source);
        AddRow(grid, "Resolution (dpi)", _dpi);
        AddRow(grid, "Colour", _colour);
        AddRow(grid, "Paper size", _paper);
        AddRow(grid, "File type", _format);
        AddRow(grid, "JPEG quality", _quality);
        AddRow(grid, "File name", _pattern);
        AddRow(grid, "", _patternPreview);
        AddRow(grid, "", new Label
        {
            AutoSize = true, ForeColor = SystemColors.GrayText,
            Text = "Tokens: {date} {time} {subfolder} {patient}. A _2, _3 ... suffix is added if the name is taken.",
        });

        var ok = new Button { Text = "Save", DialogResult = DialogResult.None, AutoSize = true, MinimumSize = new Size(100, 0) };
        var cancel = new Button { Text = "Cancel", DialogResult = DialogResult.Cancel, AutoSize = true, MinimumSize = new Size(100, 0) };
        ok.Click += (_, _) => SaveAndClose();
        var buttons = new FlowLayoutPanel { FlowDirection = FlowDirection.RightToLeft, Dock = DockStyle.Bottom, AutoSize = true, Padding = new Padding(12) };
        buttons.Controls.AddRange(new Control[] { cancel, ok });
        var where = new Label
        {
            Dock = DockStyle.Bottom, AutoSize = true, Padding = new Padding(16, 0, 16, 0), ForeColor = SystemColors.GrayText,
            Text = "Settings file: " + (_s.LoadedFrom ?? AppSettings.PortablePath),
        };
        Controls.Add(grid);
        Controls.Add(where);
        Controls.Add(buttons);
        AcceptButton = ok;
        CancelButton = cancel;

        // Load current values
        _archive.Text = _s.ArchivePath;
        _driver.SelectedIndex = ScanService.ParseDriver(_s.ScannerDriver) == Driver.Escl ? 1 : 0;
        if (_s.HasScanner)
        {
            var current = new DeviceItem(new ScanDevice(ScanService.ParseDriver(_s.ScannerDriver), _s.ScannerId, _s.ScannerName));
            _device.Items.Add(current);
            _device.SelectedIndex = 0;
        }
        _dpi.SelectedItem = _dpi.Items.Contains(_s.Dpi) ? _s.Dpi : 300;
        _colour.SelectedItem = _s.Colour;
        _paper.SelectedItem = _s.Paper;
        _source.SelectedItem = _s.Source;
        _format.SelectedItem = _s.Format;
        _quality.Value = Math.Clamp(_s.JpegQuality, 30, 100);
        _pattern.Text = _s.FileNamePattern;

        _pattern.TextChanged += (_, _) => UpdatePreview();
        _format.SelectedIndexChanged += (_, _) => UpdatePreview();
        _driver.SelectedIndexChanged += async (_, _) => await FindScanners();
        _find.Click += async (_, _) => await FindScanners();
        UpdatePreview();

        Shown += async (_, _) => { if (!_s.HasScanner) await FindScanners(); };
    }

    static void AddRow(TableLayoutPanel grid, string label, Control field, Control? extra = null)
    {
        int row = grid.RowCount++;
        grid.RowStyles.Add(new RowStyle(SizeType.AutoSize));
        grid.Controls.Add(new Label { Text = label, AutoSize = true, Anchor = AnchorStyles.Left, Margin = new Padding(0, 8, 12, 0) }, 0, row);
        grid.Controls.Add(field, 1, row);
        if (extra is not null) grid.Controls.Add(extra, 2, row);
    }

    void BrowseArchive()
    {
        using var dlg = new FolderBrowserDialog
        {
            Description = "Choose the main patient archive folder",
            UseDescriptionForTitle = true,
            InitialDirectory = Directory.Exists(_archive.Text) ? _archive.Text : "",
        };
        if (dlg.ShowDialog(this) == DialogResult.OK) _archive.Text = dlg.SelectedPath;
    }

    async Task FindScanners()
    {
        var driverKey = ((DriverItem)_driver.SelectedItem!).Key;
        var previousId = (_device.SelectedItem as DeviceItem)?.Device.ID ?? _s.ScannerId;
        _find.Enabled = _driver.Enabled = false;
        _findStatus.Text = "Looking for scanners...";
        try
        {
            var devices = await _scanner.ListScanners(ScanService.ParseDriver(driverKey));
            _device.Items.Clear();
            foreach (var d in devices) _device.Items.Add(new DeviceItem(d));
            var match = _device.Items.Cast<DeviceItem>().FirstOrDefault(d => d.Device.ID == previousId);
            if (match is not null) _device.SelectedItem = match;
            else if (_device.Items.Count > 0) _device.SelectedIndex = 0;
            _findStatus.Text = devices.Count switch
            {
                0 => "No scanners found. Check it is switched on, connected, and its driver is installed - or try the other connection type.",
                1 => "1 scanner found.",
                _ => $"{devices.Count} scanners found.",
            };
        }
        catch (Exception ex)
        {
            _findStatus.Text = ex.Message;
        }
        finally
        {
            _find.Enabled = _driver.Enabled = true;
        }
    }

    void UpdatePreview()
    {
        var ext = (_format.SelectedItem as OutputFormat?) switch { OutputFormat.Jpeg => ".jpg", OutputFormat.Png => ".png", _ => ".pdf" };
        _patternPreview.Text = "Example: " +
            ScanService.BuildBaseName(_pattern.Text, DateTime.Now, "Letters", "SMITH_Mary_01-02-1950") + ext;
    }

    void SaveAndClose()
    {
        var archive = _archive.Text.Trim();
        if (archive.Length > 0 && !Directory.Exists(archive) &&
            MessageBox.Show(this, $"The folder\n{archive}\ncan't be reached right now. Save anyway?", "ScanMate",
                MessageBoxButtons.YesNo, MessageBoxIcon.Warning) != DialogResult.Yes)
            return;

        _s.ArchivePath = archive;
        _s.ScannerDriver = ((DriverItem)_driver.SelectedItem!).Key;
        if (_device.SelectedItem is DeviceItem d)
        {
            _s.ScannerId = d.Device.ID;
            _s.ScannerName = d.Device.Name;
        }
        _s.Dpi = (int)_dpi.SelectedItem!;
        _s.Colour = (ColourMode)_colour.SelectedItem!;
        _s.Paper = (PaperSize)_paper.SelectedItem!;
        _s.Source = (Source)_source.SelectedItem!;
        _s.Format = (OutputFormat)_format.SelectedItem!;
        _s.JpegQuality = (int)_quality.Value;
        _s.FileNamePattern = string.IsNullOrWhiteSpace(_pattern.Text) ? AppSettings.DefaultPattern : _pattern.Text.Trim();

        try
        {
            _s.Save();
            DialogResult = DialogResult.OK;
            Close();
        }
        catch (Exception ex)
        {
            MessageBox.Show(this, ex.Message, "ScanMate", MessageBoxButtons.OK, MessageBoxIcon.Error);
        }
    }
}
