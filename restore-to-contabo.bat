@echo off
REM ============================================================
REM  goodERP - move the data from the OLD server to the Contabo VPS
REM
REM  Double-click it. It:
REM    1. logs in to both servers with this PC's saved key
REM       (setup-contabo-vps.bat and backup-old-vps.bat set that up)
REM    2. lets the Contabo VPS copy from the old server directly, server to
REM       server (only from 77.216.164.166) - the PC does not carry the data
REM    3. old server: a fresh backup (database checked, .env, row counts)
REM    4. Contabo VPS: fetches it and every uploaded file, keeps the old .env
REM       (APP_KEY, VAPID, Firebase, mail, Reverb) with its own passwords
REM       and address, replaces its database with the old one, runs a full
REM       release, and checks every table, APP_KEY, the files and the login
REM    5. saves contabo-restore-report.log next to this file (no secrets)
REM
REM  The old site keeps running and erp.goodtechies.com still points at it.
REM  The copy on the Contabo VPS is for checking at http://77.216.164.166 .
REM  If anything fails, the Contabo VPS puts its previous state back.
REM
REM  Options (type them after the name in a command window):
REM    restore-to-contabo.bat final   the SWITCH-OVER copy: the old site goes into
REM                                   maintenance mode first and stays there, so
REM                                   nothing is lost; then point the domain.
REM  Safe to run again: each run copies the old server's data afresh.
REM ============================================================
setlocal EnableExtensions
cd /d "%~dp0"
title goodERP - move the data to the Contabo VPS

set "OLD_IP=63.142.251.206"
set "NEW_IP=77.216.164.166"
set "OLD=root@%OLD_IP%"
set "NEW=root@%NEW_IP%"
set "KEY=%USERPROFILE%\.ssh\goodtechies_hq_deploy"
set "OLD_HELPER=deploy\old-vps-backup.sh"
set "NEW_HELPER=deploy\restore-from-old.sh"
set "REPORT=%~dp0contabo-restore-report.log"
set "SSHOPT=-o ServerAliveInterval=30 -o ServerAliveCountMax=10 -o StrictHostKeyChecking=accept-new -o BatchMode=yes -o ConnectTimeout=20 -o IdentitiesOnly=yes -i "%KEY%""
set "FINAL=0"
set "RC=1"
for %%a in (%*) do if /i "%%~a"=="final" set "FINAL=1"

echo.
echo ============================================================
if "%FINAL%"=="1" (echo   goodERP - FINAL move: old server -^> Contabo VPS) else (echo   goodERP - copy the data: old server -^> Contabo VPS)
echo ============================================================
echo.

where ssh >nul 2>&1
if errorlevel 1 (
    echo [X] ssh is not installed on this PC.
    goto :end
)
if not exist "%OLD_HELPER%" (
    echo [X] %OLD_HELPER% is missing next to this file.
    goto :end
)
if not exist "%NEW_HELPER%" (
    echo [X] %NEW_HELPER% is missing next to this file.
    goto :end
)
if not exist "%KEY%" (
    echo [X] This PC has no saved login yet. Run setup-contabo-vps.bat and backup-old-vps.bat first.
    goto :end
)

if not "%FINAL%"=="1" goto :login
if defined HQ_CONFIRMED goto :login
echo     FINAL puts https://erp.goodtechies.com into maintenance mode now and leaves it
echo     there. Use it only right before you point the domain at the Contabo VPS.
choice /c YN /m "    Take the old site offline and make the final move"
if errorlevel 2 goto :end

:login
REM ---------- 1. both logins ----------
echo [1/5] Connecting to both servers...
echo     old server %OLD_IP% ...
ssh -n %SSHOPT% %OLD% "true" >nul 2>&1
if errorlevel 1 (
    echo     [X] Cannot log in to the old server %OLD_IP% with the saved key. Run backup-old-vps.bat once.
    goto :end
)
echo     Contabo VPS %NEW_IP% ...
ssh -n %SSHOPT% %NEW% "true" >nul 2>&1
if errorlevel 1 (
    echo     [X] Cannot log in to the Contabo VPS %NEW_IP% with the saved key. Run setup-contabo-vps.bat once.
    goto :end
)
echo     [ok] old server and Contabo VPS
REM tr removes Windows line endings before bash reads the scripts.
ssh %SSHOPT% %OLD% "tr -d '\r' > /root/hq-old-vps-backup.sh" < "%OLD_HELPER%"
if errorlevel 1 goto :sendfail
ssh %SSHOPT% %NEW% "tr -d '\r' > /root/hq-restore-from-old.sh" < "%NEW_HELPER%"
if errorlevel 1 goto :sendfail

REM ---------- 2. server to server ----------
echo.
echo [2/5] Letting the Contabo VPS copy from the old server...
set "PUB=%TEMP%\hq-new-to-old.pub"
ssh -n %SSHOPT% %NEW% "STEP=keygen bash /root/hq-restore-from-old.sh" > "%PUB%"
if errorlevel 1 goto :failed
ssh %SSHOPT% %OLD% "STEP=authorize FROM_IP=%NEW_IP% bash /root/hq-old-vps-backup.sh" < "%PUB%"
if errorlevel 1 goto :failed
del /q "%PUB%" >nul 2>&1

REM ---------- 3. fresh backup on the old server ----------
echo.
echo [3/5] Fresh backup on the old server...
for /f %%t in ('powershell -NoProfile -Command "Get-Date -Format yyyy-MM-dd-HHmmss"') do set "STAMP=%%t"
ssh -n %SSHOPT% %OLD% "STEP=prepare STAMP=%STAMP% FINAL=%FINAL% bash /root/hq-old-vps-backup.sh"
if errorlevel 1 goto :failed

REM ---------- 4. restore on the Contabo VPS ----------
echo.
echo [4/5] Restoring on the Contabo VPS. This takes about 5-15 minutes
echo       (the uploaded files are about 1 GB, then a full release).
echo       If this window closes, it keeps going on the server: run this file
echo       again to follow it. Do not click inside this window - press Esc if
echo       the title starts with "Select".
echo.
ssh -n %SSHOPT% %NEW% "STEP=restore STAMP=%STAMP% OLD_HOST=%OLD_IP% bash /root/hq-restore-from-old.sh"
set "RC=%errorlevel%"

REM ---------- 5. report ----------
echo.
echo [5/5] Saving contabo-restore-report.log ...
scp -q %SSHOPT% "%NEW%:/root/hq-restore/%STAMP%/restore-report.txt" "%REPORT%" >nul 2>&1

echo.
echo ============================================================
if "%RC%"=="0" (
    echo   DONE. The Contabo VPS runs with the old server's data.
    echo   Every table, APP_KEY, the files and the login page checked.
    echo   Open http://%NEW_IP% and sign in as usual ^(same password, same 2FA^).
    if not defined HQ_NOPAUSE start "" "http://%NEW_IP%/login"
    goto :summary_end
)
if "%RC%"=="3" (
    echo   Restored, but a check did not match. contabo-restore-report.log says which.
    goto :summary_end
)
if "%RC%"=="2" (
    echo   The restore failed, so the Contabo VPS was put back as it was.
    echo   The reason is in the messages above.
    goto :summary_end
)
echo   STOPPED (code %RC%) before changing anything. The reason is above.
:summary_end
if "%FINAL%"=="1" (
    echo.
    echo   The OLD site is in maintenance mode now.
    if not defined HQ_NOPAUSE echo   If you do NOT switch now, bring it back with: backup-old-vps.bat up
)
echo ============================================================
goto :end

:sendfail
echo     [X] Could not send the scripts to the servers.
goto :end

:failed
echo.
echo ============================================================
echo   STOPPED. The reason is in the messages above. Nothing on the
echo   Contabo VPS was changed yet.
if "%FINAL%"=="1" echo   Bring the old site back with: backup-old-vps.bat up
echo ============================================================

:end
echo.
if not defined HQ_NOPAUSE pause
endlocal & exit /b %RC%
