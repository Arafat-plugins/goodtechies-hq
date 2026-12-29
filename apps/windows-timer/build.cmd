@echo off
REM build.cmd - builds the goodERP Timer app for Windows with the C# compiler that ships with the
REM .NET Framework 4.8 on every Windows 10/11 PC: nothing to install, for the builder or the user.
REM   1. compiles and runs tests\SelfTest.cs (the rules in src\Logic.cs); a failure stops here
REM   2. compiles dist\goodERP-Timer-<version>.exe; the version is Api.Version in src\Api.cs
setlocal
cd /d "%~dp0"
set "CSC=%WINDIR%\Microsoft.NET\Framework64\v4.0.30319\csc.exe"
if not exist "%CSC%" set "CSC=%WINDIR%\Microsoft.NET\Framework\v4.0.30319\csc.exe"
if not exist "%CSC%" (echo [X] The .NET Framework C# compiler was not found. & exit /b 1)
for %%I in ("%CSC%") do set "WPF=%%~dpIWPF"
if not exist build mkdir build
if not exist dist mkdir dist

echo [1/2] Self-test...
"%CSC%" -nologo -target:exe -out:build\selftest.exe -r:System.Web.Extensions.dll -r:System.Core.dll src\Logic.cs tests\SelfTest.cs
if errorlevel 1 exit /b 1
build\selftest.exe
if errorlevel 1 (echo [X] Self-test failed. & exit /b 1)

for /f "tokens=5 delims== " %%V in ('findstr /c:"const string Version" src\Api.cs') do set "VERSION=%%~V"
set "VERSION=%VERSION:"=%"
set "VERSION=%VERSION:;=%"
if "%VERSION%"=="" (echo [X] No version in src\Api.cs. & exit /b 1)
set "EXE=goodERP-Timer-%VERSION%.exe"
del /q dist\goodERP-Timer*.exe 2>nul

echo [2/2] %EXE%...
"%CSC%" -nologo -target:winexe -platform:anycpu -optimize+ -out:"dist\%EXE%" ^
  -win32icon:assets\goodERP.ico -win32manifest:assets\app.manifest ^
  -resource:assets\tray.png,GoodErpTimer.tray.png ^
  -resource:assets\logo.png,GoodErpTimer.logo.png ^
  -resource:assets\Styles.xaml,GoodErpTimer.Styles.xaml ^
  -resource:assets\MainWindow.xaml,GoodErpTimer.MainWindow.xaml ^
  -resource:assets\AskWindow.xaml,GoodErpTimer.AskWindow.xaml ^
  -resource:assets\AddTimeWindow.xaml,GoodErpTimer.AddTimeWindow.xaml ^
  -lib:"%WPF%" ^
  -r:System.dll -r:System.Core.dll -r:System.Drawing.dll -r:System.Windows.Forms.dll ^
  -r:System.Net.Http.dll -r:System.Web.Extensions.dll -r:System.Security.dll -r:System.Xaml.dll ^
  -r:PresentationFramework.dll -r:PresentationCore.dll -r:WindowsBase.dll ^
  -r:UIAutomationClient.dll -r:UIAutomationTypes.dll ^
  src\*.cs
if errorlevel 1 exit /b 1
echo [ok] dist\%EXE%
