@echo off
REM ============================================================
REM  goodERP - https for erp.goodtechies.com on the Contabo VPS.
REM  Copies the old server's valid Let's Encrypt certificate and account
REM  to the Contabo VPS, installs it in Nginx, then renews it.
REM  Double-click it. No questions. Everything is also written to
REM  fix-https.log for Claude.
REM ============================================================
if /i "%~1"=="inner" goto :inner
cd /d "%~dp0"
title goodERP - https on the Contabo VPS
cmd /c ""%~f0" inner" 2>&1 | powershell -NoProfile -Command "$input | Tee-Object -FilePath '%~dp0fix-https.log'"
echo.
pause
exit /b

:inner
setlocal EnableExtensions
cd /d "%~dp0"
set "NEW=root@77.216.164.166"
set "KEY=%USERPROFILE%\.ssh\goodtechies_hq_deploy"
set "SSHOPT=-o ServerAliveInterval=30 -o ServerAliveCountMax=10 -o StrictHostKeyChecking=accept-new -o BatchMode=yes -o ConnectTimeout=20 -o IdentitiesOnly=yes -i "%KEY%""
echo Sending the script to the Contabo VPS...
ssh %SSHOPT% %NEW% "tr -d '\r' > /root/hq-switch-domain.sh" < "deploy\switch-domain.sh"
if errorlevel 1 (
    echo RESULT: FAILED - could not reach the Contabo VPS
    exit /b 1
)
ssh -n %SSHOPT% %NEW% "STEP=copycert DOMAIN=erp.goodtechies.com OLD_HOST=63.142.251.206 bash /root/hq-switch-domain.sh"
if errorlevel 1 (
    echo RESULT: FAILED - send fix-https.log to Claude
    exit /b 1
)
echo RESULT: DONE - https://erp.goodtechies.com runs on the Contabo VPS
exit /b 0
