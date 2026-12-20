@echo off
REM ============================================================
REM  goodERP - finish the switch: domain check + https on the Contabo VPS
REM  For when the data is already moved (restore-to-contabo.bat final)
REM  and the erp A record already points at 77.216.164.166.
REM  Double-click it. No questions. Everything the window shows is also
REM  written to switch-finish.log, so Claude can follow it.
REM ============================================================
cd /d "%~dp0"
title goodERP - finish the switch (https)
set "SWITCH_CONFIRMED=1"
set "SWITCH_SKIP_MOVE=1"
cmd /c switch-to-contabo.bat 2>&1 | powershell -NoProfile -Command "$input | Tee-Object -FilePath '%~dp0switch-finish.log'"
