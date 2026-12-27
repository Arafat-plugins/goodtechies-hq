// Program.cs — one goodERP Timer per Windows user; a second start just exits.

using System;
using System.Diagnostics;
using System.Threading;
using System.Windows.Forms;

namespace GoodErpTimer
{
    internal static class Program
    {
        [STAThread]
        private static void Main()
        {
            bool first;
            string name = "Local\\goodERP-Timer-" + Environment.UserName;
            using (var mutex = new Mutex(true, name, out first))
            using (var wake = new EventWaitHandle(false, EventResetMode.AutoReset, name + "-show"))
            {
                if (!first && OldCopy.Quit())
                {
                    try
                    {
                        first = mutex.WaitOne(5000);
                    }
                    catch (AbandonedMutexException)
                    {
                        first = true; // the old copy went without giving it back; it is ours now
                    }
                }
                if (!first)
                {
                    // Already running: open its window instead of starting a second copy.
                    wake.Set();
                    return;
                }
                Application.EnableVisualStyles();
                Application.SetCompatibleTextRenderingDefault(false);

                // The window is WPF (Ui.cs); the tray icon is WinForms' NotifyIcon, which runs happily
                // on WPF's message loop. The app lives until Quit, not until a window closes.
                var app = new System.Windows.Application { ShutdownMode = System.Windows.ShutdownMode.OnExplicitShutdown };

                // Anything unexpected is written to %APPDATA%\goodERP Timer\error.log — the file
                // an administrator asks for — and the app says so instead of vanishing.
                AppDomain.CurrentDomain.UnhandledException += delegate(object s, UnhandledExceptionEventArgs e) { Crash.Log(e.ExceptionObject as Exception); };
                app.DispatcherUnhandledException += delegate(object s, System.Windows.Threading.DispatcherUnhandledExceptionEventArgs e)
                {
                    Crash.Log(e.Exception);
                    e.Handled = true;
                };

                TrayApp tray;
                try
                {
                    Theme.Apply(app);
                    Store.FollowFileName();
                    tray = new TrayApp();
                }
                catch (Exception e)
                {
                    Crash.Log(e);
                    MessageBox.Show("goodERP Timer could not start. Details are in " + Crash.PathText + ".", "goodERP Timer", MessageBoxButtons.OK, MessageBoxIcon.Error);
                    return;
                }

                // A second start (double-clicking the exe again) asks this copy to show its window.
                var listener = new Thread(delegate()
                {
                    while (wake.WaitOne())
                    {
                        app.Dispatcher.BeginInvoke(new Action(tray.ShowWindow));
                    }
                });
                listener.IsBackground = true;
                listener.Start();

                app.Run();
                GC.KeepAlive(tray);
                GC.KeepAlive(mutex);
            }
        }
    }

    /// <summary>
    /// Each version is a file of its own (goodERP-Timer-1.6.2.exe), so a new one is opened while the old one
    /// still sits by the clock. The newer takes over; the timer itself runs on the server and goes on.
    /// </summary>
    internal static class OldCopy
    {
        public static bool Quit()
        {
            bool quit = false;
            using (Process me = Process.GetCurrentProcess())
            {
                foreach (Process other in Process.GetProcesses())
                {
                    using (other)
                    {
                        try
                        {
                            if (other.Id == me.Id || other.SessionId != me.SessionId || !other.ProcessName.StartsWith("goodERP-Timer", StringComparison.OrdinalIgnoreCase)
                                || !Replaces.Running(Api.Version, other.MainModule.FileVersionInfo.FileVersion))
                            {
                                continue;
                            }
                            other.Kill();
                            quit |= other.WaitForExit(5000);
                        }
                        catch (Exception e)
                        {
                            Crash.Log(e);
                        }
                    }
                }
            }
            return quit;
        }
    }

    internal static class Crash
    {
        public static string PathText
        {
            get { return System.IO.Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ApplicationData), "goodERP Timer", "error.log"); }
        }

        public static void Log(Exception e)
        {
            try
            {
                System.IO.Directory.CreateDirectory(System.IO.Path.GetDirectoryName(PathText));
                System.IO.File.AppendAllText(PathText, DateTime.Now.ToString("u") + "  " + (e == null ? "unknown error" : e.ToString()) + Environment.NewLine + Environment.NewLine);
            }
            catch (Exception)
            {
                // Nowhere to write: nothing more to do.
            }
        }
    }
}
