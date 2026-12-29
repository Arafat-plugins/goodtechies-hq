# goodERP Timer for Windows

A tray app for remote employees (December 2026 issue list, phase 4; decision 13-01). It is the same
timer as the website and the Chrome extension, and it names the **program in front** each minute,
which the extension cannot see ("Outside Chrome (other programs)" on Remote activity), and since 1.7.0 the
**website in front** in Chrome, Edge and Brave, without the extension (decision 13-17).

- **No install, no runtime:** a 208 KB `goodERP-Timer-<version>.exe` for the .NET Framework 4.8 that every
  Windows 10/11 PC already has. Runs as the signed-in user (no administrator prompt).
- **Pairs with the extension's code** (Profile → Connect timer extension), `client: desktop`.
- **Each minute, while the timer runs:** the program in front (name only, e.g. "Microsoft Word"),
  whether the keyboard/mouse was used, whether sound was playing, whether any program had the
  microphone → one sample with `programs` (docs/extension-api.md §5), queued on disk, sent in batches.
- **Screenshots** only when an Admin turned them on and the person confirmed the notice (decision 13-11): `ShotClock` picks
  the moment, `Screenshot.cs` takes and blurs, `docs/extension-api.md` §10 has the rules.
- **Websites (1.7.0):** `Browser.cs` reads the browser's own address box through UI Automation, on its own thread, and
  `Websites.Read` keeps the domain only. Private windows are `private`; when that cannot be told nothing is recorded.
  While somebody types in the box the page they are on counts, not the text. It stops at the toolbar, so the browser's
  web accessibility mode (which slows pages) stays off. Not read: Firefox and web apps in their own window.
- **Never:** page addresses, window titles, file names, paths, keystrokes. The name is cleaned to the
  server's own pattern before it leaves the PC (`ProgramNames.Sanitize`), and the server refuses
  anything else.
- **Idle begins after `idle_prompt_seconds` (5 minutes) of nothing at all**, and is counted from there; the minutes
  before it are work. Not idle: keyboard or mouse, sound, a video keeping the screen on, the microphone, a meeting,
  or an open program at work by itself (half a processor core or 1 MB/s over half a minute, with what it started;
  not while the screen is locked). Only totals are read, never what a program does.
- **When it begins** the tracker window itself
  comes to the middle of the screen, on top but without taking the keyboard: the ring counts the idle time, the
  work time stands still, and the choices are Keep time, Discard time, It was a meeting, End day. Once the server
  has paused the timer by itself they are Back to work and End day. Answered, the window goes back where it was.
  While the app runs, the extension leaves the question to it (`activity.desktop_alive`).
- **With the extension:** both can run. The app names the programs. A minute has one website list, from
  whichever of the two named more of it; the busier state of a minute wins (`ActivityService::storeSamples`).
- **Stops it did not make** (sleep, no network for good) are announced with a Windows notification.
- **One main timer (decision 13-03):** **Start work** opens general work (the server first asks why the
  last working day ended early, when it did); the Tasks tab (project and task drop-downs, **Start task**)
  records time on a task, which then shows on the Timer tab until **Stop task**; **End day** stops the timer.
- **Break (1.2.0, decision 13-05):** a drop-down: Lunch, Prayer, Tea or rest, Personal, Meeting, Other. The
  break has its own clock in the ring. **Meeting counts as work**: the timer goes on, idle is not asked, for up
  to 60 minutes. **Back to work** ends either.
- **Add time (1.2.0):** time worked with the timer off (day, from, to, task or general work, why). It waits for
  an Admin and counts once they accept it; time already recorded is refused.
- **The window:** Timer / Tasks / Activity tabs, no explanations on screen (what is recorded is in the ••• menu
  and in INSTALL.md). One fixed size on every tab; who is signed in is in the title bar ("Tapu — goodERP
  Timer", with "(offline)" when it is). Tasks also lists today's time per task. Activity is one day (totals, programs, websites),
  eight rows a page so it never scrolls; each program or website has a delete button (decision 13-13).
- **The version** is in the file's name, at the top of the window and in the file's details; `Api.Version` is the one place
  it is set. A newer file closes the older copy that runs (`OldCopy`) and takes over "Start with Windows" (`Store.FollowFileName`).
- **On the taskbar (1.6.0):** while a timer runs the window stays there; closing it minimises it (`MainView.Park`). The
  title is "1:24 · task — person", the big icon is the time, and hovering shows a card with the time and the task
  (`src/TaskbarTime.cs`). With nothing running, closing hides it to the tray.

| File | What it is |
| --- | --- |
| `src/Logic.cs` | The rules, no Windows calls: program names, the minute's state, the idle clock, times, JSON, the queue |
| `src/Activity.cs` | Windows readings: program in front, last input, speaker level, microphone in use |
| `src/Browser.cs` | The website in front: finds and reads the address box of Chrome, Edge and Brave |
| `src/Api.cs`, `src/Store.cs` | The timer API; settings in `%APPDATA%\goodERP Timer\` (token encrypted for this Windows user, DPAPI) |
| `src/TrayApp.cs`, `src/Program.cs` | The tray icon and menu, the minute loop, single instance, crash log (`%APPDATA%\goodERP Timer\error.log`) |
| `src/Ui.cs`, `assets/*.xaml` | The window (WPF, loaded at run time by `XamlReader`, so `csc.exe` is still all the build needs): Connect; Timer (ring, Start work / Break / End day, the running task, Add time), Tasks (drop-downs, today per task), Activity (the day, with delete); the question dialog (break reason, early-finish reason) and Add time. Light/dark with Windows, blue-violet |
| `src/TaskbarTime.cs` | The taskbar icon that says the time, and the hover card |
| `tests/SelfTest.cs` | 136 checks of `Logic.cs`, run by every build |
| `tests/Probe.cs` | A real-PC, real-server check: Windows readings, then pair → start → one minute with programs → stop |
| `tests/Seed.cs` | Screenshot helper: pairs this Windows user's settings with a server and starts a timer; `--clear` undoes all of it |

## Build

```
build.cmd
```

Uses `%WINDIR%\Microsoft.NET\Framework64\v4.0.30319\csc.exe` (C# 5). Runs the self-test, then writes
`dist\goodERP-Timer-<version>.exe`. The exe is not code-signed, so Windows SmartScreen asks once: **More info →
Run anyway**.

Probe against a local server (`start-hq.bat` running), with a code minted for a remote employee:

```
build\probe.exe http://localhost:8000 ABCD2345
```
