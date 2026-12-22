// Activity.cs — what Windows can tell the timer, read once a second while it runs:
//   * the PROGRAM in front (its name only — never the window's title, a file or a path)
//   * when the keyboard or mouse was last used
//   * whether sound is playing (a video, a call) — the default speaker's level
//   * whether any program is using the microphone right now (a call in Zoom, Teams, WhatsApp…)
// Every reading is best-effort: a failure reads as "not known" and never stops the timer.

using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Runtime.InteropServices;
using System.Text;
using Microsoft.Win32;

namespace GoodErpTimer
{
    internal static class Activity
    {
        // ------------------------------------------------------------------ the program in front

        [DllImport("user32.dll")]
        private static extern IntPtr GetForegroundWindow();

        [DllImport("user32.dll")]
        private static extern uint GetWindowThreadProcessId(IntPtr hWnd, out uint processId);

        private delegate bool EnumWindowsProc(IntPtr hWnd, IntPtr lParam);

        [DllImport("user32.dll")]
        private static extern bool EnumChildWindows(IntPtr parent, EnumWindowsProc callback, IntPtr lParam);

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern IntPtr OpenProcess(uint access, bool inherit, uint processId);

        [DllImport("kernel32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
        private static extern bool QueryFullProcessImageName(IntPtr process, uint flags, StringBuilder name, ref uint size);

        [DllImport("kernel32.dll")]
        private static extern bool CloseHandle(IntPtr handle);

        private const uint ProcessQueryLimitedInformation = 0x1000;

        /// <summary>Program name per process id, so a process is looked up once, not every second.</summary>
        private static readonly Dictionary<uint, string> NameByPid = new Dictionary<uint, string>();

        /// <summary>The name of the program in front, or "" when Windows will not say.</summary>
        public static string ForegroundProgram()
        {
            try
            {
                IntPtr window = GetForegroundWindow();
                if (window == IntPtr.Zero)
                {
                    return "";
                }
                uint pid;
                GetWindowThreadProcessId(window, out pid);
                if (pid == 0)
                {
                    return "";
                }

                string name = NameOf(pid);

                // A Store app (Calculator, Photos, Mail…) runs inside ApplicationFrameHost; the real
                // program is the child window that belongs to another process.
                if (name == "ApplicationFrameHost" || name == "Application Frame Host")
                {
                    uint inner = 0;
                    EnumChildWindows(window, delegate(IntPtr child, IntPtr unused)
                    {
                        uint childPid;
                        GetWindowThreadProcessId(child, out childPid);
                        if (childPid != 0 && childPid != pid)
                        {
                            inner = childPid;
                            return false;
                        }
                        return true;
                    }, IntPtr.Zero);
                    if (inner != 0)
                    {
                        name = NameOf(inner);
                    }
                }

                return name;
            }
            catch (Exception)
            {
                return "";
            }
        }

        private static string NameOf(uint pid)
        {
            string cached;
            if (NameByPid.TryGetValue(pid, out cached))
            {
                return cached;
            }

            string processName = "";
            string description = "";
            try
            {
                using (Process process = Process.GetProcessById((int)pid))
                {
                    processName = process.ProcessName;
                }
            }
            catch (Exception)
            {
                // Gone already, or not ours to look at.
            }

            string path = ImagePath(pid);
            if (path != null)
            {
                try
                {
                    description = FileVersionInfo.GetVersionInfo(path).FileDescription ?? "";
                }
                catch (Exception)
                {
                    description = "";
                }
            }

            string name = processName == "ApplicationFrameHost" ? processName : ProgramNames.For(processName, description);
            if (NameByPid.Count > 500)
            {
                NameByPid.Clear();
            }
            NameByPid[pid] = name;
            return name;
        }

        /// <summary>The program file's path — read here to find its description, and never sent.</summary>
        private static string ImagePath(uint pid)
        {
            IntPtr handle = OpenProcess(ProcessQueryLimitedInformation, false, pid);
            if (handle == IntPtr.Zero)
            {
                return null;
            }
            try
            {
                var buffer = new StringBuilder(1024);
                uint size = (uint)buffer.Capacity;
                return QueryFullProcessImageName(handle, 0, buffer, ref size) ? buffer.ToString() : null;
            }
            finally
            {
                CloseHandle(handle);
            }
        }

        // ------------------------------------------------------------------ keyboard and mouse

        [StructLayout(LayoutKind.Sequential)]
        private struct LastInputInfo
        {
            public uint Size;
            public uint Time;
        }

        [DllImport("user32.dll")]
        private static extern bool GetLastInputInfo(ref LastInputInfo info);

        /// <summary>Seconds since the keyboard or mouse was last used, anywhere on this PC.</summary>
        public static double SecondsSinceInput()
        {
            var info = new LastInputInfo();
            info.Size = (uint)Marshal.SizeOf(typeof(LastInputInfo));
            if (!GetLastInputInfo(ref info))
            {
                return 0;
            }
            uint now = unchecked((uint)Environment.TickCount);
            return unchecked(now - info.Time) / 1000.0;
        }

        // ------------------------------------------------------------------ sound playing

        [ComImport, Guid("BCDE0395-E52F-467C-8E3D-C4579291692E")]
        private class MMDeviceEnumeratorComObject
        {
        }

        [ComImport, Guid("A95664D2-9614-4F35-A746-DE8DB63617E6"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
        private interface IMMDeviceEnumerator
        {
            [PreserveSig]
            int EnumAudioEndpoints(int dataFlow, int stateMask, out IntPtr devices);

            [PreserveSig]
            int GetDefaultAudioEndpoint(int dataFlow, int role, out IMMDevice endpoint);
        }

        [ComImport, Guid("D666063F-1587-4E43-81F1-B948E807363F"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
        private interface IMMDevice
        {
            [PreserveSig]
            int Activate(ref Guid iid, int context, IntPtr parameters, [MarshalAs(UnmanagedType.IUnknown)] out object instance);
        }

        [ComImport, Guid("C02216F6-8C67-4B5B-9D00-D008E73E0064"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
        private interface IAudioMeterInformation
        {
            [PreserveSig]
            int GetPeakValue(out float peak);
        }

        private static IAudioMeterInformation meter;
        private static DateTime meterTried = DateTime.MinValue;

        /// <summary>Whether the default speaker is playing anything right now (a video, music, a call).</summary>
        public static bool AudioPlaying()
        {
            try
            {
                if (meter == null)
                {
                    // Try again at most once a minute: a PC with no sound device stays quiet cheaply.
                    if ((DateTime.UtcNow - meterTried).TotalSeconds < 60)
                    {
                        return false;
                    }
                    meterTried = DateTime.UtcNow;
                    var enumerator = (IMMDeviceEnumerator)new MMDeviceEnumeratorComObject();
                    IMMDevice device;
                    if (enumerator.GetDefaultAudioEndpoint(0 /* render */, 1 /* multimedia */, out device) != 0 || device == null)
                    {
                        return false;
                    }
                    Guid iid = typeof(IAudioMeterInformation).GUID;
                    object instance;
                    if (device.Activate(ref iid, 23 /* CLSCTX_ALL */, IntPtr.Zero, out instance) != 0)
                    {
                        return false;
                    }
                    meter = instance as IAudioMeterInformation;
                    if (meter == null)
                    {
                        return false;
                    }
                }
                float peak;
                if (meter.GetPeakValue(out peak) != 0)
                {
                    meter = null;
                    return false;
                }
                return peak > 0.01f;
            }
            catch (Exception)
            {
                // The speaker changed (headphones plugged in): find it again next time.
                meter = null;
                return false;
            }
        }

        // ------------------------------------------------------------------ microphone in use

        private const string MicrophoneStore = @"Software\Microsoft\Windows\CurrentVersion\CapabilityAccessManager\ConsentStore\microphone";

        /// <summary>
        /// Whether any program is using the microphone right now. Windows keeps, per program, when it
        /// last started and stopped using it (the source of the microphone icon on the taskbar); a
        /// start with no stop yet means "in use now". Only the yes/no is used — never which program.
        /// </summary>
        public static bool MicrophoneInUse()
        {
            try
            {
                using (RegistryKey root = Registry.CurrentUser.OpenSubKey(MicrophoneStore))
                {
                    return root != null && AnyInUse(root, 0);
                }
            }
            catch (Exception)
            {
                return false;
            }
        }

        private static bool AnyInUse(RegistryKey key, int depth)
        {
            object start = key.GetValue("LastUsedTimeStart");
            object stop = key.GetValue("LastUsedTimeStop");
            if (start is long && stop is long && (long)start > 0 && (long)stop == 0)
            {
                return true;
            }
            if (depth > 1)
            {
                return false;
            }
            foreach (string name in key.GetSubKeyNames())
            {
                using (RegistryKey child = key.OpenSubKey(name))
                {
                    if (child != null && AnyInUse(child, depth + 1))
                    {
                        return true;
                    }
                }
            }
            return false;
        }
    }
}
