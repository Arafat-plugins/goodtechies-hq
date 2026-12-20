@echo off
REM ============================================================
REM  goodERP - set up the ERP on the NEW server (Contabo, 77.216.164.166)
REM
REM  Double-click it. It:
REM    1. warns you if something on this PC is not on GitHub yet
REM       (the new server gets its code from GitHub, like the live one)
REM    2. connects to the new server: paste its root password ONCE,
REM       after that this PC logs in with its key (the same key file
REM       deploy-live.bat uses)
REM    3. checks the server runs Ubuntu 24.04 or 22.04, installs git and
REM       gives the server its own read-only GitHub key. The first time,
REM       it copies that key and opens GitHub: paste it there, come back,
REM       press a key
REM    4. downloads the code and runs deploy\install.sh on the server's IP
REM       (plain http, about 10-15 minutes). It keeps running on the server
REM       even if this window closes; run this file again to follow it
REM    5. opens http://77.216.164.166 and saves the install log (without the
REM       password) next to this file as contabo-vps-install.log
REM
REM  It does not touch the OLD server or the domain. The database move and
REM  pointing erp.goodtechies.com at this server are separate steps.
REM  Safe to run any number of times.
REM ============================================================
setlocal EnableExtensions EnableDelayedExpansion
cd /d "%~dp0"
title goodERP - set up the Contabo VPS

set "NEW_IP=77.216.164.166"
set "SERVER=root@%NEW_IP%"
set "REPO=Arafat-plugins/goodtechies-hq"
set "KEY=%USERPROFILE%\.ssh\goodtechies_hq_deploy"
set "HELPER=deploy\new-vps-setup.sh"
set "KEYSCRIPT=deploy\setup-deploy-key.sh"
set "SSHOPT=-o ServerAliveInterval=30 -o ServerAliveCountMax=10 -o StrictHostKeyChecking=accept-new"
set "LOCAL_LOG=%~dp0contabo-vps-install.log"

echo.
echo ============================================================
echo   goodERP - set up the ERP on the Contabo VPS %NEW_IP%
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
if not exist "%KEYSCRIPT%" (
    echo [X] %KEYSCRIPT% is missing next to this file.
    goto :end
)

REM ---------- 1. is everything on GitHub? ----------
echo [1/5] Checking that your work is on GitHub...
where git >nul 2>&1
if errorlevel 1 (
    echo     [warn] git is not on this PC - skipping this check.
    goto :login
)
git fetch --quiet origin main
set "DIRTY=0"
set "AHEAD=0"
for /f %%n in ('git status --porcelain 2^>nul ^| find /c /v ""') do set "DIRTY=%%n"
for /f %%n in ('git rev-list --count origin/main..HEAD 2^>nul') do set "AHEAD=%%n"
if "!DIRTY!!AHEAD!"=="00" (
    echo     [ok] Everything on this PC is on GitHub.
    goto :login
)
if not "!DIRTY!"=="0" echo     [warn] !DIRTY! changed file or files on this PC are NOT on GitHub yet.
if not "!AHEAD!"=="0" echo     [warn] !AHEAD! commit or commits on this PC are NOT pushed yet.
echo         The new server gets only what is on GitHub. Run push-to-github.bat first to include them.
choice /c YN /m "    Set up the new server with what is on GitHub anyway"
if errorlevel 2 goto :end

:login
REM ---------- 2. login with this PC's key; the password only once ----------
echo.
echo [2/5] Connecting to the new server...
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
echo.
echo     First time on this server: paste the NEW server's root password when asked
echo     (right-click pastes), then press Enter. Nothing shows while you paste; that is normal.
echo     It is the password from Contabo's e-mail or the one you set in the Contabo panel.
type "%KEY%.pub" | ssh %SSHOPT% -o ConnectTimeout=20 %SERVER% "umask 077; mkdir -p ~/.ssh; cat >> ~/.ssh/authorized_keys"
if errorlevel 1 (
    echo     [X] Could not log in - wrong password, or the server is not reachable yet.
    goto :end
)
ssh %SSHOPT% -o BatchMode=yes -o ConnectTimeout=20 -o IdentitiesOnly=yes -i "%KEY%" %SERVER% "true" >nul 2>&1
if errorlevel 1 (
    echo     [X] The password worked but the key login does not. Send the messages above to Claude.
    goto :end
)
echo     [ok] From now on this PC logs in to the new server without a password.

:loggedin
set "SSHOPT=%SSHOPT% -o IdentitiesOnly=yes -i "%KEY%""
echo     [ok] Connected to %NEW_IP%.

REM ---------- 3. OS check, git, the server's GitHub key ----------
echo.
echo [3/5] Preparing the server...
REM tr removes Windows line endings before bash reads the scripts.
ssh %SSHOPT% %SERVER% "tr -d '\r' > /root/setup-deploy-key.sh" < "%KEYSCRIPT%"
if errorlevel 1 goto :sendfail
ssh %SSHOPT% %SERVER% "tr -d '\r' > /root/hq-new-vps-setup.sh" < "%HELPER%"
if errorlevel 1 goto :sendfail
ssh %SSHOPT% %SERVER% "STEP=prepare REPO=%REPO% bash /root/hq-new-vps-setup.sh"
set "RC=%errorlevel%"
if "%RC%"=="0" goto :install
if not "%RC%"=="5" goto :failed

:deploykey
echo.
echo     The server needs permission to read the code on GitHub (read-only).
ssh %SSHOPT% %SERVER% "cat /root/.ssh/hq_github.pub" | clip
echo     Its key is now COPIED. GitHub opens in your browser:
echo       1. Title: new server Contabo
echo       2. Key: click in the box and press Ctrl+V
echo       3. Leave "Allow write access" OFF, then click "Add key"
start "" "https://github.com/%REPO%/settings/keys/new"
:waitkey
echo.
echo     When GitHub shows the key as added, come back here.
pause
ssh %SSHOPT% %SERVER% "STEP=check-repo REPO=%REPO% bash /root/hq-new-vps-setup.sh"
set "RC=%errorlevel%"
if "%RC%"=="0" goto :install
if not "%RC%"=="5" goto :failed
echo     [X] GitHub does not accept the key yet.
ssh %SSHOPT% %SERVER% "cat /root/.ssh/hq_github.pub" | clip
echo         The key is copied again. Check it was added to %REPO% and try once more.
choice /c YN /m "    Try again"
if errorlevel 2 goto :end
goto :waitkey

:install
REM ---------- 4. code + install.sh ----------
echo.
echo [4/5] Installing the ERP on the server. This takes about 10-15 minutes.
echo       If this window closes, the install keeps going on the server:
echo       run setup-contabo-vps.bat again to follow it.
echo.
ssh %SSHOPT% %SERVER% "STEP=install REPO=%REPO% DOMAIN=%NEW_IP% bash /root/hq-new-vps-setup.sh"
set "RC=%errorlevel%"
scp %SSHOPT% %SERVER%:/root/hq-install-shareable.log "%LOCAL_LOG%" >nul 2>&1
if not "%RC%"=="0" goto :failed

REM ---------- 5. check from this PC ----------
echo.
echo [5/5] Checking from this PC...
set "CODE="
where curl >nul 2>&1
if not errorlevel 1 (
    for /f %%c in ('curl -s -o NUL -w "%%{http_code}" --max-time 20 http://%NEW_IP%/login') do set "CODE=%%c"
    echo     http://%NEW_IP%/login answered: !CODE!   ^(200 = working^)
)
echo.
echo ============================================================
echo   DONE. The ERP runs on the new server: http://%NEW_IP%
echo   It has only the five seeded team members for now. The seed
echo   password is printed above, under "Generated seed password".
echo   Next: move the database from the old server, then the domain.
echo   The install log (no password in it) is saved as contabo-vps-install.log
echo ============================================================
start "" "http://%NEW_IP%/login"
goto :end

:sendfail
echo     [X] Could not send the setup scripts to the server.
goto :end

:failed
echo.
echo ============================================================
echo   STOPPED (code %RC%). The reason is in the messages above.
if exist "%LOCAL_LOG%" echo   The install log is saved as contabo-vps-install.log - send it to Claude.
echo ============================================================

:end
echo.
pause
endlocal
