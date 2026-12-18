@echo off
rem Builds the portable single-file ScanMate.exe into the "publish" folder.
rem Needs the .NET 10 SDK: https://dotnet.microsoft.com/download/dotnet/10.0
dotnet publish src\ScanMate\ScanMate.csproj -c Release -o publish
if errorlevel 1 (
  echo.
  echo Build FAILED.
  exit /b 1
)
echo.
echo Done: publish\ScanMate.exe
