@echo off
REM ============================================================
REM  goodERP - start the switch to the Contabo VPS without questions
REM  Double-click it. It runs switch-to-contabo.bat (no Y needed) and
REM  writes everything the window shows to switch-run.log as well,
REM  so Claude can follow every step.
REM ============================================================
cd /d "%~dp0"
title goodERP - switch to the Contabo VPS (running)
set "SWITCH_CONFIRMED=1"
cmd /c switch-to-contabo.bat 2>&1 | powershell -NoProfile -Command "$input | Tee-Object -FilePath '%~dp0switch-run.log'"
