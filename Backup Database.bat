@echo off
rem Saves a backup into the hidden vault. The Backend Panel does the same with one click.
setlocal
cd /d "%~dp0"
set "XAMPP_DIR="
if exist "tools\backend_panel_settings.json" (
    for /f "usebackq delims=" %%i in (`powershell -NoProfile -ExecutionPolicy Bypass -Command "try { $j = Get-Content -LiteralPath 'tools\backend_panel_settings.json' -Raw | ConvertFrom-Json; if ($j.xampp_dir) { $j.xampp_dir } } catch {}"`) do set "XAMPP_DIR=%%i"
)
set "PHPEXE=php"
if exist "C:\xampp\php\php.exe" set "PHPEXE=C:\xampp\php\php.exe"
if defined XAMPP_DIR if exist "%XAMPP_DIR%\php\php.exe" set "PHPEXE=%XAMPP_DIR%\php\php.exe"
"%PHPEXE%" tools\backup.php
pause
