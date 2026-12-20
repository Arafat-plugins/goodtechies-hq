@echo off
REM ============================================================
REM  goodERP - SWITCH erp.goodtechies.com to the Contabo VPS
REM
REM  Double-click it. It:
REM    1. FINAL data move (restore-to-contabo.bat final): the old site goes
REM       into maintenance mode, then its last data and files are copied
REM       to the Contabo VPS and checked table by table
REM    2. waits until the domain points at the Contabo VPS. At this point
REM       the "erp" A record in Hostinger is changed to 77.216.164.166
REM       (Claude does it, or you do: hPanel - Domains - goodtechies.com -
REM       Manage DNS - the A record "erp" - Edit)
REM    3. turns on https on the Contabo VPS (Let's Encrypt certificate)
REM    4. points deploy-live.bat and block-other-domains.bat at the
REM       Contabo VPS, so the next deploy goes there
REM
REM  It writes its progress to switch-status.log next to this file.
REM  While it runs, the site shows "back in a moment" (about 10-40 minutes).
REM  The old server keeps everything; nothing there is deleted.
REM ============================================================
setlocal EnableExtensions
cd /d "%~dp0"
title goodERP - switch erp.goodtechies.com to the Contabo VPS

set "DOMAIN=erp.goodtechies.com"
set "NEW_IP=77.216.164.166"
set "OLD_IP=63.142.251.206"
set "NEW=root@%NEW_IP%"
set "CERTBOT_EMAIL=hello@goodtechies.com"
set "KEY=%USERPROFILE%\.ssh\goodtechies_hq_deploy"
set "HELPER=deploy\switch-domain.sh"
set "STATUS=%~dp0switch-status.log"
set "SSHOPT=-o ServerAliveInterval=30 -o ServerAliveCountMax=10 -o StrictHostKeyChecking=accept-new -o BatchMode=yes -o ConnectTimeout=20 -o IdentitiesOnly=yes -i "%KEY%""

echo.
echo ============================================================
echo   goodERP - switch %DOMAIN% to the Contabo VPS
echo ============================================================
echo.
if not exist "%HELPER%" (
    echo [X] %HELPER% is missing next to this file.
    goto :end
)
if not exist "restore-to-contabo.bat" (
    echo [X] restore-to-contabo.bat is missing next to this file.
    goto :end
)
echo     This takes the live ERP offline now ("back in a moment") until the
echo     Contabo VPS answers on https - about 10 to 40 minutes.
echo     Tell the team before you start.
echo.
if defined SWITCH_CONFIRMED goto :confirmed
if defined SWITCH_SKIP_MOVE (
    echo     The data was already moved and checked - going straight to the domain.
    goto :step2
)
choice /c YN /m "    Start the switch now"
if errorlevel 2 goto :end
:confirmed

echo %DATE% %TIME%  STARTED - final data move> "%STATUS%"

REM ---------- 1. final data move ----------
echo.
echo ============================================================
echo   STEP 1 of 3 - final data move (old site goes offline)
echo ============================================================
set "HQ_NOPAUSE=1"
set "HQ_CONFIRMED=1"
call restore-to-contabo.bat final
set "RC=%errorlevel%"
set "HQ_NOPAUSE="
set "HQ_CONFIRMED="
if not "%RC%"=="0" (
    echo %DATE% %TIME%  STOPPED in the final data move, code %RC% >> "%STATUS%"
    echo.
    echo [X] The final data move did not pass ^(code %RC%^). The domain was NOT switched.
    echo     The old site is in maintenance mode: bring it back with  backup-old-vps.bat up
    echo     and send contabo-restore-report.log to Claude.
    goto :end
)

:step2
REM ---------- 2. wait for the domain ----------
echo.
echo ============================================================
echo   STEP 2 of 3 - point %DOMAIN% at %NEW_IP%
echo ============================================================
ssh %SSHOPT% %NEW% "tr -d '\r' > /root/hq-switch-domain.sh" < "%HELPER%"
if errorlevel 1 (
    echo [X] Could not send the script to the Contabo VPS.
    goto :end
)
echo %DATE% %TIME%  WAITING_FOR_DNS - data moved and checked; change the erp A record now>> "%STATUS%"
echo.
echo     The data is on the Contabo VPS and checked. NOW change the DNS record:
echo       Hostinger - Domains - goodtechies.com - Manage DNS
echo       A record "erp": 63.142.251.206  -^>  77.216.164.166   (TTL 300)
echo     or tell Claude "final done" and Claude changes it.
echo     This window checks every 20 seconds and goes on by itself.
echo.
:waitdns
ssh -n %SSHOPT% %NEW% "STEP=dns DOMAIN=%DOMAIN% NEW_IP=%NEW_IP% bash /root/hq-switch-domain.sh"
if not errorlevel 1 goto :https
timeout /t 20 /nobreak >nul
goto :waitdns

:https
echo %DATE% %TIME%  DNS_OK - turning on https>> "%STATUS%"

REM ---------- 3. https ----------
echo.
echo ============================================================
echo   STEP 3 of 3 - https on the Contabo VPS (about 5-10 minutes)
echo ============================================================
echo     If this window closes, it keeps going on the server; run this file
echo     again only if Claude says so.
echo.
ssh -n %SSHOPT% %NEW% "STEP=https DOMAIN=%DOMAIN% CERTBOT_EMAIL=%CERTBOT_EMAIL% bash /root/hq-switch-domain.sh"
if errorlevel 1 (
    echo %DATE% %TIME%  STOPPED while turning on https>> "%STATUS%"
    echo.
    echo [X] https did not come up. Send the messages above to Claude.
    echo     The data is safe on the Contabo VPS; the old server is untouched.
    goto :end
)

REM ---------- 4. the deploy scripts follow the new server ----------
for %%f in (deploy-live.bat block-other-domains.bat) do (
    if exist "%%f" powershell -NoProfile -Command "$p='%~dp0%%f'; $t=[IO.File]::ReadAllText($p); $n=$t.Replace('root@%OLD_IP%','root@%NEW_IP%'); if ($n -ne $t) { [IO.File]::WriteAllText($p,$n); 'updated ' + $p }"
)
echo %DATE% %TIME%  DONE - %DOMAIN% runs on the Contabo VPS with https>> "%STATUS%"

echo.
echo ============================================================
echo   DONE. https://%DOMAIN% runs on the Contabo VPS.
echo   Some phones and PCs may still show "back in a moment" from the old
echo   server for up to 30 minutes, until their DNS cache expires. That is normal.
echo   deploy-live.bat now deploys to the Contabo VPS.
echo   Keep the old server running for a few days, just in case.
echo ============================================================
start "" "https://%DOMAIN%/login"

:end
echo.
pause
endlocal
