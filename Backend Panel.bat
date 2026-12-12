@echo off
rem Opens the Backend Panel (tools\backend_panel.py), auto-installing Python 3 + tkinter and XAMPP if missing.
setlocal
cd /d "%~dp0"
set "PANEL=%~dp0tools\backend_panel.py"
set "INSTALLER=%~dp0tools\install_dependencies.ps1"

rem Fast check: if XAMPP and Python 3 + tkinter are already installed, launch immediately.
call :check_xampp
if errorlevel 1 goto :auto_install

call :launch_panel
if not errorlevel 1 exit /b 0

:auto_install
echo.
echo ============================================================================
echo  Valencia City Public Market - First-Time Dependency Setup
echo  Installing missing dependencies (Python 3 + tkinter / XAMPP)...
echo ============================================================================
echo.
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%INSTALLER%"
if errorlevel 1 (
    echo.
    echo Automatic dependency setup failed. Check the message above.
    pause
    exit /b 1
)

call :launch_panel
if not errorlevel 1 exit /b 0

echo.
echo Python 3 with tkinter was installed, but could not be launched in this window.
echo Please double-click "Backend Panel.bat" once more.
pause
exit /b 1

:check_xampp
if exist "C:\xampp\php\php.exe" if exist "C:\xampp\apache\bin\httpd.exe" if exist "C:\xampp\mysql\bin\mysqld.exe" exit /b 0
if exist "D:\xampp\php\php.exe" if exist "D:\xampp\apache\bin\httpd.exe" if exist "D:\xampp\mysql\bin\mysqld.exe" exit /b 0
if exist "E:\xampp\php\php.exe" if exist "E:\xampp\apache\bin\httpd.exe" if exist "E:\xampp\mysql\bin\mysqld.exe" exit /b 0
if exist "%~dp0tools\backend_panel_settings.json" (
    powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%INSTALLER%" -CheckOnly >nul 2>nul
    if not errorlevel 1 exit /b 0
)
exit /b 1

:launch_panel
rem 1. Prefer the Python Launcher (py / pyw) when Python 3 + tkinter actually works.
where py >nul 2>nul
if not errorlevel 1 (
    py -3 -c "import tkinter" >nul 2>nul
    if not errorlevel 1 (
        where pyw >nul 2>nul
        if not errorlevel 1 (
            start "" pyw -3 "%PANEL%"
            exit /b 0
        )
        start "" py -3 "%PANEL%"
        exit /b 0
    )
)

rem 2. Otherwise search pythonw.exe on PATH, skipping the Microsoft Store WindowsApps stub.
for /f "delims=" %%i in ('where pythonw 2^>nul') do (
    echo %%i| findstr /i /c:"\WindowsApps\" >nul
    if errorlevel 1 (
        "%%i" -c "import tkinter" >nul 2>nul
        if not errorlevel 1 (
            start "" "%%i" "%PANEL%"
            exit /b 0
        )
    )
)

rem 3. Fallback: search real python.exe on PATH (skipping WindowsApps stub) and check tkinter.
for /f "delims=" %%i in ('where python 2^>nul') do (
    echo %%i| findstr /i /c:"\WindowsApps\" >nul
    if errorlevel 1 (
        "%%i" -c "import tkinter" >nul 2>nul
        if not errorlevel 1 (
            if exist "%%~dpipythonw.exe" (
                start "" "%%~dpipythonw.exe" "%PANEL%"
            ) else (
                start "" "%%i" "%PANEL%"
            )
            exit /b 0
        )
    )
)

rem 4. Fresh-install fallback: check standard Python install directories directly (even before PATH refresh).
for /d %%d in ("%LocalAppData%\Programs\Python\Python3*" "C:\Program Files\Python3*" "C:\Python3*") do (
    if exist "%%~d\python.exe" (
        "%%~d\python.exe" -c "import tkinter" >nul 2>nul
        if not errorlevel 1 (
            if exist "%%~d\pythonw.exe" (
                start "" "%%~d\pythonw.exe" "%PANEL%"
            ) else (
                start "" "%%~d\python.exe" "%PANEL%"
            )
            exit /b 0
        )
    )
)
exit /b 1
