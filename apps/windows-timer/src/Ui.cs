// Ui.cs — the modern window (WPF, December 2026; second pass after the owner's reference design:
// a round timer ring, Timer / Tasks / Activity tabs, tasks as coloured pills).
// The layouts are XAML files embedded in the exe (assets\*.xaml) and loaded at run time with
// XamlReader, so the build needs only csc.exe: no XAML compiler, no SDK. Colours follow Windows'
// light/dark app setting.

using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Threading.Tasks;
using System.Windows;
using System.Windows.Controls;
using System.Windows.Controls.Primitives;
using System.Windows.Interop;
using System.Windows.Markup;
using System.Windows.Media;
using System.Windows.Media.Imaging;
using System.Windows.Shapes;
using Path = System.Windows.Shapes.Path;
using Microsoft.Win32;

namespace GoodErpTimer
{
    internal static class Theme
    {
        public static bool Dark;

        // One colour per project (Look.Colours of them): deep → soft is a task pill's gradient, white
        // text on it.
        private static readonly string[] DeepHex = { "#6D28D9", "#4338CA", "#C2410C", "#BE185D", "#0F766E", "#0369A1" };
        private static readonly string[] SoftHex = { "#9061F9", "#6E72F2", "#DD5A17", "#DB2777", "#0E8C80", "#0284C7" };

        public static void Apply(Application app)
        {
            Dark = WindowsUsesDarkApps();
            var r = app.Resources;
            r["Bg"] = Brush(Dark ? "#0D1020" : "#F2F5FE");
            r["Card"] = Brush(Dark ? "#161A2E" : "#FFFFFF");
            r["Card2"] = Brush(Dark ? "#1F2442" : "#EEF1FC");
            r["Line"] = Brush(Dark ? "#2A3052" : "#E2E7F6");
            r["Text"] = Brush(Dark ? "#EDEFFA" : "#1D2033");
            r["Muted"] = Brush(Dark ? "#9AA2C6" : "#646C86");
            r["Primary"] = Brush(Dark ? "#7C90FF" : "#4F6BF5");
            r["PrimarySoft"] = Brush(Dark ? "#232B55" : "#E7EBFE");
            r["RingTrack"] = Brush(Dark ? "#262C4C" : "#E6EAFB");
            r["RingInner"] = Brush(Dark ? "#1A1F38" : "#F6F8FF");
            r["Focus"] = Brush(Dark ? "#C3CDFF" : "#1E3BC4");
            r["Danger"] = Brush(Dark ? "#F87171" : "#C62828");
            r["Success"] = Brush(Dark ? "#4ADE80" : "#15803D");
            r["SuccessSoft"] = Brush(Dark ? "#12301E" : "#DCFCE7");
            r["Warn"] = Brush(Dark ? "#FBBF24" : "#B45309");
            r["WarnSoft"] = Brush(Dark ? "#33270F" : "#FEF3C7");
            r["PrimaryGradient"] = Gradient(Dark ? "#6F86FF" : "#4F6BF5", Dark ? "#9B7BFF" : "#7B5CF5", new Point(0, 0.5), new Point(1, 0.5));
            r["RingGradient"] = Gradient(Dark ? "#7C90FF" : "#5B5BF0", Dark ? "#4FB2FF" : "#3A9CF5", new Point(0, 0), new Point(1, 1));

            using (Stream stream = typeof(Theme).Assembly.GetManifestResourceStream("GoodErpTimer.Styles.xaml"))
            {
                r.MergedDictionaries.Add((ResourceDictionary)XamlReader.Load(stream));
            }
        }

        public static SolidColorBrush Brush(string hex)
        {
            var brush = new SolidColorBrush((Color)ColorConverter.ConvertFromString(hex));
            brush.Freeze();
            return brush;
        }

        private static LinearGradientBrush Gradient(string from, string to, Point start, Point end)
        {
            var brush = new LinearGradientBrush((Color)ColorConverter.ConvertFromString(from), (Color)ColorConverter.ConvertFromString(to), start, end);
            brush.Freeze();
            return brush;
        }

        public static Brush Get(string key)
        {
            return (Brush)Application.Current.Resources[key];
        }

        public static Brush Pill(int index)
        {
            int i = ((index % Look.Colours) + Look.Colours) % Look.Colours;
            return Gradient(DeepHex[i], SoftHex[i], new Point(0, 0.5), new Point(1, 0.5));
        }

        private static bool WindowsUsesDarkApps()
        {
            try
            {
                using (RegistryKey key = Registry.CurrentUser.OpenSubKey(@"Software\Microsoft\Windows\CurrentVersion\Themes\Personalize"))
                {
                    object value = key == null ? null : key.GetValue("AppsUseLightTheme");
                    return value is int && (int)value == 0;
                }
            }
            catch (Exception)
            {
                return false;
            }
        }

        [DllImport("dwmapi.dll")]
        private static extern int DwmSetWindowAttribute(IntPtr hwnd, int attribute, ref int value, int size);

        /// <summary>A dark title bar on a dark window (Windows 10 20H1+ and 11).</summary>
        public static void TitleBar(Window window)
        {
            window.SourceInitialized += delegate
            {
                int on = Dark ? 1 : 0;
                IntPtr hwnd = new WindowInteropHelper(window).Handle;
                DwmSetWindowAttribute(hwnd, 20, ref on, 4);
            };
        }

        public static Window Load(string name)
        {
            using (Stream stream = typeof(Theme).Assembly.GetManifestResourceStream("GoodErpTimer." + name))
            {
                var window = (Window)XamlReader.Load(stream);
                TitleBar(window);
                window.Icon = Logo();
                return window;
            }
        }

        private static BitmapImage logo;

        public static BitmapImage Logo()
        {
            if (logo == null)
            {
                logo = new BitmapImage();
                logo.BeginInit();
                logo.StreamSource = typeof(Theme).Assembly.GetManifestResourceStream("GoodErpTimer.logo.png");
                logo.CacheOption = BitmapCacheOption.OnLoad;
                logo.EndInit();
                logo.Freeze();
            }
            return logo;
        }
    }

    /// <summary>What the main window shows, given by TrayApp once a second while it is open.</summary>
    internal sealed class ViewModel
    {
        public bool Paired;
        public string User;
        public bool Online = true;
        public string EntryState;      // "running", "paused" or null
        public long TaskId;
        public string Task;
        public string Project;
        public double Elapsed;
        public double TodayCounted;
        public double TodayTarget;
        public DateTime? IdleSince;    // nobody at the computer since (local time): the window asks what to do
        public bool IdlePaused;        // … and the server has paused the timer meanwhile
        public bool Meeting;           // the time goes on counting
        public double MeetingSeconds;
        public double BreakSeconds;    // the break going on now
        public bool Screenshots;       // an Admin turned them on (decision 13-11)
        public double TodayBreaks;     // today's finished ones
        public double WaitingSeconds;  // added time an Admin has not decided
        public bool Autostart;
        // The main timer (decision 13-03).
        public string BreakLabel;
        public string BreakNote;
        public List<Dictionary<string, object>> BreakReasons = new List<Dictionary<string, object>>();
        public Dictionary<string, object> EarlyFinish;
        public List<Dictionary<string, object>> ByTask = new List<Dictionary<string, object>>();
    }

    /// <summary>The main window: Connect, and once connected the Timer, Tasks and Activity tabs.</summary>
    internal sealed class MainView
    {
        public const string NoProject = "No project";
        private const string GeneralWork = "General work"; // time with no task has no project
        private const double RingSize = 236;
        private const int RowsPerPage = 8;
        private const double RingStroke = 16;

        public Func<string, string, string, Task<string>> Connect;
        /// <summary>Start work (null: general work) or switch the main timer to a task.</summary>
        public Func<long?, string, Task<string>> Start;
        public Action WantsTasks;
        /// <summary>The day to show, "yyyy-MM-dd"; null is today by the server's calendar.</summary>
        public Action<string> WantsDay;
        /// <summary>The day, "program" or "site", and its name.</summary>
        public Action<string, string, string> DeleteActivity;
        /// <summary>The window came back from the taskbar.</summary>
        public Action Opened;
        public Action<string, string> TakeBreak;
        public Action Resume;
        public Action EndDay;
        /// <summary>keep, discard, meeting, stop — resume once the server has paused — or null: closed unanswered.</summary>
        public Action<string> IdleAnswer;
        public Action<bool> MeetingChanged;
        /// <summary>From, to (local), the task or null, why → the problem, or null when it was sent.</summary>
        public Func<DateTime, DateTime, long?, string, Task<string>> AddTime;
        public Action<bool> AutostartChanged;
        public Action OpenSite;
        public Action Disconnect;
        public Action Quit;

        private readonly Window window;
        private readonly ProjectColours colours = new ProjectColours();
        private bool positioned;
        private bool idle;
        private bool idlePaused;
        private bool idleWasHidden;
        private Point idleCameFrom;
        private bool meeting;
        private bool starting;
        private bool paired;
        private bool autostart;
        private bool screenshots;
        private string entryState;
        private string page = "timer";
        // The Activity tab: the day asked for (null: today), its answer, and which rows are shown.
        private string dayAsked;
        private DateTime dayAskedAt;
        private Dictionary<string, object> day;
        private string activityKind = "program";
        private int activityPage;
        // A timer runs or is on a break: the window belongs on the taskbar.
        private bool onTaskbar;
        private readonly TaskbarTime taskbarTime = new TaskbarTime();
        private int tasksVersion;
        private long runningTaskId;
        private string runningTask;
        private string runningProject;
        private string quickKey;
        private string listKey;
        private string ringKey;
        private List<Dictionary<string, object>> breakReasons = new List<Dictionary<string, object>>();
        private Dictionary<long, double> taskSeconds = new Dictionary<long, double>();
        private double todayDone;
        private Window asking;
        private List<Dictionary<string, object>> tasks = new List<Dictionary<string, object>>();

        private T El<T>(string name) where T : class
        {
            return window.FindName(name) as T;
        }

        public MainView()
        {
            window = Theme.Load("MainWindow.xaml");
            window.Height = Math.Min(window.Height, SystemParameters.WorkArea.Height - 24);
            El<TextBlock>("VersionText").Text = "v" + Api.Version;

            window.StateChanged += delegate
            {
                if (IsOpen)
                {
                    Position();
                    if (Opened != null) Opened();
                }
            };
            window.Closing += delegate(object s, System.ComponentModel.CancelEventArgs e)
            {
                e.Cancel = true;
                // Not inside Closing: WPF refuses to minimise or show a window there, and closes it for good.
                window.Dispatcher.BeginInvoke(new Action(delegate
                {
                    Park();
                    if (idle && IdleAnswer != null) IdleAnswer(null);
                }));
            };

            El<Button>("ConnectButton").Click += async delegate
            {
                var error = El<TextBlock>("ConnectError");
                string code = El<TextBox>("CodeBox").Text.Trim();
                if (code.Length != 8)
                {
                    ShowError(error, "The code has 8 characters.");
                    return;
                }
                var button = El<Button>("ConnectButton");
                button.IsEnabled = false;
                button.Content = "Connecting…";
                string problem = Connect == null ? "Not ready." : await Connect(El<TextBox>("ServerBox").Text.Trim(), code, El<TextBox>("DeviceBox").Text.Trim());
                button.IsEnabled = true;
                button.Content = "Connect";
                if (problem != null)
                {
                    ShowError(error, problem);
                }
                else
                {
                    error.Visibility = Visibility.Collapsed;
                    El<TextBox>("CodeBox").Text = "";
                }
            };

            El<RadioButton>("TabTimer").Checked += delegate { SetPage("timer"); };
            El<RadioButton>("TabTasks").Checked += delegate { SetPage("tasks"); };
            El<RadioButton>("TabActivity").Checked += delegate { SetPage("activity"); };
            El<RadioButton>("ShowPrograms").Checked += delegate { ShowActivity("program"); };
            El<RadioButton>("ShowSites").Checked += delegate { ShowActivity("site"); };
            El<Button>("AddTimeButton").Click += delegate { AskAddTime(); };
            El<ComboBox>("ProjectBox").SelectionChanged += delegate { FillTaskBox(); };
            El<ComboBox>("TaskBox").SelectionChanged += delegate { El<TextBlock>("TaskError").Visibility = Visibility.Collapsed; };
            El<Button>("StartTaskButton").Click += async delegate
            {
                var item = El<ComboBox>("TaskBox").SelectedItem as ComboBoxItem;
                if (item == null)
                {
                    ShowError(El<TextBlock>("TaskError"), tasks.Count == 0 ? "There are no open tasks to time." : "Choose a task.");
                    return;
                }
                var task = (Dictionary<string, object>)item.Tag;
                await StartTask((long)Json.Num(task, "id", 0), Json.Str(task, "project"));
            };

            El<Button>("PrevDay").Click += delegate { AskDay(Json.Str(Json.Obj(day, "date"), "previous")); };
            El<Button>("NextDay").Click += delegate
            {
                var date = Json.Obj(day, "date");
                string next = Json.Str(date, "next");
                AskDay(next == Json.Str(date, "today") ? null : next);
            };
            El<Button>("PagerBack").Click += delegate { activityPage--; DrawRows(); };
            El<Button>("PagerOn").Click += delegate { activityPage++; DrawRows(); };

            El<Button>("PauseButton").Click += delegate
            {
                if (entryState == "paused")
                {
                    if (Resume != null) Resume();
                }
                else if (meeting)
                {
                    if (MeetingChanged != null) MeetingChanged(false);
                }
                else
                {
                    AskBreak();
                }
            };
            El<Button>("StopButton").Click += delegate
            {
                var answer = MessageBox.Show(window, "End your working day now? Today's time so far is " + Hm(todayDone) + ".",
                    "goodERP Timer", MessageBoxButton.OKCancel, MessageBoxImage.Question);
                if (answer == MessageBoxResult.OK && EndDay != null) EndDay();
            };
            El<Button>("StartWorkButton").Click += delegate { AskStartWork(); };
            El<Button>("IdleKeep").Click += delegate { AnswerIdle(idlePaused ? "resume" : "keep"); };
            El<Button>("IdleDiscard").Click += delegate { AnswerIdle("discard"); };
            El<Button>("IdleMeeting").Click += delegate { AnswerIdle("meeting"); };
            El<Button>("IdleStop").Click += delegate { AnswerIdle("stop"); };

            El<Button>("MoreButton").Click += delegate { OpenMenu(); };

            window.SizeChanged += delegate { Position(); };
        }

        private static void ShowError(TextBlock block, string text)
        {
            block.Text = text;
            block.Visibility = Visibility.Visible;
        }

        // ================================================================== window

        /// <summary>On the screen: not in the tray, and not only on the taskbar.</summary>
        public bool IsOpen
        {
            get { return window.IsVisible && window.WindowState != WindowState.Minimized; }
        }

        /// <summary>
        /// Off the screen. While a timer runs the window stays on the taskbar, with the time on its
        /// icon and the task in its title (decision 13-13); otherwise only the tray icon is left.
        /// </summary>
        private void Park()
        {
            if (!onTaskbar)
            {
                window.Hide();
                return;
            }
            FirstPlace();
            window.ShowActivated = false;
            window.WindowState = WindowState.Minimized;
            window.Show();
            window.ShowActivated = true;
        }

        /// <summary>The taskbar's part, once a second whether the window is open or not.</summary>
        public void ShowTaskbar(ViewModel m)
        {
            bool on = m.Paired && m.EntryState != null;
            bool paused = m.EntryState == "paused";
            string user = (m.User ?? "Connected") + (m.Online ? "" : " (offline)");
            string time = Hm(Done(m));
            string now = m.IdleSince.HasValue ? "Idle" : paused ? "On a break" + (m.BreakLabel == null ? "" : ": " + m.BreakLabel)
                : m.Meeting ? "In a meeting"
                : m.Task ?? GeneralWork;

            // Whose timer it is stays in the title, on every tab.
            window.Title = !m.Paired ? "goodERP Timer" : on ? time + " · " + Look.Short(now, 32) + " — " + user : user + " — goodERP Timer";

            bool was = onTaskbar;
            onTaskbar = on;
            IntPtr hwnd = new WindowInteropHelper(window).EnsureHandle();
            if (on)
            {
                taskbarTime.Show(hwnd, time, paused);
                taskbarTime.Card(hwnd, time, now, paused || m.Meeting || m.IdleSince.HasValue ? null : m.Project, paused);
                if (!window.IsVisible)
                {
                    Park();
                }
            }
            else
            {
                taskbarTime.Clear(hwnd);
                taskbarTime.Card(hwnd, null, null, null, false);
                if (was && !IsOpen)
                {
                    window.Hide();
                }
            }
        }

        /// <summary>Today's work as the ring counts it. While the idle question is open it stands where the person left it.</summary>
        private static double Done(ViewModel m)
        {
            return m.TodayCounted + (m.EntryState == null ? 0 : WorkedNow(m));
        }

        private static double WorkedNow(ViewModel m)
        {
            double away = m.IdleSince.HasValue && !m.IdlePaused ? Math.Max(0, (DateTime.Now - m.IdleSince.Value).TotalSeconds) : 0;
            return Math.Max(0, m.Elapsed - away);
        }

        public void Show()
        {
            window.Show();
            if (window.WindowState == WindowState.Minimized)
            {
                window.WindowState = WindowState.Normal;
            }
            window.Activate();
            Position();
        }

        public void Toggle()
        {
            if (IsOpen && window.IsActive)
            {
                Park();
            }
            else
            {
                Show();
            }
        }

        private void AnswerIdle(string decision)
        {
            if (IdleAnswer != null) IdleAnswer(decision);
        }

        /// <summary>
        /// Nobody at the computer (the client, 23 Dec 2026: this window itself, not a separate one): the
        /// tracker comes to the middle of the screen, over everything, with the idle time counting.
        /// </summary>
        public void ShowIdle()
        {
            if (asking != null)
            {
                asking.Close();
            }
            idleWasHidden = !IsOpen;
            // Over everything but without the keyboard: a key pressed on coming back must neither answer
            // the question nor go missing from what the person was writing.
            // On top BEFORE it is shown: Windows ignores the request for a window that came out of the tray
            // without being activated.
            OnTop(true);
            if (window.IsVisible && !IsOpen)
            {
                const int restoredWithoutFocus = 4; // WPF's own way back from the taskbar takes the keyboard
                ShowWindow(new WindowInteropHelper(window).Handle, restoredWithoutFocus);
            }
            window.ShowActivated = false;
            window.WindowState = WindowState.Normal;
            window.Show();
            window.ShowActivated = true;
            Position();
            System.Windows.Input.FocusManager.SetFocusedElement(window, null);
            idleCameFrom = new Point(window.Left, window.Top);
            Rect area = SystemParameters.WorkArea;
            window.Left = area.Left + (area.Width - window.ActualWidth) / 2;
            window.Top = area.Top + (area.Height - window.ActualHeight) / 2;
            ShowTimerTab();
            System.Windows.Input.Keyboard.ClearFocus();
            OnTop(true);
        }

        [DllImport("user32.dll")]
        private static extern bool SetWindowPos(IntPtr hwnd, IntPtr after, int x, int y, int width, int height, uint flags);

        [DllImport("user32.dll")]
        private static extern bool ShowWindow(IntPtr hwnd, int how);

        /// <summary>Over every other window, or not. Asked of Windows itself: WPF's Topmost does nothing for a window shown without activating it.</summary>
        private void OnTop(bool on)
        {
            OnTop(window, on);
        }

        private static void OnTop(Window window, bool on)
        {
            window.Topmost = on;
            const uint sameSizeSamePlaceNoFocus = 0x0001 | 0x0002 | 0x0010;
            SetWindowPos(new WindowInteropHelper(window).Handle, new IntPtr(on ? -1 : -2), 0, 0, 0, 0, sameSizeSamePlaceNoFocus);
        }

        private const string ScreenshotRules = "Screenshots: about 3 an hour at random times, only while your timer runs. None on a break, after End day or while the computer is locked.\n\n"
            + "Each picture is blurred before it leaves this computer, so ordinary text cannot be read. Only you and your administrator can see it, and it is deleted after 30 days.\n\n"
            + "You see a small notice each time. To delete one, open goodERP, Time, My activity: its 20 minutes of work time are removed with it.";

        /// <summary>A question is on the screen already.</summary>
        public bool Asking
        {
            get { return asking != null; }
        }

        /// <summary>Told before the first screenshot. Enter pressed by accident is not a yes.</summary>
        public bool ConfirmScreenshots()
        {
            string words = "goodERP now takes screenshots while you work.\n\n" + ScreenshotRules + "\n\nPress OK to confirm you have read this. No screenshot is taken before that.";
            return (IsOpen
                ? MessageBox.Show(window, words, "goodERP Timer", MessageBoxButton.OKCancel, MessageBoxImage.Information, MessageBoxResult.Cancel)
                : MessageBox.Show(words, "goodERP Timer", MessageBoxButton.OKCancel, MessageBoxImage.Information, MessageBoxResult.Cancel)) == MessageBoxResult.OK;
        }

        /// <summary>A few words in the corner for three seconds. Its own window: Windows hides tray messages in full screen and in Focus assist.</summary>
        public void Notice(string text)
        {
            var words = new TextBlock { Text = text, FontSize = 13, FontWeight = FontWeights.SemiBold, Margin = new Thickness(16, 10, 16, 10) };
            words.SetResourceReference(TextBlock.ForegroundProperty, "Text");
            var card = new Border { Child = words, CornerRadius = new CornerRadius(10), BorderThickness = new Thickness(1) };
            card.SetResourceReference(Border.BackgroundProperty, "Card");
            card.SetResourceReference(Border.BorderBrushProperty, "Line");
            var notice = new Window
            {
                Title = text,
                Content = card,
                WindowStyle = WindowStyle.None,
                AllowsTransparency = true,
                Background = Brushes.Transparent,
                ResizeMode = ResizeMode.NoResize,
                SizeToContent = SizeToContent.WidthAndHeight,
                ShowInTaskbar = false,
                ShowActivated = false,
                Focusable = false,
                IsHitTestVisible = false,
                Left = -10000,
            };
            notice.Show();
            Rect area = SystemParameters.WorkArea;
            notice.Left = area.Right - notice.ActualWidth - 16;
            notice.Top = area.Bottom - notice.ActualHeight - 16;
            OnTop(notice, true);
            var timer = new System.Windows.Threading.DispatcherTimer { Interval = TimeSpan.FromSeconds(3) };
            timer.Tick += delegate
            {
                timer.Stop();
                notice.Close();
            };
            timer.Start();
        }

        /// <summary>Answered: back where the window was, and back to the tray if it came from there.</summary>
        public void EndIdle()
        {
            OnTop(false);
            window.Left = idleCameFrom.X;
            window.Top = idleCameFrom.Y;
            if (idleWasHidden)
            {
                Park();
            }
        }

        /// <summary>
        /// Next to the clock, like Windows' own tray windows, the first time; after that where it was
        /// left — but never hanging off the bottom of the screen when a tab makes it taller.
        /// </summary>
        private void Position()
        {
            if (window.ActualHeight <= 0 || !IsOpen)
            {
                return;
            }
            if (!positioned)
            {
                FirstPlace();
                return;
            }
            Rect area = SystemParameters.WorkArea;
            if (window.Top + window.ActualHeight > area.Bottom - 8)
            {
                window.Top = Math.Max(area.Top + 8, area.Bottom - window.ActualHeight - 8);
            }
        }

        private void FirstPlace()
        {
            if (positioned)
            {
                return;
            }
            Rect area = SystemParameters.WorkArea;
            window.Left = area.Right - window.Width - 12;
            window.Top = Math.Max(area.Top + 12, area.Bottom - window.Height - 12);
            positioned = true;
        }

        private void OpenMenu()
        {
            var menu = new ContextMenu
            {
                PlacementTarget = El<Button>("MoreButton"),
                Placement = PlacementMode.Bottom,
            };
            menu.Items.Add(MenuItem("Open goodERP", delegate { if (OpenSite != null) OpenSite(); }));
            if (paired)
            {
                var item = MenuItem("Start with Windows", delegate { if (AutostartChanged != null) AutostartChanged(!autostart); });
                item.IsCheckable = true;
                item.IsChecked = autostart;
                menu.Items.Add(item);
            }
            menu.Items.Add(MenuItem("What is recorded", delegate
            {
                MessageBox.Show(window, "While you work, goodERP records the program in front, the website's name in Chrome, Edge and Brave (never the page, and no name from a private window), whether you are active, whether sound, a video or the microphone is on, and how busy the open programs keep the computer. Never window titles, files or typing."
                    + (screenshots ? "\n\n" + ScreenshotRules : " No screenshots."),
                    "goodERP Timer", MessageBoxButton.OK, MessageBoxImage.Information);
            }));
            menu.Items.Add(new Separator());
            if (paired)
            {
                menu.Items.Add(MenuItem("Disconnect this computer", delegate
                {
                    var answer = MessageBox.Show(window, "Disconnect this computer from goodERP? You can connect it again with a new code.",
                        "goodERP Timer", MessageBoxButton.OKCancel, MessageBoxImage.Question);
                    if (answer == MessageBoxResult.OK && Disconnect != null) Disconnect();
                }));
            }
            menu.Items.Add(MenuItem("Quit goodERP Timer", delegate { if (Quit != null) Quit(); }));
            menu.IsOpen = true;
        }

        private static MenuItem MenuItem(string header, RoutedEventHandler click)
        {
            var item = new MenuItem { Header = header };
            item.Click += click;
            return item;
        }

        // ================================================================== tabs

        private void SetPage(string name)
        {
            page = name;
            El<StackPanel>("TimerPage").Visibility = paired && name == "timer" ? Visibility.Visible : Visibility.Collapsed;
            El<StackPanel>("TasksPage").Visibility = paired && name == "tasks" ? Visibility.Visible : Visibility.Collapsed;
            El<StackPanel>("ActivityPage").Visibility = paired && name == "activity" ? Visibility.Visible : Visibility.Collapsed;
            El<TextBlock>("PageTitle").Text = !paired ? "Connect" : name == "tasks" ? "Tasks" : name == "activity" ? "Activity" : "Timer";
            El<ScrollViewer>("Scroller").ScrollToTop();

            if (name == "activity")
            {
                AskDay(dayAsked);
            }
            else if (name == "tasks" && WantsTasks != null)
            {
                WantsTasks();
            }
        }

        private void ShowTimerTab()
        {
            if (page != "timer")
            {
                El<RadioButton>("TabTimer").IsChecked = true;
            }
        }

        public void SetConnectDefaults(string server, string device)
        {
            El<TextBox>("ServerBox").Text = server;
            El<TextBox>("DeviceBox").Text = device;
        }

        // ================================================================== tasks

        public void SetTasks(List<Dictionary<string, object>> list, string lastProject)
        {
            tasks = list ?? new List<Dictionary<string, object>>();
            tasksVersion++;
            colours.Reset(tasks.Select(t => Json.Str(t, "project") ?? ""));

            quickKey = null;
            ShowRunningTask();
            FillProjectBox(lastProject);
        }

        /// <summary>The task being timed, and only that: it comes here from the Tasks tab and leaves when it is stopped.</summary>
        private void ShowRunningTask()
        {
            double spent;
            taskSeconds.TryGetValue(runningTaskId, out spent);
            string key = tasksVersion + "|" + runningTaskId + "|" + entryState + "|" + (long)(spent / 60);
            if (key == quickKey)
            {
                return;
            }
            quickKey = key;

            var panel = El<StackPanel>("RunningTask");
            panel.Children.Clear();
            if (runningTaskId > 0)
            {
                panel.Children.Add(Pill(runningTaskId, runningTask, runningProject));
            }
        }

        /// <summary>The Tasks tab's projects. What was chosen stays chosen when the list is read again.</summary>
        private void FillProjectBox(string lastProject)
        {
            var box = El<ComboBox>("ProjectBox");
            var before = box.SelectedItem as ComboBoxItem;
            string wanted = before != null ? (string)before.Tag : lastProject;
            box.Items.Clear();
            box.Items.Add(new ComboBoxItem { Content = "All projects", Tag = null });
            foreach (string name in tasks.Select(t => Json.Str(t, "project")).Where(p => !string.IsNullOrEmpty(p)).Distinct()
                .OrderBy(p => p, StringComparer.CurrentCultureIgnoreCase))
            {
                box.Items.Add(new ComboBoxItem { Content = name, Tag = name });
            }
            box.SelectedItem = box.Items.Cast<ComboBoxItem>().FirstOrDefault(i => (string)i.Tag == wanted) ?? box.Items[0];
        }

        /// <summary>The chosen project's tasks; with "All projects" each one says its project.</summary>
        private void FillTaskBox()
        {
            var chosen = El<ComboBox>("ProjectBox").SelectedItem as ComboBoxItem;
            if (chosen == null)
            {
                return;
            }
            var box = El<ComboBox>("TaskBox");
            var before = box.SelectedItem as ComboBoxItem;
            double id = before == null ? 0 : Json.Num((Dictionary<string, object>)before.Tag, "id", 0);
            box.Items.Clear();
            foreach (var t in tasks.Where(t => chosen.Tag == null || Json.Str(t, "project") == (string)chosen.Tag)
                .OrderBy(t => Json.Str(t, "title"), StringComparer.CurrentCultureIgnoreCase))
            {
                string project = Json.Str(t, "project");
                var item = new ComboBoxItem { Content = (Json.Str(t, "title") ?? "Untitled task") + (chosen.Tag != null || project == null ? "" : "  ·  " + project), Tag = t };
                box.Items.Add(item);
                if (Json.Num(t, "id", 0) == id)
                {
                    box.SelectedItem = item;
                }
            }
        }

        /// <summary>How long each task has had today, the longest first; the running one counts on.</summary>
        private void ShowTodayTasks(List<Dictionary<string, object>> byTask, double generalLive)
        {
            var rows = new List<KeyValuePair<string, double>>();
            double general = generalLive;
            var titles = new Dictionary<long, string>();
            foreach (var row in byTask)
            {
                long id = (long)Json.Num(row, "task_id", 0);
                if (id == 0) general += Json.Num(row, "seconds", 0);
                else titles[id] = Json.Str(row, "title") ?? "Untitled task";
            }
            if (runningTaskId > 0)
            {
                titles[runningTaskId] = runningTask ?? "Untitled task";
            }
            rows.AddRange(taskSeconds.Where(p => titles.ContainsKey(p.Key) && (p.Value >= 60 || p.Key == runningTaskId)).OrderByDescending(p => p.Value)
                .Select(p => new KeyValuePair<string, double>(titles[p.Key], p.Value)));
            // Six rows fit the window; more tasks than that become one last row.
            int room = general >= 60 ? 5 : 6;
            if (rows.Count > room)
            {
                var rest = rows.Skip(room - 1).ToList();
                rows = rows.Take(room - 1).ToList();
                rows.Add(new KeyValuePair<string, double>(rest.Count + " more tasks", rest.Sum(r => r.Value)));
            }
            if (general >= 60)
            {
                rows.Add(new KeyValuePair<string, double>(GeneralWork, general));
            }

            string key = string.Join("|", rows.Select(r => r.Key + (long)(r.Value / 60)));
            if (key == listKey)
            {
                return;
            }
            listKey = key;
            El<Border>("TodayTasksCard").Visibility = rows.Count > 0 ? Visibility.Visible : Visibility.Collapsed;
            var panel = El<StackPanel>("TodayTasks");
            panel.Children.Clear();
            foreach (var row in rows)
            {
                var line = new Grid { Margin = new Thickness(0, 3, 0, 3), ToolTip = row.Key };
                line.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(1, GridUnitType.Star) });
                line.ColumnDefinitions.Add(new ColumnDefinition { Width = GridLength.Auto });
                var name = Text(row.Key, 13, FontWeights.Normal, "Text");
                name.TextTrimming = TextTrimming.CharacterEllipsis;
                name.Margin = new Thickness(0, 0, 12, 0);
                line.Children.Add(name);
                var time = Text(Hm(row.Value), 13, FontWeights.SemiBold, "Text");
                Grid.SetColumn(time, 1);
                line.Children.Add(time);
                panel.Children.Add(line);
            }
        }

        /// <summary>The task being timed as a coloured pill: project initials, the title, and Stop task.</summary>
        private Button Pill(long id, string title, string project)
        {
            string name = string.IsNullOrEmpty(project) ? null : project;
            var grid = new Grid();
            grid.ColumnDefinitions.Add(new ColumnDefinition { Width = GridLength.Auto });
            grid.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(1, GridUnitType.Star) });
            grid.ColumnDefinitions.Add(new ColumnDefinition { Width = GridLength.Auto });

            var badge = new Border
            {
                Width = 36, Height = 36, CornerRadius = new CornerRadius(18),
                Background = Theme.Brush("#33FFFFFF"),
                Child = new TextBlock
                {
                    Text = Look.Initials(name), Foreground = Brushes.White, FontWeight = FontWeights.SemiBold, FontSize = 12.5,
                    HorizontalAlignment = HorizontalAlignment.Center, VerticalAlignment = VerticalAlignment.Center,
                },
            };
            grid.Children.Add(badge);

            var words = new StackPanel { Margin = new Thickness(12, 0, 10, 0), VerticalAlignment = VerticalAlignment.Center };
            words.Children.Add(new TextBlock
            {
                Text = string.IsNullOrEmpty(title) ? "Untitled task" : title, Foreground = Brushes.White,
                FontWeight = FontWeights.SemiBold, FontSize = 13.5, TextTrimming = TextTrimming.CharacterEllipsis,
            });
            double spent;
            string today = taskSeconds.TryGetValue(id, out spent) && spent >= 60 ? Hm(spent) + " today" : null;
            words.Children.Add(new TextBlock
            {
                Text = (name ?? NoProject) + (today == null ? "" : "  ·  " + today),
                Foreground = Brushes.White, Opacity = 0.82, FontSize = 11.5,
                TextTrimming = TextTrimming.CharacterEllipsis,
            });
            Grid.SetColumn(words, 1);
            grid.Children.Add(words);

            // Pressing it stops the TASK and goes back to general work; the day goes on (decision 13-03).
            bool onBreak = entryState == "paused";
            var now = new StackPanel { Orientation = Orientation.Horizontal };
            now.Children.Add(new TextBlock
            {
                Text = onBreak ? "\uEC32" : "\uE71A", FontFamily = (FontFamily)Application.Current.Resources["Icons"], FontSize = 10,
                Foreground = Brushes.White, Margin = new Thickness(0, 1, 6, 0), VerticalAlignment = VerticalAlignment.Center,
            });
            now.Children.Add(new TextBlock { Text = onBreak ? "On break" : "Stop task", Foreground = Brushes.White, FontWeight = FontWeights.SemiBold, FontSize = 12 });
            var end = new Border { CornerRadius = new CornerRadius(14), Background = Theme.Brush("#33FFFFFF"), Padding = new Thickness(10, 5, 11, 5), Child = now, VerticalAlignment = VerticalAlignment.Center };
            Grid.SetColumn(end, 2);
            grid.Children.Add(end);

            var button = new Button
            {
                Style = (Style)Application.Current.Resources["TaskPill"],
                Background = Theme.Pill(colours.Index(name ?? "")),
                Content = grid,
            };
            System.Windows.Automation.AutomationProperties.SetName(button, "Stop task: " + (title ?? "task"));
            button.Click += async delegate
            {
                if (entryState == "running")
                {
                    await StartTask(null, null);
                }
            };
            return button;
        }

        private async Task StartTask(long? id, string project)
        {
            if (starting || Start == null)
            {
                return;
            }
            starting = true;
            var error = El<TextBlock>("StartError");
            try
            {
                string problem = await Start(id, project);
                if (problem != null)
                {
                    ShowTimerTab();
                    ShowError(error, problem);
                    return;
                }
                error.Visibility = Visibility.Collapsed;
                ShowTimerTab();
            }
            finally
            {
                starting = false;
            }
        }

        // ================================================================== render

        public void Render(ViewModel m)
        {
            {
                bool wasPaired = paired;
                paired = m.Paired;
                autostart = m.Autostart;
                screenshots = m.Screenshots;
                entryState = m.EntryState;
                runningTaskId = m.EntryState == null ? 0 : m.TaskId;
                runningTask = m.Task;
                runningProject = m.Project;
                breakReasons = m.BreakReasons ?? new List<Dictionary<string, object>>();
                bool running = m.EntryState == "running";
                bool paused = m.EntryState == "paused";
                bool on = running || paused;

                ShowTaskbar(m);
                El<Border>("ConnectCard").Visibility = m.Paired ? Visibility.Collapsed : Visibility.Visible;
                El<UniformGrid>("Tabs").Visibility = m.Paired ? Visibility.Visible : Visibility.Collapsed;
                if (wasPaired != paired)
                {
                    SetPage(paired ? page : "timer");
                }
                if (!paired)
                {
                    return;
                }

                // ---- the ring: today against the daily target
                idle = m.IdleSince.HasValue;
                idlePaused = m.IdlePaused;
                double idleSeconds = idle ? Math.Max(0, (DateTime.Now - m.IdleSince.Value).TotalSeconds) : 0;
                // While the question is open the work clock stands where the person left it.
                double elapsed = WorkedNow(m);
                double done = Done(m);
                todayDone = done;
                var seconds = new Dictionary<long, double>();
                foreach (var row in m.ByTask ?? new List<Dictionary<string, object>>())
                {
                    long tid = (long)Json.Num(row, "task_id", 0);
                    if (tid > 0)
                    {
                        seconds[tid] = Json.Num(row, "seconds", 0);
                    }
                }
                if (on && runningTaskId > 0)
                {
                    double before;
                    seconds.TryGetValue(runningTaskId, out before);
                    seconds[runningTaskId] = before + elapsed;
                }
                taskSeconds = seconds;
                El<TextBlock>("ClockText").Text = Times.Duration(done);
                El<TextBlock>("PercentText").Text = m.TodayTarget > 0 ? Look.Percent(done, m.TodayTarget) + "%" : "today";
                El<TextBlock>("TargetText").Text = m.TodayTarget > 0
                    ? (done >= m.TodayTarget ? "Target " + Hm(m.TodayTarget) + " reached" : Hm(m.TodayTarget - done) + " left of " + Hm(m.TodayTarget))
                    : "";
                DrawRing(m.TodayTarget > 0 ? done / m.TodayTarget : 0, paused || idle);

                var session = El<TextBlock>("SessionText");
                var icon = El<TextBlock>("SessionIcon");
                meeting = running && m.Meeting;
                session.Text = meeting ? "In a meeting" : paused ? "On a break" + (m.BreakLabel == null ? "" : ": " + m.BreakLabel)
                    : running ? (runningTaskId > 0 ? "On this task " + Times.Duration(elapsed) : "General work")
                    : "Not working";
                icon.Text = paused ? "\uEC32" : "\uE916";
                icon.Foreground = Theme.Get(running ? "Primary" : paused ? "Warn" : "Muted");
                session.Foreground = Theme.Get(running ? "Primary" : paused ? "Warn" : "Muted");

                El<Grid>("ControlsRow").Visibility = on && !idle ? Visibility.Visible : Visibility.Collapsed;
                El<Button>("StartWorkButton").Visibility = on ? Visibility.Collapsed : Visibility.Visible;
                El<TextBlock>("PauseLabel").Text = paused || meeting ? "Back to work" : "Break";
                El<TextBlock>("PauseIcon").Text = paused || meeting ? "\uE768" : "\uEC32";

                // The break's own clock: this one while it lasts, afterwards today's total.
                double breaks = m.TodayBreaks + m.BreakSeconds;
                var breakText = El<TextBlock>("BreakText");
                breakText.Text = paused ? "Break " + Times.Duration(m.BreakSeconds)
                    : meeting ? "Meeting " + Times.Duration(m.MeetingSeconds)
                    : "Break " + Hm(breaks);
                breakText.Foreground = Theme.Get(paused ? "Warn" : meeting ? "Primary" : "Muted");
                breakText.Visibility = !idle && (paused || meeting || breaks >= 60) ? Visibility.Visible : Visibility.Collapsed;
                El<TextBlock>("WaitingText").Text = m.WaitingSeconds >= 60 ? Hm(m.WaitingSeconds) + " waiting for approval" : "";

                // ---- nobody here: the ring counts the idle time, and the choices take the buttons' place
                var clock = El<TextBlock>("ClockText");
                clock.Foreground = Theme.Get(idle ? "Warn" : "Text");
                El<UniformGrid>("IdleRow").Visibility = idle ? Visibility.Visible : Visibility.Collapsed;
                El<StackPanel>("RunningTask").Visibility = idle ? Visibility.Collapsed : Visibility.Visible;
                El<Grid>("AddTimeRow").Visibility = idle ? Visibility.Collapsed : Visibility.Visible;
                if (idle)
                {
                    clock.Text = Times.Duration(idleSeconds);
                    session.Text = (idlePaused ? "Paused, idle since " : "Idle since ") + m.IdleSince.Value.ToString("h:mm tt", CultureInfo.CurrentCulture);
                    session.Foreground = icon.Foreground = Theme.Get("Warn");
                    El<TextBlock>("PercentText").Text = "Work " + Hm(done);
                    El<Button>("IdleKeep").Content = idlePaused ? "Back to work" : "Keep time";
                    El<Button>("IdleDiscard").Visibility = idlePaused ? Visibility.Collapsed : Visibility.Visible;
                    El<Button>("IdleMeeting").Visibility = idlePaused ? Visibility.Collapsed : Visibility.Visible;
                }

                ShowRunningTask();
                if (page == "activity" && dayAsked == null && (DateTime.UtcNow - dayAskedAt).TotalSeconds >= 60)
                {
                    AskDay(null);
                }
                if (page == "tasks")
                {
                    ShowTodayTasks(m.ByTask ?? new List<Dictionary<string, object>>(), on && runningTaskId == 0 ? m.Elapsed : 0);
                }
            }
        }

        /// <summary>The ring: a pale track, and an arc for the share of today's target done (clockwise from the top).</summary>
        private void DrawRing(double fraction, bool paused)
        {
            fraction = Math.Max(0, Math.Min(1, fraction));
            string key = Math.Round(fraction, 3).ToString(CultureInfo.InvariantCulture) + (paused ? "p" : "");
            if (key == ringKey)
            {
                return;
            }
            ringKey = key;

            var canvas = El<Canvas>("RingCanvas");
            canvas.Children.Clear();
            double r = (RingSize - RingStroke) / 2;
            double c = RingSize / 2;

            var inner = new Ellipse { Width = RingSize - 46, Height = RingSize - 46, Fill = Theme.Get("RingInner"), Stroke = Theme.Get("Line"), StrokeThickness = 1 };
            Canvas.SetLeft(inner, 23);
            Canvas.SetTop(inner, 23);
            canvas.Children.Add(inner);

            var track = new Ellipse { Width = r * 2, Height = r * 2, Stroke = Theme.Get("RingTrack"), StrokeThickness = RingStroke };
            Canvas.SetLeft(track, c - r);
            Canvas.SetTop(track, c - r);
            canvas.Children.Add(track);

            Brush stroke = Theme.Get("RingGradient");
            if (fraction >= 0.9999)
            {
                var full = new Ellipse { Width = r * 2, Height = r * 2, Stroke = stroke, StrokeThickness = RingStroke, Opacity = paused ? 0.55 : 1 };
                Canvas.SetLeft(full, c - r);
                Canvas.SetTop(full, c - r);
                canvas.Children.Add(full);
            }
            else if (fraction > 0.003)
            {
                var arc = Arc(c, c, r, -90, 360 * fraction);
                arc.Stroke = stroke;
                arc.StrokeThickness = RingStroke;
                arc.StrokeStartLineCap = PenLineCap.Round;
                arc.StrokeEndLineCap = PenLineCap.Round;
                arc.Opacity = paused ? 0.55 : 1;
                canvas.Children.Add(arc);
            }
        }

        private static Point Polar(double cx, double cy, double r, double degrees)
        {
            double rad = degrees * Math.PI / 180;
            return new Point(cx + r * Math.Cos(rad), cy + r * Math.Sin(rad));
        }

        /// <summary>An arc from `startDegrees`, clockwise for `sweep` degrees (0° is 3 o'clock, -90° is the top).</summary>
        private static Path Arc(double cx, double cy, double r, double startDegrees, double sweep)
        {
            var figure = new PathFigure { StartPoint = Polar(cx, cy, r, startDegrees), IsClosed = false };
            figure.Segments.Add(new ArcSegment(Polar(cx, cy, r, startDegrees + sweep), new Size(r, r), 0, sweep > 180, SweepDirection.Clockwise, true));
            var geometry = new PathGeometry();
            geometry.Figures.Add(figure);
            return new Path { Data = geometry };
        }

        // ================================================================== activity (decision 13-13)

        private void AskDay(string date)
        {
            dayAsked = date;
            dayAskedAt = DateTime.UtcNow;
            if (WantsDay != null)
            {
                WantsDay(date);
            }
        }

        /// <summary>The day that was asked for. An answer for a day already left is dropped.</summary>
        public void SetDay(string asked, Dictionary<string, object> data)
        {
            if (data == null || asked != dayAsked)
            {
                return;
            }
            var date = Json.Obj(data, "date");
            if (Json.Str(date, "value") != Json.Str(Json.Obj(day, "date"), "value"))
            {
                activityPage = 0;
            }
            day = data;
            El<TextBlock>("DayError").Visibility = Visibility.Collapsed;

            string value = Json.Str(date, "value");
            string today = Json.Str(date, "today");
            DateTime shown;
            El<TextBlock>("DayLabel").Text = value == today ? "Today"
                : DateTime.TryParseExact(value, "yyyy-MM-dd", CultureInfo.InvariantCulture, DateTimeStyles.None, out shown) ? shown.ToString("dddd d MMM", CultureInfo.InvariantCulture) : value;
            El<Button>("NextDay").IsEnabled = string.CompareOrdinal(value, today) < 0;

            var summary = Json.Obj(day, "summary");
            var totals = El<UniformGrid>("DayTotals");
            totals.Children.Clear();
            AddTotal(totals, "Work", Json.Num(summary, "tracked_seconds", 0), "Primary");
            AddTotal(totals, "Active", Json.Num(summary, "active_minutes", 0) * 60, "Text");
            AddTotal(totals, "Video", Json.Num(summary, "media_minutes", 0) * 60, "Text");
            AddTotal(totals, "Calls", Json.Num(summary, "call_minutes", 0) * 60, "Text");
            AddTotal(totals, "Idle", Json.Num(summary, "idle_minutes", 0) * 60, "Text");
            DrawRows();
        }

        public void DayFailed(string message)
        {
            ShowError(El<TextBlock>("DayError"), message);
        }

        private static void AddTotal(UniformGrid into, string name, double seconds, string colour)
        {
            var box = new StackPanel();
            var value = Text(Hm(seconds), 18, FontWeights.Bold, colour);
            value.HorizontalAlignment = HorizontalAlignment.Center;
            var label = Text(name, 12, FontWeights.Normal, "Muted");
            label.HorizontalAlignment = HorizontalAlignment.Center;
            box.Children.Add(value);
            box.Children.Add(label);
            into.Children.Add(box);
        }

        private void ShowActivity(string kind)
        {
            activityKind = kind;
            activityPage = 0;
            DrawRows();
        }

        /// <summary>The programs, or the websites: a name, its time, and a delete button. What was deleted stays as time without a name.</summary>
        private void DrawRows()
        {
            var panel = El<StackPanel>("DayRows");
            panel.Children.Clear();
            bool programs = activityKind == "program";
            var list = Json.List(day, programs ? "programs" : "sites");
            var gone = Json.Obj(Json.Obj(day, "deleted"), programs ? "programs" : "sites");
            int deleted = (int)Json.Num(gone, "count", 0);
            if (deleted > 0)
            {
                list = list.ToList();
                list.Add(new Dictionary<string, object> { { "deleted", deleted > 1 ? "Deleted (" + deleted + ")" : "Deleted" }, { "seconds", Json.Num(gone, "seconds", 0) } });
            }

            int pages = Math.Max(1, (list.Count + RowsPerPage - 1) / RowsPerPage);
            activityPage = Math.Max(0, Math.Min(pages - 1, activityPage));
            El<Grid>("DayPager").Visibility = pages > 1 ? Visibility.Visible : Visibility.Hidden;
            El<TextBlock>("PagerText").Text = (activityPage + 1) + " / " + pages;
            El<Button>("PagerBack").IsEnabled = activityPage > 0;
            El<Button>("PagerOn").IsEnabled = activityPage < pages - 1;

            if (day != null && list.Count == 0)
            {
                var none = Text(programs ? "No programs" : "No websites", 13, FontWeights.Normal, "Muted");
                none.HorizontalAlignment = HorizontalAlignment.Center;
                none.Margin = new Thickness(0, 100, 0, 0);
                panel.Children.Add(none);
            }
            double longest = list.Count == 0 ? 0 : list.Max(r => Json.Num(r, "seconds", 0));
            foreach (var row in list.Skip(activityPage * RowsPerPage).Take(RowsPerPage))
            {
                panel.Children.Add(ActivityRow(row, programs, longest));
            }
        }

        private Grid ActivityRow(Dictionary<string, object> row, bool programs, double longest)
        {
            string gone = Json.Str(row, "deleted");
            string site = Json.Str(row, "kind");
            string name = gone ?? (programs ? Json.Str(row, "program")
                : site == "other_app" ? "Other programs"
                : site == "browser_internal" ? "Browser pages"
                : site == "private" ? "Private window"
                : Json.Str(row, "host"));
            double seconds = Json.Num(row, "seconds", 0);

            var grid = new Grid { Height = 30, ToolTip = name };
            grid.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(1, GridUnitType.Star) });
            grid.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(48) });
            grid.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(32) });

            // Its length against the longest one, behind the name.
            var bar = new Grid { Margin = new Thickness(0, 2, 0, 2) };
            bar.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(Math.Max(1, seconds), GridUnitType.Star) });
            bar.ColumnDefinitions.Add(new ColumnDefinition { Width = new GridLength(Math.Max(0, longest - seconds), GridUnitType.Star) });
            bar.Children.Add(new Border { CornerRadius = new CornerRadius(6), Background = Theme.Get(gone == null ? "PrimarySoft" : "Card2") });
            grid.Children.Add(bar);

            var label = Text(name, 13, FontWeights.Normal, gone == null ? "Text" : "Muted");
            label.TextTrimming = TextTrimming.CharacterEllipsis;
            label.Margin = new Thickness(9, 0, 6, 0);
            grid.Children.Add(label);

            var time = Text(Hm(seconds), 13, FontWeights.SemiBold, gone == null ? "Text" : "Muted");
            time.HorizontalAlignment = HorizontalAlignment.Right;
            Grid.SetColumn(time, 1);
            grid.Children.Add(time);

            if (gone == null && (programs || site == "site"))
            {
                var delete = new Button { Style = (Style)window.FindResource("IconButton"), Width = 28, Height = 28, FontSize = 12.5, Content = "\uE74D", Foreground = Theme.Get("Muted"), HorizontalAlignment = HorizontalAlignment.Right };
                System.Windows.Automation.AutomationProperties.SetName(delete, "Delete " + name);
                delete.Click += delegate { AskDelete(programs ? "program" : "site", name); };
                Grid.SetColumn(delete, 2);
                grid.Children.Add(delete);
            }
            return grid;
        }

        private void AskDelete(string kind, string name)
        {
            string date = Json.Str(Json.Obj(day, "date"), "value");
            var answer = MessageBox.Show(window, "Delete " + name + "?\n\nIts name is removed from this day for good. Your work time stays the same. Your administrator sees that something was deleted, not what it was.",
                "goodERP Timer", MessageBoxButton.OKCancel, MessageBoxImage.Warning, MessageBoxResult.Cancel);
            if (answer == MessageBoxResult.OK && DeleteActivity != null)
            {
                DeleteActivity(date, kind, name);
            }
        }

        /// <summary>The day shown now, for the answer to a delete.</summary>
        public string DayAsked
        {
            get { return dayAsked; }
        }

        // ================================================================== questions (decision 13-03)

        /// <summary>"Start work": general work. The early-finish question, when owed, comes from the server's answer.</summary>
        public void AskStartWork()
        {
            ShowTimerTab();
            var t = StartTask(null, null);
        }

        /// <summary>Why are you taking a break? The reasons come from the server; "Other" needs a note.</summary>
        public void AskBreak()
        {
            if (entryState != "running" || meeting || asking != null)
            {
                return;
            }
            var reasons = breakReasons.Count > 0 ? breakReasons : DefaultReasons();
            Window dialog = Theme.Load("AskWindow.xaml");
            ((TextBlock)dialog.FindName("TitleText")).Text = "Take a break";
            ((TextBlock)dialog.FindName("MessageText")).Visibility = Visibility.Collapsed;
            var box = (ComboBox)dialog.FindName("ReasonBox");
            var note = (TextBox)dialog.FindName("NoteBox");
            var error = (TextBlock)dialog.FindName("ErrorText");
            var ok = (Button)dialog.FindName("OkButton");
            box.Visibility = Visibility.Visible;
            note.Tag = "What is the break for?";
            note.MaxLength = 200;
            foreach (var reason in reasons)
            {
                string code = Json.Str(reason, "code");
                if (code == "other")
                {
                    // A meeting is work: the time goes on counting (the client, 23 Dec 2026).
                    box.Items.Add(new ComboBoxItem { Content = "Meeting (time counts)", Tag = "meeting" });
                }
                box.Items.Add(new ComboBoxItem { Content = Json.Str(reason, "label") ?? code, Tag = code });
            }
            string chosen = null;
            box.SelectionChanged += delegate
            {
                var item = box.SelectedItem as ComboBoxItem;
                chosen = item == null ? null : (string)item.Tag;
                note.Visibility = chosen == "other" ? Visibility.Visible : Visibility.Collapsed;
                error.Visibility = Visibility.Collapsed;
                ok.Content = chosen == "meeting" ? "Start meeting" : "Start break";
            };
            ok.Click += delegate
            {
                if (chosen == null)
                {
                    ShowError(error, "Choose a reason.");
                    return;
                }
                if (chosen == "meeting")
                {
                    dialog.Close();
                    if (MeetingChanged != null) MeetingChanged(true);
                    return;
                }
                bool needsNote = chosen == "other";
                if (needsNote && note.Text.Trim().Length < 3)
                {
                    ShowError(error, "Write a few words about the break.");
                    return;
                }
                string code = chosen;
                string text = needsNote ? note.Text.Trim() : null;
                dialog.Close();
                if (TakeBreak != null) TakeBreak(code, text);
            };
            Open(dialog);
        }

        /// <summary>Why did your last working day end early? Null when the person cancels.</summary>
        public Task<string> AskEarlyReason(Dictionary<string, object> owed)
        {
            var answer = new TaskCompletionSource<string>();
            if (asking != null)
            {
                asking.Activate();
                answer.SetResult(null);
                return answer.Task;
            }
            DateTime day;
            string label = DateTime.TryParseExact(Json.Str(owed, "date"), "yyyy-MM-dd", CultureInfo.InvariantCulture, DateTimeStyles.None, out day)
                ? day.ToString("dddd d MMMM", CultureInfo.InvariantCulture)
                : "Your last working day";
            Window dialog = Theme.Load("AskWindow.xaml");
            ((TextBlock)dialog.FindName("IconText")).Text = "\uE823";
            ((TextBlock)dialog.FindName("TitleText")).Text = "Your last day ended early";
            ((TextBlock)dialog.FindName("MessageText")).Text = label + ": " + Hm(Json.Num(owed, "worked_seconds", 0)) + " of " + Hm(Json.Num(owed, "target_seconds", 0));
            var note = (TextBox)dialog.FindName("NoteBox");
            var error = (TextBlock)dialog.FindName("ErrorText");
            note.Visibility = Visibility.Visible;
            note.Tag = "Why did it end early?";
            note.MaxLength = 500;
            var ok = (Button)dialog.FindName("OkButton");
            ok.Content = "Start work";
            bool answered = false;
            ok.Click += delegate
            {
                string text = note.Text.Trim();
                if (text.Length < 3)
                {
                    ShowError(error, "Write a few words — at least 3 characters.");
                    return;
                }
                answered = true;
                dialog.Close();
                answer.TrySetResult(text);
            };
            dialog.Closed += delegate
            {
                if (!answered) answer.TrySetResult(null);
            };
            Open(dialog);
            note.Focus();
            return answer.Task;
        }

        /// <summary>Time worked with the timer off. It goes to the Admin and counts once they accept it.</summary>
        public void AskAddTime()
        {
            if (!paired || asking != null)
            {
                return;
            }
            Window dialog = Theme.Load("AddTimeWindow.xaml");
            var day = (ComboBox)dialog.FindName("DayBox");
            var work = (ComboBox)dialog.FindName("WorkBox");
            var from = (TextBox)dialog.FindName("FromBox");
            var to = (TextBox)dialog.FindName("ToBox");
            var why = (TextBox)dialog.FindName("WhyBox");
            var error = (TextBlock)dialog.FindName("AddError");
            var ok = (Button)dialog.FindName("AddOk");
            for (int i = 0; i < 14; i++)
            {
                DateTime d = DateTime.Today.AddDays(-i);
                string name = d.ToString("dddd d MMM", CultureInfo.InvariantCulture);
                day.Items.Add(new ComboBoxItem { Content = i == 0 ? "Today, " + name : i == 1 ? "Yesterday, " + name : name, Tag = d });
            }
            day.SelectedIndex = 0;
            work.Items.Add(new ComboBoxItem { Content = "General work" });
            foreach (var t in tasks.OrderBy(t => Json.Str(t, "title"), StringComparer.CurrentCultureIgnoreCase))
            {
                string project = Json.Str(t, "project");
                work.Items.Add(new ComboBoxItem { Content = (Json.Str(t, "title") ?? "Untitled task") + (project == null ? "" : "  ·  " + project), Tag = (long)Json.Num(t, "id", 0) });
            }
            work.SelectedIndex = 0;
            ok.Click += async delegate
            {
                TimeSpan? start = Times.ClockTime(from.Text);
                TimeSpan? end = Times.ClockTime(to.Text);
                DateTime date = (DateTime)((ComboBoxItem)day.SelectedItem).Tag;
                string problem = start == null || end == null ? "Write the times like 9:30 am or 14:30."
                    : end <= start ? "The finish time has to be after the start time."
                    : date + end.Value > DateTime.Now ? "That time has not happened yet."
                    : why.Text.Trim().Length < 3 ? "Write why the timer was off." : null;
                if (problem == null)
                {
                    ok.IsEnabled = false;
                    problem = AddTime == null ? "Not ready." : await AddTime(date + start.Value, date + end.Value, ((ComboBoxItem)work.SelectedItem).Tag as long?, why.Text.Trim());
                    ok.IsEnabled = true;
                }
                if (problem != null)
                {
                    ShowError(error, problem);
                    return;
                }
                dialog.Close();
            };
            Open(dialog);
            from.Focus();
        }

        private void Open(Window dialog)
        {
            asking = dialog;
            dialog.Closed += delegate { asking = null; };
            // IsCancel closes only a ShowDialog() window, and these are not: close it here, and on Esc.
            var cancel = (dialog.FindName("CancelButton") ?? dialog.FindName("AddCancel")) as Button;
            if (cancel != null)
            {
                cancel.Click += delegate { dialog.Close(); };
            }
            dialog.PreviewKeyDown += delegate(object sender, System.Windows.Input.KeyEventArgs e)
            {
                if (e.Key == System.Windows.Input.Key.Escape) dialog.Close();
            };
            if (IsOpen)
            {
                dialog.Owner = window;
            }
            else
            {
                dialog.WindowStartupLocation = WindowStartupLocation.CenterScreen;
            }
            dialog.Show();
            dialog.Activate();
        }

        private static List<Dictionary<string, object>> DefaultReasons()
        {
            var list = new List<Dictionary<string, object>>();
            foreach (var r in new[] { new[] { "lunch", "Lunch" }, new[] { "prayer", "Prayer" }, new[] { "rest", "Tea or rest" }, new[] { "personal", "Personal" }, new[] { "other", "Other" } })
            {
                list.Add(new Dictionary<string, object> { { "code", r[0] }, { "label", r[1] }, { "needs_note", r[0] == "other" } });
            }
            return list;
        }

        // ================================================================== helpers

        private static TextBlock Text(string text, double size, FontWeight weight, string colour)
        {
            return new TextBlock { Text = text, FontSize = size, FontWeight = weight, Foreground = Theme.Get(colour), VerticalAlignment = VerticalAlignment.Center };
        }

        private static string Hm(double seconds)
        {
            long s = (long)Math.Max(0, Math.Floor(seconds));
            return string.Format(CultureInfo.InvariantCulture, "{0}:{1:00}", s / 3600, (s / 60) % 60);
        }
    }
}
