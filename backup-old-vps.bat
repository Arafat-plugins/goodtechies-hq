@echo off
REM ============================================================
REM  goodERP - COMPLETE backup of the OLD live server (63.142.251.206)
REM
REM  Double-click it. It:
REM    1. logs in to the old server (the same saved login as deploy-live.bat;
REM       the root password once if this PC has none yet)
REM    2. on the server: dumps the database and reads the dump back, counts
REM       the rows of every table, copies .env (APP_KEY, passwords, keys) and
REM       packs the server configuration
REM    3. downloads all of it, plus every uploaded file (storage\app), to
REM         %USERPROFILE%\goodtechies-hq-backups\old-vps-<date-time>\
REM    4. checks every downloaded file against the server's SHA256 checksums
REM    5. writes old-vps-backup-report.log next to this file (no secrets in it)
REM
REM  The live site keeps running: the database copy is one consistent
REM  snapshot. Nothing on the old server is changed or deleted.
REM
REM  Options (type them after the name in a command window):
REM    backup-old-vps.bat final   for the SWITCH-OVER: puts the old site into
REM                               maintenance mode first and leaves it there,
REM                               so nothing new is written after the copy
REM    backup-old-vps.bat up      ends that maintenance mode again
REM
REM  The backup folder holds .env with every password: keep it private,
REM  never put it in the goodtechies-hq folder or on GitHub.
REM ============================================================
setlocal EnableExtensions
cd /d "%~dp0"
title goodERP - backup of the old server

set "SERVER=root@63.142.251.206"
set "KEY=%USERPROFILE%\.ssh\goodtechies_hq_deploy"
set "HELPER=deploy\old-vps-backup.sh"
set "VERIFY=deploy\verify-sha256.ps1"
set "BACKUPS=%USERPROFILE%\goodtechies-hq-backups"
set "REPORT=%~dp0old-vps-backup-report.log"
set "SSHOPT=-o ServerAliveInterval=30 -o ServerAliveCountMax=10 -o StrictHostKeyChecking=accept-new"
set "MODE=normal"
set "FINAL=0"
for %%a in (%*) do (
    if /i "%%~a"=="final" set "MODE=final"
    if /i "%%~a"=="up" set "MODE=up"
)
if "%MODE%"=="final" set "FINAL=1"

echo.
echo ============================================================
if "%MODE%"=="up"    echo   goodERP - end the maintenance mode on the old server
if "%MODE%"=="final" echo   goodERP - FINAL backup of the old server (site goes offline)
if "%MODE%"=="normal" echo   goodERP - complete backup of the old server
echo ============================================================
echo.

where ssh >nul 2>&1
if errorlevel 1 (
    echo [X] ssh is not installed on this PC.
    echo     Windows Settings - Apps - Optional features - Add "OpenSSH Client", then run this again.
    goto :end
)
if not exist "%HELPER%" (
    echo [X] %HELPER% is missing next to this file.
    goto :end
)
if not exist "%VERIFY%" (
    echo [X] %VERIFY% is missing next to this file.
    goto :end
)

if not "%MODE%"=="final" goto :login
echo     FINAL puts https://erp.goodtechies.com into maintenance mode now and leaves
echo     it there, so nobody can work on the old server after the copy.
echo     Use it only when you are about to switch to the new server.
choice /c YN /m "    Take the site offline and make the final backup"
if errorlevel 2 goto :end

:login
REM ---------- 1. login ----------
echo [1/5] Connecting to the old server...
if exist "%KEY%" goto :testkey
if not exist "%USERPROFILE%\.ssh" mkdir "%USERPROFILE%\.ssh"
ssh-keygen -q -t ed25519 -N "" -C "goodtechies-hq deploy %COMPUTERNAME%" -f "%KEY%"
if errorlevel 1 (
    echo     [X] Could not create this PC's key.
    goto :end
)
:testkey
ssh %SSHOPT% -o BatchMode=yes -o ConnectTimeout=20 -o IdentitiesOnly=yes -i "%KEY%" %SERVER% "true" >nul 2>&1
if not errorlevel 1 goto :loggedin
echo     Paste the OLD server's root password when asked (right-click pastes), then Enter.
echo     Nothing shows while you paste; that is normal. It is asked only this once.
type "%KEY%.pub" | ssh %SSHOPT% -o ConnectTimeout=20 %SERVER% "umask 077; mkdir -p ~/.ssh; cat >> ~/.ssh/authorized_keys"
if errorlevel 1 (
    echo     [X] Could not log in - wrong password, or the server is not reachable.
    goto :end
)
ssh %SSHOPT% -o BatchMode=yes -o ConnectTimeout=20 -o IdentitiesOnly=yes -i "%KEY%" %SERVER% "true" >nul 2>&1
if errorlevel 1 (
    echo     [X] The password worked but the key login does not. Send the messages above to Claude.
    goto :end
)
:loggedin
set "SSHOPT=%SSHOPT% -o IdentitiesOnly=yes -i "%KEY%""
echo     [ok] Connected to the old server.

REM tr removes Windows line endings before bash reads the script.
ssh %SSHOPT% %SERVER% "tr -d '\r' > /root/hq-old-vps-backup.sh" < "%HELPER%"
if errorlevel 1 (
    echo     [X] Could not send the backup script to the server.
    goto :end
)

if not "%MODE%"=="up" goto :backup
ssh %SSHOPT% %SERVER% "STEP=up bash /root/hq-old-vps-backup.sh"
if errorlevel 1 (
    echo     [X] The old site could not be brought back. Send the messages above to Claude.
) else (
    echo.
    echo   DONE. https://erp.goodtechies.com runs on the old server again.
)
goto :end

:backup
for /f %%t in ('powershell -NoProfile -Command "Get-Date -Format yyyy-MM-dd-HHmmss"') do set "STAMP=%%t"
set "DEST=%BACKUPS%\old-vps-%STAMP%"

REM ---------- 2. on the server ----------
echo.
echo [2/5] Backing up on the server (database, .env, configuration)...
ssh %SSHOPT% %SERVER% "STEP=prepare STAMP=%STAMP% FINAL=%FINAL% bash /root/hq-old-vps-backup.sh"
if errorlevel 1 goto :failed

REM ---------- 3. download ----------
echo.
echo [3/5] Downloading to %DEST% ...
if not exist "%DEST%" mkdir "%DEST%"
echo     uploaded files (storage\app) - this can take a few minutes...
ssh %SSHOPT% %SERVER% "STEP=storage STAMP=%STAMP% bash /root/hq-old-vps-backup.sh" > "%DEST%\storage-app.tar.gz"
if errorlevel 1 goto :failed
echo     database, .env, configuration, checksums...
scp -q %SSHOPT% "%SERVER%:/root/hq-migration/%STAMP%/*" "%DEST%"
if errorlevel 1 goto :failed

REM ---------- 4. verify ----------
echo.
echo [4/5] Checking every file against the server's checksums...
set "VOUT=%TEMP%\hq-backup-verify.txt"
powershell -NoProfile -ExecutionPolicy Bypass -File "%VERIFY%" "%DEST%" > "%VOUT%"
set "VRC=%errorlevel%"
type "%VOUT%"

REM ---------- 5. report (no secrets) ----------
echo.
echo [5/5] Writing old-vps-backup-report.log ...
(
    type "%DEST%\manifest.txt"
    echo.
    echo saved on this PC in: %DEST%
    echo.
    echo checksum check on this PC:
    type "%VOUT%"
    if "%VRC%"=="0" (echo RESULT: COMPLETE - every file is identical to the server) else (echo RESULT: NOT COMPLETE - see the lines above)
) > "%REPORT%"
del /q "%VOUT%" >nul 2>&1

echo.
echo ============================================================
if not "%VRC%"=="0" (
    echo   The backup is NOT complete: a file is missing or different.
    echo   Run this file again. old-vps-backup-report.log says which one.
    goto :summary_end
)
echo   DONE. Complete backup, every file checked:
echo     %DEST%
echo   db.dump, env.txt, storage-app.tar.gz, server-config.tar.gz,
echo   rowcounts.txt, manifest.txt, SHA256SUMS
echo.
echo   env.txt holds every password and APP_KEY: keep this folder private.
if "%FINAL%"=="1" (
    echo.
    echo   The OLD site is in maintenance mode now. To bring it back:
    echo     backup-old-vps.bat up
)
:summary_end
echo ============================================================
start "" "%DEST%"
goto :end

:failed
echo.
echo ============================================================
echo   STOPPED. The reason is in the messages above.
if "%FINAL%"=="1" echo   If the old site went into maintenance, bring it back with: backup-old-vps.bat up
echo ============================================================

:end
echo.
pause
endlocal
