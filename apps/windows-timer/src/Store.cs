// Store.cs — what the app keeps between starts, in %APPDATA%\goodERP Timer\:
//   settings.json  the server, this install's id, the device name, the last project, and the
//                  sign-in token encrypted for this Windows user only (DPAPI) — never in plain text
//   queue.json     minute samples not yet sent (an outage survives a restart)
// and "Start with Windows" in the user's own Run key (no administrator rights).

using System;
using System.Collections.Generic;
using System.IO;
using System.Security.Cryptography;
using System.Text;
using Microsoft.Win32;

namespace GoodErpTimer
{
    internal sealed class Store
    {
        public const string DefaultServer = "https://erp.goodtechies.com";
        private const string RunKey = @"Software\Microsoft\Windows\CurrentVersion\Run";
        private const string RunValue = "goodERP Timer";
        private static readonly byte[] Entropy = Encoding.UTF8.GetBytes("goodERP Timer token v1");

        private readonly string folder;

        public string Server;
        public string Token;
        public string InstallUuid;
        public string DeviceName;
        public string LastProject;
        public string UserName;

        /// <summary>The person was told that website names are recorded (1.7.0). Asked for once.</summary>
        public bool ToldWebsites;

        public Store()
        {
            folder = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ApplicationData), "goodERP Timer");
            Directory.CreateDirectory(folder);
            Load();
        }

        private string SettingsPath
        {
            get { return Path.Combine(folder, "settings.json"); }
        }

        private string QueuePath
        {
            get { return Path.Combine(folder, "queue.json"); }
        }

        public bool Paired
        {
            get { return !string.IsNullOrEmpty(Token); }
        }

        private void Load()
        {
            Dictionary<string, object> d = null;
            try
            {
                if (File.Exists(SettingsPath))
                {
                    d = Json.Read(File.ReadAllText(SettingsPath, Encoding.UTF8));
                }
            }
            catch (IOException)
            {
                d = null;
            }

            Server = Json.Str(d, "server") ?? DefaultServer;
            InstallUuid = Json.Str(d, "install_uuid") ?? Guid.NewGuid().ToString();
            DeviceName = Json.Str(d, "device_name") ?? ("Windows on " + Environment.MachineName);
            LastProject = Json.Str(d, "last_project");
            UserName = Json.Str(d, "user_name");
            ToldWebsites = Json.Str(d, "told_websites") == "yes";
            Token = Unprotect(Json.Str(d, "token"));
        }

        public void Save()
        {
            var d = new Dictionary<string, object>
            {
                { "server", Server },
                { "install_uuid", InstallUuid },
                { "device_name", DeviceName },
                { "last_project", LastProject },
                { "user_name", UserName },
                { "told_websites", ToldWebsites ? "yes" : null },
                { "token", Protect(Token) },
            };
            WriteAtomically(SettingsPath, Json.Write(d));
        }

        public void SaveQueue(SampleQueue queue)
        {
            WriteAtomically(QueuePath, queue.Save());
        }

        public void LoadQueue(SampleQueue queue)
        {
            try
            {
                if (File.Exists(QueuePath))
                {
                    queue.Load(File.ReadAllText(QueuePath, Encoding.UTF8));
                }
            }
            catch (IOException)
            {
                // An unreadable queue is an empty one.
            }
        }

        private static void WriteAtomically(string path, string text)
        {
            try
            {
                string temp = path + ".tmp";
                File.WriteAllText(temp, text, Encoding.UTF8);
                if (File.Exists(path))
                {
                    File.Replace(temp, path, null);
                }
                else
                {
                    File.Move(temp, path);
                }
            }
            catch (IOException)
            {
                // Next minute tries again.
            }
            catch (UnauthorizedAccessException)
            {
            }
        }

        private static string Protect(string token)
        {
            if (string.IsNullOrEmpty(token))
            {
                return null;
            }
            byte[] sealedBytes = ProtectedData.Protect(Encoding.UTF8.GetBytes(token), Entropy, DataProtectionScope.CurrentUser);
            return Convert.ToBase64String(sealedBytes);
        }

        private static string Unprotect(string stored)
        {
            if (string.IsNullOrEmpty(stored))
            {
                return null;
            }
            try
            {
                byte[] plain = ProtectedData.Unprotect(Convert.FromBase64String(stored), Entropy, DataProtectionScope.CurrentUser);
                return Encoding.UTF8.GetString(plain);
            }
            catch (CryptographicException)
            {
                return null;
            }
            catch (FormatException)
            {
                return null;
            }
        }

        // ------------------------------------------------------------------ start with Windows

        /// <summary>A new version is a new file: Windows has to start this one from now on, not the one it was told about before.</summary>
        public static void FollowFileName()
        {
            if (StartsWithWindows)
            {
                StartsWithWindows = true;
            }
        }

        public static bool StartsWithWindows
        {
            get
            {
                using (RegistryKey key = Registry.CurrentUser.OpenSubKey(RunKey))
                {
                    return key != null && key.GetValue(RunValue) != null;
                }
            }
            set
            {
                using (RegistryKey key = Registry.CurrentUser.CreateSubKey(RunKey))
                {
                    if (key == null)
                    {
                        return;
                    }
                    if (value)
                    {
                        key.SetValue(RunValue, "\"" + System.Windows.Forms.Application.ExecutablePath + "\"");
                    }
                    else
                    {
                        key.DeleteValue(RunValue, false);
                    }
                }
            }
        }
    }
}
