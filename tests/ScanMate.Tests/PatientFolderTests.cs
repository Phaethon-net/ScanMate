using ScanMate;
using Xunit;

public class PatientFolderTests
{
    [Theory]
    [InlineData("SMITH_Mary_01-02-1950", "SMITH", "Mary")]
    [InlineData("SMITH_JONES_Mary_Ann_01-02-1950", "SMITH JONES", "Mary Ann")]
    [InlineData("O'BRIEN_Sean_31-12-2001", "O'BRIEN", "Sean")]
    [InlineData("SMITH-JONES_Mary-Ann_01-02-1950", "SMITH-JONES", "Mary-Ann")]
    [InlineData("SMITH_MARY_01-02-1950", "SMITH", "MARY")]
    public void Parses_valid_names(string folder, string surnames, string forenames)
    {
        var p = PatientFolder.TryParse(@"P:\Patients\" + folder);
        Assert.NotNull(p);
        Assert.Equal(surnames, p!.Surnames);
        Assert.Equal(forenames, p.Forenames);
    }

    [Theory]
    [InlineData("Templates")]
    [InlineData("SMITH_Mary")]
    [InlineData("SMITH_Mary_1950-02-01")]
    [InlineData("SMITH_Mary_31-02-1950")]
    public void Ignores_other_folders(string folder) => Assert.Null(PatientFolder.TryParse(@"P:\Patients\" + folder));

    [Theory]
    [InlineData("smi", true)]
    [InlineData("smith mary", true)]
    [InlineData("mary jones", true)]
    [InlineData("01/02/1950", true)]
    [InlineData("01.02", true)]
    [InlineData("1950", true)]
    [InlineData("smith 1951", false)]
    [InlineData("brown", false)]
    public void Search(string query, bool expected)
    {
        var p = PatientFolder.TryParse(@"P:\Patients\SMITH_JONES_Mary_Ann_01-02-1950")!;
        Assert.Equal(expected, p.Matches(PatientFolder.SplitTerms(query)));
    }
}
