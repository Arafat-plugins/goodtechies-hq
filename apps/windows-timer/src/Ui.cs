// Ui.cs — the modern window (WPF, December 2026). The layouts are XAML files embedded in the exe
// (assets\*.xaml) and loaded at run time with XamlReader, so the build needs only csc.exe: no XAML
// compiler, no SDK. Colours follow Windows' light/dark app setting and use goodERP's brand orange.

using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Threading.Tasks;
using System.Windows;
using System.Windows.Controls;
using System.Windows.Interop;
using System.Windows.Markup;
using System.Windows.Media;
using System.Windows.Media.Imaging;
using Microsoft.Win32;

namespace GoodErpTimer
{
    internal static class Theme
    {
        public static bool Dark;

        public static void Apply(Application app)
        {
            Dark = WindowsUsesDarkApps();
            var r = app.Resources;
            r["Bg"] = Brush(Dark ? "#0A0D12" : "#F4F6F8");
            r["Card"] = Brush(Dark ? "#131821" : "#FFFFFF");
            r["Card2"] = Brush(Dark ? "#1C2330" : "#F1F3F6");
            r["Line"] = Brush(Dark ? "#273040" : "#E3E7EC");
            r["Text"] = Brush(Dark ? "#F1F5F9" : "#0F172A");
            r["Muted"] = Brush(Dark ? "#94A3B8" : "#5B6778");
            r["Primary"] = Brush("#F04E27");
            r["PrimarySoft"] = Brush(Dark ? "#3A1E17" : "#FDE7E1");
            r["Focus"] = Brush(Dark ? "#F8A48E" : "#B8361A");
            r["Danger"] = Brush(Dark ? "#F87171" : "#C62828");
            r["Success"] = Brush(Dark ? "#4ADE80" : "#15803D");
            r["SuccessSoft"] = Brush(Dark ? "#12301E" : "#DCFCE7");
            r["Warn"] = Brush(Dark ? "#FBBF24" : "#B45309");
            r["WarnSoft"] = Brush(Dark ? "#33270F" : "#FEF3C7");
            r["Logo"] = Brush("#0A0D12");

            using (Stream stream = typeof(Theme).Assembly.GetManifestResourceStream("GoodErpTimer.Styles.xaml"))
            {
                r.MergedDictionaries.Add((ResourceDictionary)XamlReader.Load(stream));
            }
        }

        private static SolidColorBrush Brush(string hex)
        {
            var brush = new SolidColorBrush((Color)ColorConverter.ConvertFromString(hex));
            brush.Freeze();
            return brush;
        }

        public static Brush Get(string key)
        {
            return (Brush)Application.Current.Resources[key];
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
        public string Task;
        public string Project;
        public double Elapsed;
        public double TodayCounted;
        public double TodayTarget;
        public string NowState;        // active / media / call / idle
        public string NowProgram;
        public bool Meeting;
        public bool Autostart;
    }

    /// <summary>The main window: Connect, Start, the running timer, Today, Right now, options.</summary>
    internal sealed class MainView
    {
        public const string NoProject = "No project";

        public Func<string, string, string, Task<string>> Connect;
        public Func<long, string, Task<string>> Start;
        public Action WantsTasks;
        public Action Pause;
        public Action Resume;
        public Action Stop;
        public Action<bool> MeetingChanged;
        public Action<bool> AutostartChanged;
        public Action OpenSite;
        public Action Disconnect;
        public Action Quit;

        private readonly Window window;
        private bool positioned;
        private bool switching;
        private bool rendering;
        private string entryState;
        private List<Dictionary<string, object>> tasks = new List<Dictionary<string, object>>();

        private T El<T>(string name) where T : class
        {
            return window.FindName(name) as T;
        }

        public MainView()
        {
            window = Theme.Load("MainWindow.xaml");
            window.MaxHeight = SystemParameters.WorkArea.Height - 24;
            El<Image>("LogoImage").Source = Theme.Logo();

            window.Closing += delegate(object s, System.ComponentModel.CancelEventArgs e)
            {
                e.Cancel = true;
                window.Hide();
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

            El<ComboBox>("ProjectBox").SelectionChanged += delegate { FillTasks(); };

            El<Button>("StartButton").Click += async delegate
            {
                var error = El<TextBlock>("StartError");
                var item = El<ComboBox>("TaskBox").SelectedItem as ComboBoxItem;
                if (item == null)
                {
                    ShowError(error, "Choose a task.");
                    return;
                }
                var button = El<Button>("StartButton");
                button.IsEnabled = false;
                string problem = Start == null ? "Not ready." : await Start((long)item.Tag, El<ComboBox>("ProjectBox").SelectedItem as string);
                button.IsEnabled = true;
                if (problem != null)
                {
                    ShowError(error, problem);
                    return;
                }
                error.Visibility = Visibility.Collapsed;
                switching = false;
            };

            El<Button>("PauseButton").Click += delegate
            {
                if (entryState == "paused")
                {
                    if (Resume != null) Resume();
                }
                else if (Pause != null)
                {
                    Pause();
                }
            };
            El<Button>("StopButton").Click += delegate { if (Stop != null) Stop(); };
            El<Button>("SwitchButton").Click += delegate
            {
                switching = true;
                if (WantsTasks != null) WantsTasks();
                El<Border>("StartCard").Visibility = Visibility.Visible;
                El<Button>("CancelSwitchButton").Visibility = Visibility.Visible;
                El<TextBlock>("StartTitle").Text = "Switch to another task";
            };
            El<Button>("CancelSwitchButton").Click += delegate
            {
                switching = false;
                El<Border>("StartCard").Visibility = Visibility.Collapsed;
            };

            El<CheckBox>("MeetingSwitch").Click += delegate
            {
                if (!rendering && MeetingChanged != null) MeetingChanged(El<CheckBox>("MeetingSwitch").IsChecked == true);
            };
            El<CheckBox>("AutostartSwitch").Click += delegate
            {
                if (!rendering && AutostartChanged != null) AutostartChanged(El<CheckBox>("AutostartSwitch").IsChecked == true);
            };
            El<Button>("OpenSiteButton").Click += delegate { if (OpenSite != null) OpenSite(); };
            El<Button>("DisconnectButton").Click += delegate
            {
                var answer = MessageBox.Show(window, "Disconnect this computer from goodERP? You can connect it again with a new code.",
                    "goodERP Timer", MessageBoxButton.OKCancel, MessageBoxImage.Question);
                if (answer == MessageBoxResult.OK && Disconnect != null) Disconnect();
            };
            El<Button>("QuitButton").Click += delegate { if (Quit != null) Quit(); };

            window.SizeChanged += delegate { Position(); };
        }

        private static void ShowError(TextBlock block, string text)
        {
            block.Text = text;
            block.Visibility = Visibility.Visible;
        }

        public bool IsVisible
        {
            get { return window.IsVisible; }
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
            if (window.IsVisible && window.IsActive)
            {
                window.Hide();
            }
            else
            {
                Show();
            }
        }

        /// <summary>Next to the clock, like Windows' own tray windows — once; after that where it was left.</summary>
        private void Position()
        {
            if (positioned || window.ActualHeight <= 0)
            {
                return;
            }
            Rect area = SystemParameters.WorkArea;
            window.Left = area.Right - window.ActualWidth - 12;
            window.Top = Math.Max(area.Top + 12, area.Bottom - window.ActualHeight - 12);
            positioned = true;
        }

        public void SetConnectDefaults(string server, string device)
        {
            El<TextBox>("ServerBox").Text = server;
            El<TextBox>("DeviceBox").Text = device;
        }

        public void SetTasks(List<Dictionary<string, object>> list, string lastProject)
        {
            tasks = list ?? new List<Dictionary<string, object>>();
            var projects = tasks.Select(t => Json.Str(t, "project") ?? NoProject).Distinct()
                .OrderBy(p => p == NoProject ? "~" : p, StringComparer.CurrentCultureIgnoreCase).ToList();
            var box = El<ComboBox>("ProjectBox");
            string current = box.SelectedItem as string;
            box.Items.Clear();
            foreach (string p in projects)
            {
                box.Items.Add(p);
            }
            string wanted = current ?? lastProject;
            int index = wanted == null ? -1 : projects.IndexOf(wanted);
            box.SelectedIndex = projects.Count == 0 ? -1 : Math.Max(0, index);
            if (projects.Count == 0)
            {
                ShowError(El<TextBlock>("StartError"), "There are no open tasks to time.");
            }
            FillTasks();
        }

        private void FillTasks()
        {
            string project = El<ComboBox>("ProjectBox").SelectedItem as string;
            var box = El<ComboBox>("TaskBox");
            box.Items.Clear();
            foreach (var t in tasks.Where(t => (Json.Str(t, "project") ?? NoProject) == project)
                .OrderBy(t => Json.Str(t, "title"), StringComparer.CurrentCultureIgnoreCase))
            {
                box.Items.Add(new ComboBoxItem { Content = Json.Str(t, "title") ?? "Untitled task", Tag = (long)Json.Num(t, "id", 0) });
            }
            if (box.Items.Count > 0)
            {
                box.SelectedIndex = 0;
            }
        }

        public void Render(ViewModel m)
        {
            rendering = true;
            try
            {
                entryState = m.EntryState;
                bool running = m.EntryState == "running";
                bool paused = m.EntryState == "paused";
                bool on = running || paused;
                if (!on)
                {
                    switching = false;
                }

                El<TextBlock>("UserLine").Text = m.Paired ? (m.User ?? "Connected") : "Not connected";
                SetPill(m);

                El<Border>("ConnectCard").Visibility = m.Paired ? Visibility.Collapsed : Visibility.Visible;
                El<Border>("TimerCard").Visibility = m.Paired && on ? Visibility.Visible : Visibility.Collapsed;
                El<Border>("StartCard").Visibility = m.Paired && (!on || switching) ? Visibility.Visible : Visibility.Collapsed;
                El<Button>("CancelSwitchButton").Visibility = switching && on ? Visibility.Visible : Visibility.Collapsed;
                if (!switching)
                {
                    El<TextBlock>("StartTitle").Text = "Start a timer";
                }
                El<Border>("TodayCard").Visibility = m.Paired ? Visibility.Visible : Visibility.Collapsed;
                El<Border>("NowCard").Visibility = m.Paired && running ? Visibility.Visible : Visibility.Collapsed;
                El<Border>("OptionsCard").Visibility = m.Paired ? Visibility.Visible : Visibility.Collapsed;
                El<Button>("DisconnectButton").Visibility = m.Paired ? Visibility.Visible : Visibility.Collapsed;

                if (on)
                {
                    El<TextBlock>("ClockText").Text = Times.Duration(m.Elapsed);
                    El<TextBlock>("TaskText").Text = m.Task ?? "Task";
                    El<TextBlock>("ProjectText").Text = m.Project ?? "No project";
                    El<TextBlock>("StateText").Text = running ? "Running" : "Paused";
                    El<TextBlock>("StateText").Foreground = Theme.Get(running ? "Success" : "Warn");
                    El<Border>("StatePill").Background = Theme.Get(running ? "SuccessSoft" : "WarnSoft");
                    El<Button>("PauseButton").Content = paused ? "Resume" : "Pause";
                }

                double done = m.TodayCounted + (on ? m.Elapsed : 0);
                El<TextBlock>("TodayText").Text = Hm(done) + (m.TodayTarget > 0 ? " of " + Hm(m.TodayTarget) : "");
                El<ProgressBar>("TodayBar").Value = m.TodayTarget > 0 ? Math.Min(1, done / m.TodayTarget) : 0;
                El<TextBlock>("LeftText").Text = m.TodayTarget <= 0 ? "" : done >= m.TodayTarget
                    ? "Today's hours are done."
                    : Hm(m.TodayTarget - done) + " left today";

                if (running)
                {
                    string state = m.NowState ?? "active";
                    string where = string.IsNullOrEmpty(m.NowProgram) ? "" : " in " + m.NowProgram;
                    string text = state == "call" ? "On a call" + where
                        : state == "media" ? "Video or audio playing" + where
                        : state == "idle" ? "No keyboard or mouse use"
                        : "Active" + where;
                    El<TextBlock>("NowText").Text = text;
                    El<System.Windows.Shapes.Ellipse>("NowDot").Fill = Theme.Get(state == "idle" ? "Warn" : state == "call" ? "Primary" : "Success");
                }

                El<CheckBox>("MeetingSwitch").IsChecked = m.Meeting;
                El<CheckBox>("MeetingSwitch").Visibility = running ? Visibility.Visible : Visibility.Collapsed;
                El<CheckBox>("AutostartSwitch").IsChecked = m.Autostart;
            }
            finally
            {
                rendering = false;
            }
        }

        private void SetPill(ViewModel m)
        {
            string text;
            string colour;
            if (!m.Paired)
            {
                text = "Not connected";
                colour = "Muted";
            }
            else if (!m.Online)
            {
                text = "Offline";
                colour = "Warn";
            }
            else if (m.EntryState == "running")
            {
                text = "Tracking";
                colour = "Success";
            }
            else if (m.EntryState == "paused")
            {
                text = "Paused";
                colour = "Warn";
            }
            else
            {
                text = "Ready";
                colour = "Muted";
            }
            El<TextBlock>("StatusText").Text = text;
            El<System.Windows.Shapes.Ellipse>("StatusDot").Fill = Theme.Get(colour);
        }

        private static string Hm(double seconds)
        {
            long s = (long)Math.Max(0, Math.Floor(seconds));
            return string.Format(CultureInfo.InvariantCulture, "{0}:{1:00}", s / 3600, (s / 60) % 60);
        }
    }

    /// <summary>The idle question, as a modern dialog.</summary>
    internal static class IdleDialog
    {
        public static Window Show(string title, string message, bool autoPaused, Action<string> answer)
        {
            Window window = Theme.Load("IdleWindow.xaml");
            ((TextBlock)window.FindName("TitleText")).Text = title;
            ((TextBlock)window.FindName("MessageText")).Text = message;
            var choices = (StackPanel)window.FindName("Choices");

            var options = autoPaused
                ? new[] { new[] { "resume", "Resume the timer", "PrimaryButton" }, new[] { "stop", "Stop the timer", "DangerButton" } }
                : new[]
                {
                    new[] { "keep", "Keep this time and continue", "PrimaryButton" },
                    new[] { "discard", "Discard the idle time and continue", "SecondaryButton" },
                    new[] { "meeting", "I was in a meeting or call (keep the time)", "SecondaryButton" },
                    new[] { "stop", "Stop the timer", "DangerButton" },
                };

            bool answered = false;
            foreach (string[] option in options)
            {
                string decision = option[0];
                var button = new Button
                {
                    Content = option[1],
                    Style = (Style)Application.Current.Resources[option[2]],
                    Margin = new Thickness(0, 0, 0, 8),
                };
                button.Click += delegate
                {
                    answered = true;
                    window.Close();
                    answer(decision);
                };
                choices.Children.Add(button);
            }

            window.Closed += delegate
            {
                if (!answered)
                {
                    answer(null);
                }
            };

            window.Show();
            window.Activate();
            return window;
        }
    }
}
