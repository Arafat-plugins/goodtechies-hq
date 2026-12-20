@echo off
REM ============================================================
REM  goodERP - remove everything that was only for the old server
REM  and the move to the Contabo VPS. Double-click it once.
REM
REM  On this PC it deletes the move's one-off scripts and logs.
REM  On the Contabo VPS it deletes the key that let it copy from the old
REM  server, the move's helper scripts, and the move's temporary copies.
REM  It does NOT touch: the live ERP, its database, files or certificate,
REM  setup-contabo-vps.bat, deploy-live.bat, or the database backups in
REM  %USERPROFILE%\goodtechies-hq-backups.
REM  Then it deletes itself. The result is written to cleanup.log.
REM ============================================================
setlocal EnableExtensions
cd /d "%~dp0"
title goodERP - remove the old-server leftovers
set "NEW=root@77.216.164.166"
set "KEY=%USERPROFILE%\.ssh\goodtechies_hq_deploy"
set "SSHOPT=-o StrictHostKeyChecking=accept-new -o BatchMode=yes -o ConnectTimeout=20 -o IdentitiesOnly=yes -i "%KEY%""
set "LOG=%~dp0cleanup.log"

echo goodERP cleanup %DATE% %TIME%> "%LOG%"
echo.
echo [1/2] Contabo VPS: removing the old-server key and the move's leftovers...
ssh -n %SSHOPT% %NEW% "rm -f /root/.ssh/hq_to_old /root/.ssh/hq_to_old.pub /root/hq-restore-from-old.sh /root/hq-switch-domain.sh /root/hq-new-vps-setup.sh /root/setup-deploy-key.sh /root/hq-deploy-key.out /root/hq-certbot.out /root/hq-certbot-renew.out /root/hq-https.log /root/hq-https.rc /root/hq-install.rc /root/hq-install-shareable.log; rm -rf /root/hq-restore /root/letsencrypt-before-copy-* /root/letsencrypt-accounts-*; echo '    [ok] removed on the Contabo VPS'; certbot certificates 2>/dev/null | grep -E 'Domains|Expiry' | sed 's/^ */    certificate: /'" >> "%LOG%" 2>&1
if errorlevel 1 (echo     [warn] could not reach the Contabo VPS - nothing removed there>> "%LOG%")

echo [2/2] This PC: removing the move's one-off scripts and logs...
for %%f in (
    backup-old-vps.bat restore-to-contabo.bat switch-to-contabo.bat switch-to-contabo-run.bat
    switch-to-contabo-finish.bat fix-https-contabo.bat setup-new-vps.bat
    deploy\old-vps-backup.sh deploy\verify-sha256.ps1 deploy\restore-from-old.sh deploy\switch-domain.sh
    old-vps-backup-report.log contabo-restore-report.log switch-run.log switch-finish.log
    switch-status.log fix-https.log
) do (
    if exist "%%f" (
        del /q "%%f" >nul 2>&1
        if exist "%%f" (echo     [X] could not delete %%f - is it open in another window?>> "%LOG%") else (echo     [ok] deleted %%f>> "%LOG%")
    )
)
echo     done>> "%LOG%"
type "%LOG%"
echo.
echo ============================================================
echo   DONE. Only the Contabo VPS is left in the scripts:
echo     push-to-github.bat  then  deploy-live.bat  -^>  77.216.164.166
echo ============================================================
echo.
pause
(goto) 2>nul & del "%~f0"
