using System.Globalization;
using System.Text.RegularExpressions;

namespace ScanMate;

/// <summary>
/// A patient folder named SURNAMES_Forenames_dd-mm-yyyy, e.g. "SMITH_JONES_Mary_Ann_01-02-1950".
/// Upper-case parts before the forenames are treated as surnames.
/// </summary>
public sealed partial class PatientFolder
{
    public required string FullPath { get; init; }
    public required string FolderName { get; init; }
    public required string Surnames { get; init; }
    public required string Forenames { get; init; }
    public required DateOnly DateOfBirth { get; init; }

    public string Dob => DateOfBirth.ToString("dd-MM-yyyy", CultureInfo.InvariantCulture);
    public string Display => $"{Surnames}, {Forenames}   ({Dob})";
    public override string ToString() => Display;

    [GeneratedRegex(@"^\d{2}-\d{2}-\d{4}$")]
    private static partial Regex DateRx();

    public static PatientFolder? TryParse(string fullPath)
    {
        var trimmed = fullPath.TrimEnd('\\', '/');
        var name = trimmed[(trimmed.LastIndexOfAny(new[] { '\\', '/' }) + 1)..];
        var parts = name.Split('_', StringSplitOptions.RemoveEmptyEntries);
        if (parts.Length < 3) return null;

        var datePart = parts[^1];
        if (!DateRx().IsMatch(datePart) ||
            !DateOnly.TryParseExact(datePart, "dd-MM-yyyy", CultureInfo.InvariantCulture, DateTimeStyles.None, out var dob))
            return null;

        var nameParts = parts[..^1];
        // Leading all-caps parts are surnames; the rest are forenames.
        int surnameCount = 0;
        while (surnameCount < nameParts.Length && IsUpper(nameParts[surnameCount])) surnameCount++;
        if (surnameCount == nameParts.Length) surnameCount = nameParts.Length - 1; // forenames also in caps
        if (surnameCount == 0) surnameCount = 1;                                   // surname not in caps

        return new PatientFolder
        {
            FullPath = fullPath,
            FolderName = name,
            Surnames = string.Join(" ", nameParts[..surnameCount]),
            Forenames = string.Join(" ", nameParts[surnameCount..]),
            DateOfBirth = dob,
        };
    }

    static bool IsUpper(string s) => s.Any(char.IsLetter) && s.Where(char.IsLetter).All(char.IsUpper);

    /// <summary>
    /// Every word typed must appear somewhere in the surname, forenames or date of birth.
    /// Dates can be typed with - / or . separators, e.g. "smi 1950" or "mary 01/02/1950".
    /// </summary>
    public bool Matches(string[] terms)
    {
        if (terms.Length == 0) return true;
        var hay = $"{Surnames} {Forenames} {Dob}".ToUpperInvariant().Replace('-', ' ');
        var dob = Dob;
        foreach (var raw in terms)
        {
            var t = raw.ToUpperInvariant();
            var asDate = t.Replace('/', '-').Replace('.', '-');
            if (asDate.Contains('-'))
            {
                if (!dob.Contains(asDate)) return false;
            }
            else if (!hay.Contains(t)) return false;
        }
        return true;
    }

    public static string[] SplitTerms(string query) =>
        query.Split(new[] { ' ', ',', '_' }, StringSplitOptions.RemoveEmptyEntries);

    public static (List<PatientFolder> patients, int skipped) LoadAll(string archivePath)
    {
        var list = new List<PatientFolder>();
        int skipped = 0;
        foreach (var dir in Directory.EnumerateDirectories(archivePath))
        {
            var p = TryParse(dir);
            if (p is null) skipped++;
            else list.Add(p);
        }
        list.Sort((a, b) =>
        {
            int c = string.Compare(a.Surnames, b.Surnames, StringComparison.OrdinalIgnoreCase);
            if (c != 0) return c;
            c = string.Compare(a.Forenames, b.Forenames, StringComparison.OrdinalIgnoreCase);
            return c != 0 ? c : a.DateOfBirth.CompareTo(b.DateOfBirth);
        });
        return (list, skipped);
    }
}
