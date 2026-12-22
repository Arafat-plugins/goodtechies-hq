# goodERP Timer for Windows

A tray app for remote employees (December 2026 issue list, phase 4; decision 13-01). It is the same
timer as the website and the Chrome extension, and it names the **program in front** each minute,
which the extension cannot see ("Outside Chrome (other programs)" on Remote activity).

- **No install, no runtime:** a 128 KB `goodERP-Timer.exe` for the .NET Framework 4.8 that every
  Windows 10/11 PC already has. Runs as the signed-in user (no administrator prompt).
- **Pairs with the extension's code** (Profile → Connect timer extension), `client: desktop`.
- **Each minute, while the timer runs:** the program in front (name only, e.g. "Microsoft Word"),
  whether the keyboard/mouse was used, whether sound was playing, whether any program had the
  microphone → one sample with `programs` (docs/extension-api.md §5), queued on disk, sent in batches.
- **Never:** window titles, file names, paths, keystrokes, screenshots. The name is cleaned to the
  server's own pattern before it leaves the PC (`ProgramNames.Sanitize`), and the server refuses
  anything else.
- **Idle:** after `idle_prompt_seconds` with no input (and no sound, mic or "I'm in a meeting"), the
  four-button question; the server's auto-pause shows Resume / Stop. While the app runs, the
  extension leaves the question to it (`activity.desktop_alive`).
- **With the extension:** both can run. The extension names websites, the app names programs; the
  busier state of a minute wins (`ActivityService::storeSamples`).
- **Stops it did not make** (sleep, no network for good) are announced with a Windows notification.

| File | What it is |
| --- | --- |
| `src/Logic.cs` | The rules, no Windows calls: program names, the minute's state, the idle clock, times, JSON, the queue |
| `src/Activity.cs` | Windows readings: program in front, last input, speaker level, microphone in use |
| `src/Api.cs`, `src/Store.cs` | The timer API; settings in `%APPDATA%\goodERP Timer\` (token encrypted for this Windows user, DPAPI) |
| `src/TrayApp.cs`, `src/Program.cs` | The tray icon and menu, the minute loop, single instance, crash log (`%APPDATA%\goodERP Timer\error.log`) |
| `src/Ui.cs`, `assets/*.xaml` | The modern window (WPF, loaded at run time by `XamlReader`, so `csc.exe` is still all the build needs): Connect, Start, the running clock, Today, Right now, options; the idle dialog. Light/dark with Windows, goodERP orange |
| `tests/SelfTest.cs` | 55 checks of `Logic.cs`, run by every build |
| `tests/Probe.cs` | A real-PC, real-server check: Windows readings, then pair → start → one minute with programs → stop |
| `tests/Seed.cs` | Screenshot helper: pairs this Windows user's settings with a server and starts a timer; `--clear` undoes all of it |

## Build

```
build.cmd
```

Uses `%WINDIR%\Microsoft.NET\Framework64\v4.0.30319\csc.exe` (C# 5). Runs the self-test, then writes
`dist\goodERP-Timer.exe`. The exe is not code-signed, so Windows SmartScreen asks once: **More info →
Run anyway**.

Probe against a local server (`start-hq.bat` running), with a code minted for a remote employee:

```
build\probe.exe http://localhost:8000 ABCD2345
```
