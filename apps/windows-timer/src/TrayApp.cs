// TrayApp.cs — goodERP Timer for Windows (December 2026 issue list, phase 4; decision 13-01).
//
// A tray icon with the timer in its tooltip and menu. While the timer runs it reads, once a second,
// which PROGRAM is in front, whether the keyboard or mouse was used, whether sound is playing and
// whether the microphone is in use; each minute becomes one sample (the extension's format plus
// `programs`), queued on disk and sent with `client: desktop`. The server keeps a session running
// through an outage it can prove (TimerService::resumeAfterSilence), and the app says why when it
// stops one. No window titles, no file names, no keystrokes — ever. Screenshots only when an Admin
// turned them on and the person has confirmed the notice: blurred, about three an hour (13-11).

using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Globalization;
using System.Linq;
using System.Threading.Tasks;
using System.Windows.Forms;
using System.Windows.Threading;
using Microsoft.Win32;

namespace GoodErpTimer
{
    internal sealed class TrayApp
    {
        private readonly Store store = new Store();
        private readonly Api api = new Api();
        private readonly SampleQueue queue = new SampleQueue();
        private readonly NotifyIcon tray = new NotifyIcon();
        private readonly ContextMenuStrip menu = new ContextMenuStrip();
        private readonly DispatcherTimer tick = new DispatcherTimer { Interval = TimeSpan.FromSeconds(1) };
        private readonly MainView view = new MainView();
        private bool online = true;
        private DateTime tasksLoadedUtc = DateTime.MinValue;

        private Icon iconIdle;
        private Icon iconRunning;
        private Icon iconPaused;

        // The server's word on the timer, and the local clock's offset from the server's.
        private Dictionary<string, object> state;
        private DateTime serverTimeUtc;
        private double offsetSeconds;
        private DateTime lastSyncUtc = DateTime.MinValue;
        private bool flushing;

        // The minute being measured.
        private DateTime minuteUtc;
        private readonly Dictionary<string, int> programSeconds = new Dictionary<string, int>();
        private readonly Dictionary<string, int> siteSeconds = new Dictionary<string, int>();
        private readonly Browser browser = new Browser();
        private bool hadInput;
        private bool hadMedia;
        private bool hadProgram;
        private bool wasPresent;
        private bool hadMic;
        private bool hadMeeting;
        private bool micInUse;
        private DateTime micCheckedUtc = DateTime.MinValue;

        // The idle clock.
        private bool locked;
        private DateTime lastExemptUtc = DateTime.MinValue;
        private DateTime manualMeetingUntilUtc = DateTime.MinValue;
        private DateTime manualMeetingSinceUtc = DateTime.MinValue;
        // Nobody at the computer since then: the window is asking what to do with the time.
        private DateTime? idleSinceUtc;
        // The server's own pause the window has already come up for, so it does so once.
        private string idlePauseShown;
        private bool answering;

        // Screenshots (decision 13-11).
        private static readonly Random Chance = new Random();
        private readonly ShotClock shots = new ShotClock(Chance.NextDouble);
        private bool shooting;
        private bool noticeAsked;

        private ToolStripMenuItem statusItem;
        private ToolStripMenuItem startItem;
        private ToolStripMenuItem pauseItem;
        private ToolStripMenuItem resumeItem;
        private ToolStripMenuItem stopItem;
        private ToolStripMenuItem meetingItem;
        private ToolStripMenuItem connectItem;
        private ToolStripMenuItem disconnectItem;
        private ToolStripMenuItem autostartItem;

        public TrayApp()
        {
            BuildIcons();
            BuildMenu();

            tray.Icon = iconIdle;
            tray.ContextMenuStrip = menu;
            tray.Text = "goodERP Timer";
            tray.Visible = true;
            tray.MouseClick += delegate(object s, MouseEventArgs e)
            {
                if (e.Button == MouseButtons.Left)
                {
                    OpenWindow(true);
                }
            };

            WireView();

            SystemEvents.SessionSwitch += OnSessionSwitch;
            SystemEvents.PowerModeChanged += OnPowerModeChanged;

            store.LoadQueue(queue);
            tick.Tick += delegate { OnTick(); };
            tick.Start();

            if (store.Paired)
            {
                var sync = Sync();
                TellWebsites();
            }
            else
            {
                OpenWindow(false);
            }
        }

        // ================================================================== the window

        private void WireView()
        {
            view.SetConnectDefaults(store.Server, store.DeviceName);
            view.Connect = Connect;
            view.Start = StartTask;
            view.WantsTasks = delegate { var t = LoadTasks(false); };
            view.WantsDay = delegate(string date) { var t = LoadDay(date); };
            view.DeleteActivity = delegate(string date, string kind, string name) { var t = DeleteActivity(date, kind, name); };
            view.Opened = delegate
            {
                Render();
                if (store.Paired)
                {
                    var t = LoadTasks(false);
                }
            };
            view.TakeBreak = delegate(string reason, string note) { var t = Act("/api/timer/pause", reason, note); };
            view.Resume = delegate { var t = Act("/api/timer/resume"); };
            view.EndDay = delegate { var t = Act("/api/timer/stop"); };
            view.MeetingChanged = delegate(bool on) { SetMeeting(on); };
            view.AddTime = AddTime;
            view.IdleAnswer = delegate(string decision) { var t = AnswerIdle(decision); };
            view.AutostartChanged = delegate(bool on) { Store.StartsWithWindows = on; };
            view.OpenSite = OpenSite;
            view.Disconnect = delegate { var t = Disconnect(); };
            view.Quit = Quit;
        }

        /// <summary>Show the window (a second start of the exe asks for this).</summary>
        public void ShowWindow()
        {
            OpenWindow(false);
        }

        /// <summary>Open (or, from the tray, toggle) the window, with the task list fresh.</summary>
        private void OpenWindow(bool toggle)
        {
            Render();
            if (toggle)
            {
                view.Toggle();
            }
            else
            {
                view.Show();
            }
            if (store.Paired)
            {
                // The Timer tab lists tasks to start (or switch to) whether or not a timer runs.
                var t = LoadTasks(false);
            }
        }

        private void Render()
        {
            view.Render(Model());
        }

        /// <summary>The window, or only its taskbar button while it is not open.</summary>
        private void Refresh()
        {
            if (view.IsOpen)
            {
                Render();
            }
            else
            {
                view.ShowTaskbar(Model());
            }
        }

        private ViewModel Model()
        {
            var running = Running();
            var today = Json.Obj(state, "today");
            return new ViewModel
            {
                Paired = store.Paired,
                User = store.UserName,
                Online = online,
                EntryState = EntryState(),
                TaskId = (long)Json.Num(Json.Obj(running, "task"), "id", 0),
                BreakLabel = Json.Str(Json.Obj(state, "break"), "label"),
                BreakNote = Json.Str(Json.Obj(state, "break"), "note"),
                BreakReasons = Json.List(state, "break_reasons"),
                EarlyFinish = Json.Obj(state, "early_finish"),
                ByTask = Json.List(today, "by_task"),
                Task = Json.Str(Json.Obj(running, "task"), "name"),
                Project = Json.Str(Json.Obj(running, "project"), "name"),
                Elapsed = Elapsed(),
                TodayCounted = Json.Num(today, "counted_seconds", 0),
                TodayTarget = Json.Num(today, "target_seconds", 0),
                IdleSince = idleSinceUtc.HasValue ? idleSinceUtc.Value.ToLocalTime() : (DateTime?)null,
                IdlePaused = IdlePause() != null,
                Meeting = DateTime.UtcNow < manualMeetingUntilUtc,
                MeetingSeconds = (DateTime.UtcNow - manualMeetingSinceUtc).TotalSeconds,
                BreakSeconds = BreakSeconds(),
                Screenshots = Shots() != null,
                TodayBreaks = Json.Num(today, "break_seconds", 0),
                WaitingSeconds = Json.Num(state, "waiting_seconds", 0),
                Autostart = Store.StartsWithWindows,
            };
        }

        /// <summary>How long the break going on now has lasted, by the server's clock.</summary>
        private double BreakSeconds()
        {
            DateTime? since = Times.Parse(Json.Str(Json.Obj(state, "break"), "started_at"));
            return since.HasValue ? Math.Max(0, (DateTime.UtcNow.AddSeconds(offsetSeconds) - since.Value).TotalSeconds) : 0;
        }

        /// <summary>Time worked with the timer off: it waits for the Admin (decision 13-05). Null when sent.</summary>
        private async Task<string> AddTime(DateTime fromLocal, DateTime toLocal, long? taskId, string reason)
        {
            ApiResult res = await api.Send(store.Server, store.Token, "POST", "/api/timer/entries", new Dictionary<string, object>
            {
                { "started_at", Times.Iso(fromLocal.ToUniversalTime()) },
                { "ended_at", Times.Iso(toLocal.ToUniversalTime()) },
                { "task_id", taskId.HasValue ? (object)taskId.Value : null },
                { "reason", reason },
            });
            online = !res.Offline;
            if (res.Status == 401)
            {
                Unpaired();
                return "This computer is no longer connected.";
            }
            if (!res.Ok)
            {
                return res.Offline ? "goodERP could not be reached."
                    : res.Status == 404 ? "goodERP on the server needs its update first."
                    : (Json.Str(res.Data, "message") ?? "The time could not be sent.");
            }
            AdoptState(res.Data);
            return null;
        }

        /// <summary>The Activity tab's day (docs/extension-api.md §11): the person's own. Null is today.</summary>
        private async Task LoadDay(string date)
        {
            ShowDay(date, await api.Send(store.Server, store.Token, "GET", "/api/timer/activity" + (date == null ? "" : "?date=" + Uri.EscapeDataString(date)), null),
                "The day could not be loaded.");
        }

        /// <summary>Delete one program or website from the person's own day (decision 13-13). The answer is the day without it.</summary>
        private async Task DeleteActivity(string date, string kind, string name)
        {
            string asked = view.DayAsked;
            ShowDay(asked, await api.Send(store.Server, store.Token, "POST", "/api/timer/activity/delete", new Dictionary<string, object>
            {
                { "date", date },
                { "kind", kind },
                { "name", name },
            }), "It could not be deleted.");
        }

        private void ShowDay(string asked, ApiResult res, string problem)
        {
            online = !res.Offline;
            if (res.Status == 401)
            {
                Unpaired();
                return;
            }
            if (res.Ok)
            {
                view.SetDay(asked, Json.Obj(res.Data, "activity"));
                return;
            }
            view.DayFailed(res.Offline ? "goodERP could not be reached."
                : res.Status == 404 ? "goodERP on the server needs its update first."
                : problem);
        }

        private async Task LoadTasks(bool force)
        {
            if (!force && (DateTime.UtcNow - tasksLoadedUtc).TotalSeconds < 60)
            {
                return;
            }
            ApiResult res = await api.Send(store.Server, store.Token, "GET", "/api/timer/tasks", null);
            online = !res.Offline;
            if (res.Status == 401)
            {
                Unpaired();
                return;
            }
            if (res.Ok)
            {
                tasksLoadedUtc = DateTime.UtcNow;
                view.SetTasks(Json.List(res.Data, "tasks"), store.LastProject);
            }
        }

        // ================================================================== icons and menu

        private void BuildIcons()
        {
            Bitmap baseImage = null;
            using (var stream = typeof(TrayApp).Assembly.GetManifestResourceStream("GoodErpTimer.tray.png"))
            {
                if (stream != null)
                {
                    baseImage = new Bitmap(stream);
                }
            }

            iconIdle = MakeIcon(baseImage, null);
            iconRunning = MakeIcon(baseImage, Color.FromArgb(34, 197, 94));
            iconPaused = MakeIcon(baseImage, Color.FromArgb(245, 158, 11));
        }

        private static Icon MakeIcon(Bitmap baseImage, Color? dot)
        {
            using (var bitmap = new Bitmap(32, 32))
            {
                using (Graphics g = Graphics.FromImage(bitmap))
                {
                    g.SmoothingMode = SmoothingMode.AntiAlias;
                    g.InterpolationMode = InterpolationMode.HighQualityBicubic;
                    if (baseImage != null)
                    {
                        g.DrawImage(baseImage, 0, 0, 32, 32);
                    }
                    else
                    {
                        g.FillRectangle(Brushes.Black, 0, 0, 32, 32);
                    }
                    if (dot.HasValue)
                    {
                        using (var brush = new SolidBrush(dot.Value))
                        {
                            g.FillEllipse(Brushes.White, 17, 17, 15, 15);
                            g.FillEllipse(brush, 19, 19, 11, 11);
                        }
                    }
                }
                return Icon.FromHandle(bitmap.GetHicon());
            }
        }

        private void BuildMenu()
        {
            statusItem = new ToolStripMenuItem("goodERP Timer") { Enabled = false };
            startItem = new ToolStripMenuItem("Start work", null, delegate { OpenWindow(false); view.AskStartWork(); });
            pauseItem = new ToolStripMenuItem("Take a break…", null, delegate { OpenWindow(false); view.AskBreak(); });
            resumeItem = new ToolStripMenuItem("Back to work", null, delegate { var t = Act("/api/timer/resume"); });
            stopItem = new ToolStripMenuItem("End day", null, delegate { var t = Act("/api/timer/stop"); });
            meetingItem = new ToolStripMenuItem("In a meeting (time counts)", null, delegate { SetMeeting(DateTime.UtcNow >= manualMeetingUntilUtc); });
            var windowItem = new ToolStripMenuItem("Open goodERP Timer", null, delegate { OpenWindow(false); });
            windowItem.Font = new Font(windowItem.Font, FontStyle.Bold);
            var openItem = new ToolStripMenuItem("Open goodERP", null, delegate { OpenSite(); });
            autostartItem = new ToolStripMenuItem("Start with Windows", null, delegate
            {
                Store.StartsWithWindows = !Store.StartsWithWindows;
            });
            connectItem = new ToolStripMenuItem("Connect…", null, delegate { OpenWindow(false); });
            disconnectItem = new ToolStripMenuItem("Disconnect this computer", null, delegate { var t = Disconnect(); });
            var quitItem = new ToolStripMenuItem("Quit", null, delegate { Quit(); });

            menu.Items.AddRange(new ToolStripItem[]
            {
                statusItem, windowItem, new ToolStripSeparator(),
                startItem, pauseItem, resumeItem, stopItem, meetingItem, new ToolStripSeparator(),
                openItem, autostartItem, connectItem, disconnectItem, new ToolStripSeparator(),
                quitItem,
            });
            menu.Opening += delegate { RefreshMenu(); };
        }

        private void RefreshMenu()
        {
            bool paired = store.Paired;
            string entryState = EntryState();
            statusItem.Text = StatusLine(140);
            startItem.Visible = paired && entryState == null;
            pauseItem.Visible = paired && entryState == "running";
            resumeItem.Visible = paired && entryState == "paused";
            stopItem.Visible = paired && entryState != null;
            meetingItem.Visible = paired && entryState == "running";
            meetingItem.Checked = DateTime.UtcNow < manualMeetingUntilUtc;
            autostartItem.Checked = Store.StartsWithWindows;
            connectItem.Visible = !paired;
            disconnectItem.Visible = paired;
        }

        // ================================================================== the timer's state

        private Dictionary<string, object> Running()
        {
            return Json.Obj(state, "running");
        }

        /// <summary>"running", "paused", or null when nothing runs.</summary>
        private string EntryState()
        {
            string s = Json.Str(Running(), "state");
            return s == "running" || s == "paused" ? s : null;
        }

        private double Elapsed()
        {
            var running = Running();
            return Times.Elapsed(Json.Num(running, "elapsed_seconds", 0), EntryState() == "running", serverTimeUtc, DateTime.UtcNow, offsetSeconds);
        }

        private string StatusLine(int max)
        {
            string line;
            if (!store.Paired)
            {
                line = "goodERP Timer — not connected";
            }
            else if (EntryState() == null)
            {
                line = "goodERP Timer — not working";
            }
            else
            {
                // The main timer (decision 13-03): today's total, and what the time goes to now.
                double today = Json.Num(Json.Obj(state, "today"), "counted_seconds", 0) + Elapsed();
                string label = Json.Str(Json.Obj(state, "break"), "label");
                string now = EntryState() == "paused"
                    ? "On a break" + (label == null ? "" : ": " + label)
                    : Json.Str(Json.Obj(Running(), "task"), "name") ?? "General work";
                line = Times.Duration(today) + " today — " + now;
            }
            return line.Length > max ? line.Substring(0, max - 1) + "…" : line;
        }

        private void AdoptState(Dictionary<string, object> data)
        {
            if (data == null || !data.ContainsKey("server_time"))
            {
                return;
            }

            Dictionary<string, object> before = state;
            state = data;

            DateTime? server = Times.Parse(data["server_time"]);
            if (server.HasValue)
            {
                serverTimeUtc = server.Value;
                offsetSeconds = (serverTimeUtc - DateTime.UtcNow).TotalSeconds;
            }
            lastSyncUtc = DateTime.UtcNow;

            // A stop the SERVER made (the computer slept, or nothing reached it): say so.
            var stop = Json.Obj(data, "last_stop");
            var wasRunning = Json.Obj(before, "running");
            if (stop != null && Json.Bool(stop, "by_server") && EntryState() == null
                && Json.Str(wasRunning, "state") == "running"
                && Json.Num(stop, "entry_id", -1) == Json.Num(wasRunning, "id", -2))
            {
                DateTime? at = Times.Parse(Json.Str(stop, "ended_at"));
                string time = at.HasValue ? at.Value.ToLocalTime().ToString("h:mm tt", CultureInfo.CurrentCulture) : "";
                Balloon("Your goodERP timer stopped", (Json.Str(stop, "task") ?? "Your timer") + " stopped at " + time
                    + ": goodERP heard nothing from this computer for a while (it slept, went offline, or the app was closed). Start it again when you are back.");
            }

            FollowIdle(before);

            UpdateTray();
        }

        private void UpdateTray()
        {
            Refresh();
            string s = EntryState();
            tray.Icon = s == "running" ? iconRunning : s == "paused" ? iconPaused : iconIdle;
            tray.Text = StatusLine(63);
        }

        private async Task Sync()
        {
            if (!store.Paired)
            {
                return;
            }
            ApiResult res = await api.Send(store.Server, store.Token, "GET", "/api/timer/state", null);
            online = !res.Offline;
            if (res.Status == 401)
            {
                Unpaired();
                return;
            }
            if (res.Ok)
            {
                AdoptState(res.Data);
            }
        }

        // ================================================================== once a second

        private void OnTick()
        {
            DateTime now = DateTime.UtcNow;
            if (!store.Paired)
            {
                return;
            }

            if (EntryState() == "running")
            {
                Measure(now);
            }
            else
            {
                minuteUtc = DateTime.MinValue;
                ResetMinute();
                // Nothing running here: ask once a minute, so a timer started on the website or in
                // the extension shows up.
                if ((now - lastSyncUtc).TotalSeconds >= 60)
                {
                    lastSyncUtc = now;
                    var t = Sync();
                }
            }

            FollowScreenshots(now);

            if (now.Second % 5 == 0 || EntryState() != null)
            {
                tray.Text = StatusLine(63);
            }

            Refresh();
        }

        private void Measure(DateTime now)
        {
            DateTime minute = Times.MinuteStart(now);
            if (minute != minuteUtc)
            {
                if (minuteUtc != DateTime.MinValue && minute > minuteUtc)
                {
                    FinishMinute(minuteUtc);
                }
                minuteUtc = minute;
                ResetMinute();
            }

            double sinceInput = Activity.SecondsSinceInput();
            DateTime lastInputUtc = now.AddSeconds(-sinceInput);
            if (!locked && lastInputUtc >= minuteUtc)
            {
                hadInput = true;
            }

            if ((now - micCheckedUtc).TotalSeconds >= 5)
            {
                micCheckedUtc = now;
                micInUse = Activity.MicrophoneInUse();
            }
            bool meeting = now < manualMeetingUntilUtc;
            bool media = !locked && (Activity.AudioPlaying() || Activity.ScreenKeptOn());
            // Measured only while nobody types: that is the only time it decides anything.
            bool program = false;
            if (sinceInput >= 60 && !locked)
            {
                program = Activity.ProgramWorking();
            }
            else
            {
                Activity.ForgetWorkload();
            }
            hadMedia |= media;
            hadMic |= micInUse;
            hadMeeting |= meeting;
            hadProgram |= program;
            if (media || micInUse || meeting || program)
            {
                lastExemptUtc = now;
            }

            // Idle begins after five minutes of nothing: no keyboard or mouse, no sound or video, no
            // microphone, no meeting, no program at work. Up to then the time is work.
            DateTime quietSince = IdleClock.IdleSince(lastInputUtc, lastExemptUtc);
            DateTime idleBegins = IdleClock.Begins(quietSince, (int)Json.Num(Json.Obj(state, "activity"), "idle_prompt_seconds", 300));
            bool present = now < idleBegins;
            wasPresent |= present;

            // A second of the program in front, while the time is work.
            if (!locked && present)
            {
                string name = Activity.ForegroundProgram();
                if (name.Length > 0)
                {
                    int s;
                    programSeconds.TryGetValue(name, out s);
                    programSeconds[name] = s + 1;
                }
                browser.Count(name, siteSeconds);
            }

            if (idleSinceUtc == null && IdleClock.PromptDue(now, idleBegins, locked))
            {
                idleSinceUtc = idleBegins;
                Render();
                view.ShowIdle();
            }
        }

        private void ResetMinute()
        {
            programSeconds.Clear();
            siteSeconds.Clear();
            hadInput = false;
            hadMedia = false;
            hadProgram = false;
            wasPresent = false;
            hadMic = false;
            hadMeeting = false;
        }

        private void FinishMinute(DateTime minute)
        {
            var running = Running();
            long entryId = (long)Json.Num(running, "id", 0);
            if (entryId <= 0)
            {
                return;
            }

            string minuteState = Classifier.State(hadInput, hadMic, hadMeeting, hadMedia, hadProgram, wasPresent);
            var programs = Classifier.Programs(minuteState, programSeconds)
                .Select(p => (object)new Dictionary<string, object> { { "name", p.Key }, { "seconds", p.Value } })
                .ToArray();
            var sites = Classifier.Programs(minuteState, siteSeconds).Select(p => (object)Websites.Row(p.Key, p.Value)).ToArray();

            queue.Add(entryId, new Dictionary<string, object>
            {
                { "minute", Times.Iso(minute) },
                { "state", minuteState },
                { "call_source", Classifier.CallSource(minuteState, hadMeeting) },
                { "sites", sites },
                { "programs", programs },
            });
            store.SaveQueue(queue);

            var t = Flush();
        }

        // ================================================================== sending

        private async Task Flush()
        {
            if (flushing || !store.Paired)
            {
                return;
            }
            flushing = true;
            try
            {
                foreach (string entryId in queue.Entries())
                {
                    for (int round = 0; round < 12; round++)
                    {
                        List<Dictionary<string, object>> batch = queue.Batch(entryId);
                        if (batch.Count == 0)
                        {
                            break;
                        }

                        var running = Running();
                        string uuid = Json.Str(running, "id") == entryId ? Json.Str(running, "client_uuid") : null;

                        ApiResult res = await api.Send(store.Server, store.Token, "POST", "/api/timer/heartbeat", new Dictionary<string, object>
                        {
                            { "time_entry_id", long.Parse(entryId, CultureInfo.InvariantCulture) },
                            { "client_uuid", string.IsNullOrEmpty(uuid) ? Guid.NewGuid().ToString() : uuid },
                            { "client", "desktop" },
                            { "samples", batch.ToArray() },
                        });

                        online = !res.Offline;
                        if (res.Ok)
                        {
                            queue.Sent(entryId, batch.Count);
                            AdoptState(res.Data);
                            if (EntryState() == null)
                            {
                                queue.Drop(entryId);
                                break;
                            }
                            continue;
                        }
                        if (res.Status == 409)
                        {
                            queue.Drop(entryId);
                            AdoptState(Json.Obj(res.Data, "state"));
                            break;
                        }
                        if (res.Status == 422)
                        {
                            queue.Sent(entryId, batch.Count);
                            continue;
                        }
                        if (res.Status == 404)
                        {
                            queue.Drop(entryId);
                            break;
                        }
                        if (res.Status == 401)
                        {
                            Unpaired();
                            return;
                        }
                        // Offline, rate-limited or a server error: keep everything, the next minute retries.
                        return;
                    }
                }
            }
            finally
            {
                store.SaveQueue(queue);
                flushing = false;
            }
        }

        // ================================================================== actions

        /// <summary>
        /// Start work (no task: general work) or switch the main timer to a task (decision 13-03).
        /// When the last working day ended early the server asks why first (422
        /// early_reason_required): the window asks the person, and the start is sent again with it.
        /// </summary>
        private async Task<string> StartTask(long? taskId, string project)
        {
            string earlyReason = null;
            ApiResult started;
            while (true)
            {
                var body = new Dictionary<string, object>
                {
                    { "task_id", taskId.HasValue ? (object)taskId.Value : null },
                    { "client_uuid", Guid.NewGuid().ToString() },
                };
                if (earlyReason != null)
                {
                    body["early_reason"] = earlyReason;
                }
                started = await api.Send(store.Server, store.Token, "POST", "/api/timer/start", body);
                if (started.Status == 422 && Json.Str(started.Data, "error") == "early_reason_required")
                {
                    AdoptState(Json.Obj(started.Data, "state"));
                    earlyReason = await view.AskEarlyReason(Json.Obj(started.Data, "early_finish"));
                    if (earlyReason == null)
                    {
                        return "Work was not started. Write why your last day ended early to start.";
                    }
                    continue;
                }
                break;
            }
            online = !started.Offline;
            if (started.Status == 401)
            {
                Unpaired();
                return "This computer is no longer connected.";
            }
            if (!started.Ok)
            {
                return started.Offline ? "goodERP could not be reached." : (Json.Str(started.Data, "message") ?? "The timer could not start.");
            }
            if (taskId.HasValue)
            {
                store.LastProject = project;
                store.Save();
            }
            lastExemptUtc = DateTime.UtcNow;
            noticeAsked = noticeAsked && EntryState() != null; // a new working day asks again
            AdoptState(started.Data);
            return null;
        }

        private async Task Act(string path, string reason = null, string note = null)
        {
            long entryId = (long)Json.Num(Running(), "id", 0);
            if (entryId <= 0)
            {
                return;
            }
            if (path == "/api/timer/stop" || path == "/api/timer/pause")
            {
                manualMeetingUntilUtc = DateTime.MinValue; // a meeting ends with the day, or with a break
                await Flush();
            }
            var body = new Dictionary<string, object> { { "time_entry_id", entryId } };
            if (reason != null)
            {
                // A break, with why (decision 13-03).
                body["reason"] = reason;
                if (!string.IsNullOrEmpty(note))
                {
                    body["note"] = note;
                }
            }
            ApiResult res = await api.Send(store.Server, store.Token, "POST", path, body);
            online = !res.Offline;
            if (res.Status == 401)
            {
                Unpaired();
                return;
            }
            lastExemptUtc = DateTime.UtcNow;
            AdoptState(res.Ok ? res.Data : Json.Obj(res.Data, "state"));
            if (res.Offline)
            {
                Balloon("goodERP Timer", "goodERP could not be reached. Try again in a moment.");
            }
        }

        private void SetMeeting(bool on)
        {
            manualMeetingSinceUtc = DateTime.UtcNow;
            manualMeetingUntilUtc = on ? DateTime.UtcNow.AddMinutes(60) : DateTime.MinValue;
            lastExemptUtc = DateTime.UtcNow;
            Render();
        }

        private void OpenSite()
        {
            try
            {
                Process.Start(new ProcessStartInfo(store.Server) { UseShellExecute = true });
            }
            catch (Exception)
            {
                Balloon("goodERP Timer", store.Server);
            }
        }

        // ================================================================== the idle question

        /// <summary>The server's own idle pause, waiting for an answer — or null.</summary>
        private Dictionary<string, object> IdlePause()
        {
            var pending = Json.Obj(Json.Obj(state, "activity"), "pending_idle");
            return EntryState() == "paused" && pending != null && Json.Str(pending, "auto_paused_at") != null ? pending : null;
        }

        /// <summary>
        /// After every answer from the server: it may have paused the timer while nobody was here (the
        /// window comes up, or its choices become Back to work / End day), or the timer may have been
        /// resumed or ended on the website, and then there is nothing left to ask.
        /// </summary>
        private void FollowIdle(Dictionary<string, object> before)
        {
            var pause = IdlePause();
            if (pause != null)
            {
                string from = Json.Str(pause, "idle_from");
                bool open = idleSinceUtc.HasValue;
                if (!open && (locked || idlePauseShown == from))
                {
                    return;
                }
                idlePauseShown = from;
                if (!open)
                {
                    idleSinceUtc = Times.Parse(from) ?? DateTime.UtcNow;
                    Render();
                    view.ShowIdle();
                }
                return;
            }

            var was = Json.Obj(before, "running");
            bool moved = EntryState() != "running" || Json.Num(was, "id", -1) != Json.Num(Running(), "id", -2) || Json.Str(was, "state") != "running";
            if (idleSinceUtc.HasValue && moved)
            {
                CloseIdle();
            }
        }

        private void CloseIdle()
        {
            idleSinceUtc = null;
            // Answered or closed, the idle clock starts again from now.
            lastExemptUtc = DateTime.UtcNow;
            view.EndIdle();
            Render();
        }

        private async Task AnswerIdle(string decision)
        {
            if (!idleSinceUtc.HasValue || answering)
            {
                return;
            }
            // The server pauses an idle timer by itself, and this app hears of it up to a minute later.
            // Ask first: "Keep time" on a timer already paused would keep nothing. When it is paused,
            // the window stays, with Back to work / End day.
            if (decision != null && IdlePause() == null)
            {
                answering = true;
                await Sync();
                answering = false;
                if (!idleSinceUtc.HasValue || (IdlePause() != null && decision != "stop"))
                {
                    Render();
                    return;
                }
            }
            DateTime since = idleSinceUtc.Value;
            bool paused = IdlePause() != null;
            long entryId = (long)Json.Num(Running(), "id", 0);
            CloseIdle();
            if (decision == null || entryId <= 0)
            {
                return;
            }
            if (paused || decision == "resume")
            {
                await Act(decision == "stop" ? "/api/timer/stop" : "/api/timer/resume");
                return;
            }
            ApiResult res = await api.Send(store.Server, store.Token, "POST", "/api/timer/idle-decision", new Dictionary<string, object>
            {
                { "time_entry_id", entryId },
                { "idle_from", Times.Iso(since) },
                { "idle_to", Times.Iso(DateTime.UtcNow) },
                { "decision", decision },
            });
            online = !res.Offline;
            AdoptState(res.Ok ? res.Data : Json.Obj(res.Data, "state"));
            Render();
        }

        // ================================================================== screenshots

        private Dictionary<string, object> Shots()
        {
            var settings = Json.Obj(state, "screenshots");
            return settings != null && Json.Bool(settings, "enabled") ? settings : null;
        }

        /// <summary>The timer runs and somebody is working: not on a break, not locked, not asked about idle time.</summary>
        private bool MayShoot()
        {
            return Shots() != null && Json.Bool(Shots(), "notice_seen") && EntryState() == "running" && !locked && idleSinceUtc == null;
        }

        private void FollowScreenshots(DateTime now)
        {
            if (Shots() == null)
            {
                return;
            }
            if (!Json.Bool(Shots(), "notice_seen"))
            {
                if (!noticeAsked && EntryState() == "running" && !locked && idleSinceUtc == null && !view.Asking)
                {
                    noticeAsked = true; // once per working day, or per start of the app
                    var t = TellAboutScreenshots();
                }
                return;
            }
            int minutes = (int)Json.Num(Shots(), "slot_minutes", 20);
            if (!shooting && shots.Due(now, minutes, MayShoot()))
            {
                var t = TakeScreenshot(minutes);
            }
        }

        /// <summary>The person is told before the first one. Until they confirm, the server keeps none from here.</summary>
        private async Task TellAboutScreenshots()
        {
            OpenWindow(false);
            if (!view.ConfirmScreenshots())
            {
                return;
            }
            ApiResult res = await api.Send(store.Server, store.Token, "POST", "/api/timer/screenshots/notice", null);
            online = !res.Offline;
            if (res.Ok)
            {
                AdoptState(res.Data);
            }
            else
            {
                noticeAsked = !res.Offline;
            }
        }

        private async Task TakeScreenshot(int minutes)
        {
            shooting = true;
            try
            {
                // The timer may have been paused or ended on the website within the last minute: ask first.
                await Sync();
                if (!online || !MayShoot())
                {
                    shots.Missed(DateTime.UtcNow, minutes);
                    return;
                }
                long entryId = (long)Json.Num(Running(), "id", 0);
                byte[] picture = await Task.Run(() => Screenshot.Take());
                if (picture == null)
                {
                    shots.Missed(DateTime.UtcNow, minutes);
                    return;
                }
                view.Notice("Screenshot taken");
                ApiResult res = await api.SendScreenshot(store.Server, store.Token, entryId, picture);
                online = !res.Offline;
                if (res.Status == 401)
                {
                    Unpaired();
                    return;
                }
                if (res.Offline || res.Status >= 500 || res.Status == 429)
                {
                    shots.Missed(DateTime.UtcNow, minutes);
                    return;
                }
                shots.Taken();
                if (res.Status == 409)
                {
                    AdoptState(Json.Obj(res.Data, "state"));
                }
            }
            finally
            {
                shooting = false;
            }
        }

        // ================================================================== pairing

        private async Task<string> Connect(string server, string code, string deviceName)
        {
            server = (server ?? "").Trim().TrimEnd('/');
            bool local = server.StartsWith("http://localhost", StringComparison.OrdinalIgnoreCase) || server.StartsWith("http://127.0.0.1", StringComparison.Ordinal);
            if (!server.StartsWith("https://", StringComparison.OrdinalIgnoreCase) && !local)
            {
                return "The server address must start with https://";
            }

            ApiResult res = await api.Send(server, null, "POST", "/api/extension/exchange", new Dictionary<string, object>
            {
                { "code", code },
                { "device_name", string.IsNullOrEmpty(deviceName) ? "Windows on " + Environment.MachineName : deviceName },
                { "install_uuid", store.InstallUuid },
                { "client", "desktop" },
            });

            if (res.Offline)
            {
                return "goodERP could not be reached. Check the server address and your internet connection.";
            }
            if (res.Status == 422)
            {
                return "That code is wrong or has expired. Get a new one from your Profile in goodERP.";
            }
            if (res.Status == 403)
            {
                return "The timer app is for remote employees. Ask your administrator.";
            }
            if (res.Status == 429)
            {
                return "Too many tries. Wait a minute and try again.";
            }
            string token = Json.Str(res.Data, "token");
            if (!res.Ok || string.IsNullOrEmpty(token))
            {
                return "Connecting failed (" + res.Status + ").";
            }

            store.Server = server;
            store.DeviceName = deviceName;
            store.Token = token;
            store.UserName = Json.Str(Json.Obj(res.Data, "user"), "name");
            store.Save();
            Store.StartsWithWindows = true;
            AdoptState(Json.Obj(res.Data, "state"));
            store.ToldWebsites = true;
            store.Save();
            Balloon("goodERP Timer is connected", "Start a timer here, on the goodERP website or in the extension — it is the same timer. While it runs it records the program and the website name in front.");
            var t = LoadTasks(true);
            Render();
            return null;
        }

        private async Task Disconnect()
        {
            await api.Send(store.Server, store.Token, "POST", "/api/extension/disconnect", null);
            Unpaired();
        }

        private void Unpaired()
        {
            store.Token = null;
            store.Save();
            queue.Clear();
            store.SaveQueue(queue);
            state = null;
            idleSinceUtc = null;
            UpdateTray();
            Render();
            view.Show();
            Balloon("goodERP Timer is disconnected", "Connect again with a new code from your Profile in goodERP.");
        }

        // ================================================================== Windows events

        private void OnSessionSwitch(object sender, SessionSwitchEventArgs e)
        {
            if (e.Reason == SessionSwitchReason.SessionLock)
            {
                locked = true;
            }
            else if (e.Reason == SessionSwitchReason.SessionUnlock)
            {
                locked = false;
                var t = Sync();
            }
        }

        private void OnPowerModeChanged(object sender, PowerModeChangedEventArgs e)
        {
            if (e.Mode == PowerModes.Resume)
            {
                var t = ResumeAfterSleep();
            }
        }

        private async Task ResumeAfterSleep()
        {
            await Flush();
            await Sync();
        }

        /// <summary>Somebody who already used the app is told once that it now records website names too (decision 13-17).</summary>
        private void TellWebsites()
        {
            if (!store.ToldWebsites)
            {
                store.ToldWebsites = true;
                store.Save();
                Balloon("New in goodERP Timer " + Api.Version, "While your timer runs, it also records the website name in Chrome, Edge and Brave (for example docs.google.com). Never the page address.");
            }
        }

        private void Balloon(string title, string text)
        {
            tray.BalloonTipTitle = title;
            tray.BalloonTipText = text;
            tray.BalloonTipIcon = ToolTipIcon.Info;
            tray.ShowBalloonTip(8000);
        }

        private void Quit()
        {
            tick.Stop();
            store.SaveQueue(queue);
            SystemEvents.SessionSwitch -= OnSessionSwitch;
            SystemEvents.PowerModeChanged -= OnPowerModeChanged;
            tray.Visible = false;
            tray.Dispose();
            System.Windows.Application.Current.Shutdown();
        }
    }
}
