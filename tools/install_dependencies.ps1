param(
    [switch]$CheckOnly
)

$ErrorActionPreference = 'Stop'
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12

$ToolsDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$ProjectDir = Split-Path -Parent $ToolsDir
$SettingsPath = Join-Path $ToolsDir 'backend_panel_settings.json'

function Write-Step([string]$Message) {
    Write-Host "[Valcity Setup] $Message" -ForegroundColor Cyan
}

function Write-Ok([string]$Message) {
    Write-Host "[OK] $Message" -ForegroundColor Green
}

function Write-Warn([string]$Message) {
    Write-Host "[WARN] $Message" -ForegroundColor Yellow
}

function Refresh-SessionPath {
    $machinePath = [Environment]::GetEnvironmentVariable('Path', 'Machine')
    $userPath = [Environment]::GetEnvironmentVariable('Path', 'User')
    $parts = @()
    if ($machinePath) { $parts += $machinePath }
    if ($userPath) { $parts += $userPath }
    $env:Path = ($parts -join ';')
}

function Find-WorkingPython {
    # 1. Try py launcher
    $pyCmd = Get-Command py -ErrorAction SilentlyContinue
    if ($pyCmd) {
        & py -3 -c "import tkinter" *> $null
        if ($LASTEXITCODE -eq 0) {
            return 'py -3'
        }
    }

    # 2. Try python / python3 on PATH (excluding WindowsApps Store stub)
    foreach ($name in @('python', 'python3')) {
        $cmds = Get-Command $name -All -ErrorAction SilentlyContinue
        foreach ($c in $cmds) {
            if ($c.Source -and ($c.Source -notlike '*\WindowsApps\*') -and (Test-Path $c.Source)) {
                & $c.Source -c "import tkinter" *> $null
                if ($LASTEXITCODE -eq 0) {
                    return $c.Source
                }
            }
        }
    }

    # 3. Try standard install locations
    $candidates = @()
    if ($env:LocalAppData) {
        $candidates += Get-ChildItem -Path (Join-Path $env:LocalAppData 'Programs\Python\Python3*\python.exe') -ErrorAction SilentlyContinue
    }
    $candidates += Get-ChildItem -Path 'C:\Program Files\Python3*\python.exe' -ErrorAction SilentlyContinue
    $candidates += Get-ChildItem -Path 'C:\Python3*\python.exe' -ErrorAction SilentlyContinue
    foreach ($exe in $candidates) {
        & $exe.FullName -c "import tkinter" *> $null
        if ($LASTEXITCODE -eq 0) {
            return $exe.FullName
        }
    }

    return $null
}

function Test-XamppDir([string]$Dir) {
    if ([string]::IsNullOrWhiteSpace($Dir)) { return $false }
    # Skip drives that don't exist (e.g. no D:\ on this PC); Join-Path throws on them in PS 5.1.
    try {
        if (-not (Test-Path -LiteralPath $Dir -ErrorAction Stop)) { return $false }
    } catch { return $false }
    $base = $Dir.TrimEnd('\')
    $httpd = "$base\apache\bin\httpd.exe"
    $mysqld = "$base\mysql\bin\mysqld.exe"
    $php = "$base\php\php.exe"
    return (Test-Path -LiteralPath $httpd) -and (Test-Path -LiteralPath $mysqld) -and (Test-Path -LiteralPath $php)
}

function Find-XamppDir {
    $configured = $null
    if (Test-Path $SettingsPath) {
        try {
            $json = Get-Content -Path $SettingsPath -Raw | ConvertFrom-Json
            if ($json.xampp_dir) { $configured = [string]$json.xampp_dir }
        } catch {
        }
    }

    foreach ($dir in @($configured, 'C:\xampp', 'D:\xampp', 'E:\xampp')) {
        if (Test-XamppDir $dir) {
            return $dir
        }
    }
    return $null
}

function Install-Python3 {
    Write-Step "Python 3 with tkinter was not found. Installing Python 3.12..."

    $winget = Get-Command winget -ErrorAction SilentlyContinue
    if ($winget) {
        Write-Step "Trying winget (Python.Python.3.12)..."
        & winget install -e --id Python.Python.3.12 --scope user --accept-package-agreements --accept-source-agreements --silent
        Refresh-SessionPath
        $found = Find-WorkingPython
        if ($found) {
            Write-Ok "Python 3 installed via winget ($found)."
            return $found
        }
    }

    $installerUrl = 'https://www.python.org/ftp/python/3.12.8/python-3.12.8-amd64.exe'
    $installerPath = Join-Path $env:TEMP 'valcity-python-3.12.8-amd64.exe'
    Write-Step "Downloading official Python 3.12.8 installer..."
    Invoke-WebRequest -Uri $installerUrl -OutFile $installerPath -UseBasicParsing

    Write-Step "Running silent Python installer (with PATH and tcl/tk)..."
    $proc = Start-Process -FilePath $installerPath -ArgumentList '/quiet', 'InstallAllUsers=0', 'PrependPath=1', 'Include_tcltk=1', 'Include_launcher=1' -Wait -PassThru
    if ($proc.ExitCode -ne 0) {
        throw "Python installer exited with code $($proc.ExitCode)."
    }

    Refresh-SessionPath
    $found = Find-WorkingPython
    if (-not $found) {
        throw "Python 3 installed, but tkinter is still not available. Please restart your PC or run the Python installer with tcl/tk enabled."
    }
    Write-Ok "Python 3 installed ($found)."
    return $found
}

function Install-Xampp {
    Write-Step "XAMPP (Apache + MySQL/MariaDB + PHP) was not found. Installing XAMPP..."

    $winget = Get-Command winget -ErrorAction SilentlyContinue
    if ($winget) {
        Write-Step "Trying winget (ApacheFriends.Xampp.8.2)..."
        & winget install -e --id ApacheFriends.Xampp.8.2 --accept-package-agreements --accept-source-agreements
        $found = Find-XamppDir
        if ($found) {
            Write-Ok "XAMPP installed via winget at $found."
            return $found
        }
    }

    $installerUrl = 'https://sourceforge.net/projects/xampp/files/XAMPP%20Windows/8.2.12/xampp-windows-x64-8.2.12-0-VS16-installer.exe/download'
    $installerPath = Join-Path $env:TEMP 'valcity-xampp-installer.exe'
    Write-Step "Downloading official XAMPP 8.2.12 installer (this may take a minute)..."
    Invoke-WebRequest -Uri $installerUrl -OutFile $installerPath -UseBasicParsing -UserAgent 'Mozilla/5.0'

    Write-Step "Running XAMPP installer into C:\xampp..."
    $proc = Start-Process -FilePath $installerPath -ArgumentList '--mode', 'unattended', '--unattendedmodeui', 'minimal', '--prefix', 'C:\xampp' -Wait -PassThru
    if ($proc.ExitCode -ne 0) {
        Write-Warn "Unattended XAMPP install exited with $($proc.ExitCode); launching interactive installer..."
        $proc2 = Start-Process -FilePath $installerPath -Wait -PassThru
        if ($proc2.ExitCode -ne 0) {
            throw "XAMPP installer exited with code $($proc2.ExitCode)."
        }
    }

    $found = Find-XamppDir
    if (-not $found) {
        throw "XAMPP installation completed, but C:\xampp was not detected."
    }
    Write-Ok "XAMPP installed at $found."
    return $found
}

# --- Main ---

$pythonExe = Find-WorkingPython
$xamppDir = Find-XamppDir

if ($CheckOnly) {
    if ($pythonExe) { Write-Ok "Python 3 + tkinter ready: $pythonExe" } else { Write-Warn "Python 3 + tkinter missing." }
    if ($xamppDir) { Write-Ok "XAMPP ready: $xamppDir" } else { Write-Warn "XAMPP missing." }
    if ($pythonExe -and $xamppDir) { exit 0 } else { exit 1 }
}

Write-Step "Unblocking downloaded files (clearing Mark of the Web)..."
Get-ChildItem -Path $ProjectDir -Recurse -File -ErrorAction SilentlyContinue | Unblock-File -ErrorAction SilentlyContinue

if ($ProjectDir -like '*OneDrive*') {
    Write-Warn "This project is inside a OneDrive folder. Moving it to C:\ValcityMarket is recommended if Windows blocks batch files."
}

$logsDir = Join-Path $ProjectDir 'backend\logs'
if (-not (Test-Path $logsDir)) {
    New-Item -ItemType Directory -Path $logsDir -Force | Out-Null
}

if (-not $pythonExe) {
    $pythonExe = Install-Python3
} else {
    Write-Ok "Python 3 + tkinter already installed: $pythonExe"
}

if (-not $xamppDir) {
    $xamppDir = Install-Xampp
} else {
    Write-Ok "XAMPP already installed: $xamppDir"
}

# Save non-default xampp_dir if XAMPP lives on D:\xampp etc.
if ($xamppDir -and ($xamppDir -ne 'C:\xampp')) {
    $settings = @{}
    if (Test-Path $SettingsPath) {
        try {
            $loaded = Get-Content -Path $SettingsPath -Raw | ConvertFrom-Json
            foreach ($prop in $loaded.PSObject.Properties) {
                $settings[$prop.Name] = $prop.Value
            }
        } catch {
        }
    }
    $settings['xampp_dir'] = $xamppDir
    $settings | ConvertTo-Json -Depth 4 | Set-Content -Path $SettingsPath -Encoding UTF8
    Write-Ok "Saved xampp_dir=$xamppDir to tools\backend_panel_settings.json."
}

Write-Ok "All dependencies are installed and ready."

# Create a Desktop shortcut pointing directly to signed pythonw.exe so future launches never hit .bat Smart App Control blocks.
try {
    $pythonwTarget = $null
    if ($pythonExe -eq 'py -3') {
        $resolved = (& py -3 -c "import sys; print(sys.executable)" 2>$null).Trim()
        if ($resolved) {
            $pw = Join-Path (Split-Path -Parent $resolved) 'pythonw.exe'
            if (Test-Path $pw) { $pythonwTarget = $pw } else { $pythonwTarget = $resolved }
        }
    } elseif ($pythonExe -and (Test-Path $pythonExe)) {
        $pw = Join-Path (Split-Path -Parent $pythonExe) 'pythonw.exe'
        if (Test-Path $pw) { $pythonwTarget = $pw } else { $pythonwTarget = $pythonExe }
    }

    if ($pythonwTarget) {
        $desktopDir = [Environment]::GetFolderPath('Desktop')
        if ($desktopDir -and (Test-Path $desktopDir)) {
            $lnkPath = Join-Path $desktopDir 'Valencia Market Panel.lnk'
            $panelScript = Join-Path $ToolsDir 'backend_panel.py'
            $wsh = New-Object -ComObject WScript.Shell
            $sc = $wsh.CreateShortcut($lnkPath)
            $sc.TargetPath = $pythonwTarget
            $sc.Arguments = "`"$panelScript`""
            $sc.WorkingDirectory = $ProjectDir
            $sc.Description = 'Valencia City Public Market Backend Panel'
            $sc.Save()
            Write-Ok "Created Desktop shortcut: Valencia Market Panel.lnk (direct signed Python launch)."
        }
    }
} catch {
    Write-Warn "Could not create Desktop shortcut: $_"
}

exit 0
