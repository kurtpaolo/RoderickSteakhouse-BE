@echo off
setlocal enabledelayedexpansion
title Roderick Steak House - Backend Setup

set "BE_DIR=%~dp0"
if "%BE_DIR:~-1%"=="\" set "BE_DIR=%BE_DIR:~0,-1%"

echo.
echo ============================================================
echo   Roderick Steak House - Backend Dependency Installer
echo ============================================================
echo.

if not exist "%BE_DIR%\composer.json" (
    echo [ERROR] composer.json not found in "%BE_DIR%".
    goto :fail
)

call :add_common_paths

:: [1/3] PHP 8.2+ (install via winget if missing)
echo [1/3] Checking PHP...
where php >nul 2>&1
if errorlevel 1 (
    echo       PHP not found. Installing PHP 8.3 via winget...
    where winget >nul 2>&1
    if errorlevel 1 (
        echo [ERROR] winget is not available on this Windows machine.
        echo         Install App Installer from the Microsoft Store or install PHP 8.2+ manually.
        goto :fail
    )
    winget install --id PHP.PHP.8.3 -e --source winget --accept-package-agreements --accept-source-agreements
    if errorlevel 1 (
        echo [ERROR] Automatic PHP installation failed.
        goto :fail
    )
    call :refresh_path
    call :add_common_paths
    where php >nul 2>&1
    if errorlevel 1 (
        echo [ERROR] PHP was installed but could not be found in PATH yet.
        echo         Close this window, open a new Command Prompt, and run setup.bat again.
        goto :fail
    )
)

for /f "delims=" %%v in ('php -r "echo PHP_VERSION;"') do echo       - PHP %%v ready

:: Persist PHP folder into User PATH if needed
powershell -NoProfile -ExecutionPolicy Bypass -Command ^
    "$phpBin = (& php -r 'echo PHP_BINARY;' | Select-Object -First 1).Trim(); " ^
    "$phpDir = Split-Path -Parent $phpBin; " ^
    "$userPath = [Environment]::GetEnvironmentVariable('Path', 'User'); " ^
    "$machPath = [Environment]::GetEnvironmentVariable('Path', 'Machine'); " ^
    "$all = (($machPath + ';' + $userPath) -split ';') | ForEach-Object { $_.Trim().TrimEnd('\') }; " ^
    "if ($phpDir -and ($all -notcontains $phpDir.TrimEnd('\'))) { " ^
    "  $newPath = if ($userPath) { $userPath.TrimEnd(';') + ';' + $phpDir } else { $phpDir }; " ^
    "  [Environment]::SetEnvironmentVariable('Path', $newPath, 'User'); " ^
    "  Write-Host ('      - Added PHP to User PATH: ' + $phpDir) " ^
    "}"

:: Enable required PHP extensions and configure SSL CA bundle
echo       - Checking required PHP extensions and SSL certificates...
powershell -NoProfile -ExecutionPolicy Bypass -Command ^
    "$phpBin = (& php -r 'echo PHP_BINARY;' | Select-Object -First 1).Trim(); " ^
    "$phpDir = Split-Path -Parent $phpBin; " ^
    "$ini = Join-Path $phpDir 'php.ini'; " ^
    "$loaded = (& php -m) | ForEach-Object { $_.Trim().ToLower() }; " ^
    "$needed = @('curl','fileinfo','mbstring','openssl','pdo_pgsql','pgsql','zip'); " ^
    "$missing = @($needed | Where-Object { $loaded -notcontains $_ }); " ^
    "$phpInfo = (& php -i) -join \"`n\"; " ^
    "$curCa = if ($phpInfo -match '(?m)^curl\.cainfo => ([^\r\n=>]+)') { $matches[1].Trim() } else { '' }; " ^
    "$sslCa = if ($phpInfo -match '(?m)^openssl\.cafile => ([^\r\n=>]+)') { $matches[1].Trim() } else { '' }; " ^
    "$needCa = $false; " ^
    "if (-not $curCa -or $curCa -eq 'no value' -or -not (Test-Path $curCa)) { $needCa = $true } " ^
    "if (-not $sslCa -or $sslCa -eq 'no value' -or -not (Test-Path $sslCa)) { $needCa = $true } " ^
    "if ($missing.Count -eq 0 -and -not $needCa) { Write-Host '      - PHP extensions and SSL certificates are ready'; exit 0 } " ^
    "if (-not (Test-Path $ini)) { " ^
    "  $devIni = Join-Path $phpDir 'php.ini-development'; " ^
    "  $prodIni = Join-Path $phpDir 'php.ini-production'; " ^
    "  if (Test-Path $devIni) { Copy-Item $devIni $ini } " ^
    "  elseif (Test-Path $prodIni) { Copy-Item $prodIni $ini } " ^
    "  else { New-Item -ItemType File -Path $ini -Force | Out-Null } " ^
    "  Write-Host ('      - Created ' + $ini); " ^
    "} " ^
    "$content = Get-Content -Raw -Path $ini; " ^
    "if ($missing.Count -gt 0) { " ^
    "  if ($content -match '(?m)^;\s*extension_dir\s*=\s*\"ext\"') { " ^
    "    $content = [regex]::Replace($content, '(?m)^;\s*extension_dir\s*=\s*\"ext\"', 'extension_dir = \"ext\"'); " ^
    "  } elseif ($content -notmatch '(?m)^extension_dir\s*=') { " ^
    "    $content += \"`r`nextension_dir = `\"ext`\"`r`n\"; " ^
    "  } " ^
    "  foreach ($ext in $missing) { " ^
    "    $pat = '(?m)^;\s*extension\s*=\s*' + [regex]::Escape($ext) + '\b'; " ^
    "    if ($content -match $pat) { $content = [regex]::Replace($content, $pat, 'extension=' + $ext) } " ^
    "    elseif ($content -notmatch ('(?m)^extension\s*=\s*' + [regex]::Escape($ext) + '\b')) { $content += \"`r`nextension=$ext`r`n\" } " ^
    "  } " ^
    "  Write-Host ('      - Enabled PHP extensions in php.ini: ' + ($missing -join ', ')); " ^
    "} " ^
    "if ($needCa) { " ^
    "  $sslDir = Join-Path $phpDir 'extras\ssl'; " ^
    "  if (-not (Test-Path $sslDir)) { New-Item -ItemType Directory -Path $sslDir -Force | Out-Null } " ^
    "  $caFile = Join-Path $sslDir 'cacert.pem'; " ^
    "  if (-not (Test-Path $caFile)) { " ^
    "    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12; " ^
    "    Invoke-WebRequest -Uri 'https://curl.se/ca/cacert.pem' -OutFile $caFile -UseBasicParsing; " ^
    "  } " ^
    "  $caLine = [char]34 + $caFile + [char]34; " ^
    "  foreach ($key in @('curl.cainfo','openssl.cafile')) { " ^
    "    $kPat = '(?m)^;?\s*' + [regex]::Escape($key) + '\s*=.*$'; " ^
    "    if ($content -match $kPat) { $content = [regex]::Replace($content, $kPat, $key + ' = ' + $caLine) } " ^
    "    else { $content += \"`r`n$key = $caLine`r`n\" } " ^
    "  } " ^
    "  Write-Host ('      - Configured SSL CA bundle: ' + $caFile); " ^
    "} " ^
    "[IO.File]::WriteAllText($ini, $content, (New-Object System.Text.UTF8Encoding($false)))"

:: [2/3] Composer (download official composer.phar if missing)
echo.
echo [2/3] Checking Composer...
where composer >nul 2>&1
if errorlevel 1 (
    echo       Composer not found. Installing Composer into %LOCALAPPDATA%\ComposerBin...
    set "COMP_DIR=%LOCALAPPDATA%\ComposerBin"
    if not exist "!COMP_DIR!" mkdir "!COMP_DIR!"
    powershell -NoProfile -ExecutionPolicy Bypass -Command ^
        "[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12; " ^
        "Invoke-WebRequest -Uri 'https://getcomposer.org/composer-stable.phar' -OutFile '%LOCALAPPDATA%\ComposerBin\composer.phar' -UseBasicParsing"
    if errorlevel 1 (
        echo [ERROR] Failed to download Composer from https://getcomposer.org/.
        goto :fail
    )
    > "!COMP_DIR!\composer.bat" echo @php "%%~dp0composer.phar" %%*
    set "PATH=%PATH%;!COMP_DIR!"
    powershell -NoProfile -ExecutionPolicy Bypass -Command ^
        "$dir = '%LOCALAPPDATA%\ComposerBin'; " ^
        "$userPath = [Environment]::GetEnvironmentVariable('Path', 'User'); " ^
        "$parts = ($userPath -split ';') | ForEach-Object { $_.Trim().TrimEnd('\') }; " ^
        "if ($parts -notcontains $dir) { " ^
        "  $newPath = if ($userPath) { $userPath.TrimEnd(';') + ';' + $dir } else { $dir }; " ^
        "  [Environment]::SetEnvironmentVariable('Path', $newPath, 'User'); " ^
        "}"
    echo       - Composer installed and added to User PATH
) else (
    echo       - Composer ready
)

:: [3/3] Install Laravel packages
echo.
echo [3/3] Installing Laravel dependencies...
pushd "%BE_DIR%"
call composer install --no-interaction --prefer-dist
if errorlevel 1 (
    popd
    echo [ERROR] composer install failed.
    goto :fail
)
popd

echo.
echo ============================================================
echo   Backend setup complete.
echo ============================================================
echo.
echo NOTE: .env was NOT created or modified. Place your .env file here first.
echo Open a NEW terminal in this folder and run:
echo   php artisan serve
echo.
pause
exit /b 0

:add_common_paths
if exist "C:\xampp\php\php.exe" set "PATH=%PATH%;C:\xampp\php"
if exist "C:\php\php.exe" set "PATH=%PATH%;C:\php"
if exist "%LOCALAPPDATA%\ComposerBin\composer.bat" set "PATH=%PATH%;%LOCALAPPDATA%\ComposerBin"
if exist "C:\ProgramData\ComposerSetup\bin\composer.bat" set "PATH=%PATH%;C:\ProgramData\ComposerSetup\bin"
if exist "%LOCALAPPDATA%\Microsoft\WinGet\Links" set "PATH=%PATH%;%LOCALAPPDATA%\Microsoft\WinGet\Links"
for /d %%d in ("%LOCALAPPDATA%\Microsoft\WinGet\Packages\PHP.PHP.*") do (
    if exist "%%~d\php.exe" set "PATH=%PATH%;%%~d"
)
exit /b 0

:refresh_path
for /f "usebackq delims=" %%p in (`powershell -NoProfile -Command "[Environment]::GetEnvironmentVariable('Path','Machine') + ';' + [Environment]::GetEnvironmentVariable('Path','User')"`) do (
    set "PATH=%%p"
)
exit /b 0

:fail
echo.
echo ============================================================
echo   Backend setup stopped because of an error above.
echo ============================================================
echo.
pause
exit /b 1
