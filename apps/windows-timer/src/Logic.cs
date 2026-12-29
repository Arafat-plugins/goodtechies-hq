// Logic.cs — the goodERP Timer app's rules, with no Windows calls in them, so tests/SelfTest.cs can
// run them on any machine. C# 5: the app is compiled by the .NET Framework's own csc.exe, which
// every Windows 10/11 PC already has, so neither the build nor the people using it install anything.

using System;
using System.Collections;
using System.Collections.Generic;
using System.Globalization;
using System.Linq;
using System.Text;
using System.Text.RegularExpressions;
using System.Web.Script.Serialization;

namespace GoodErpTimer
{
    /// <summary>
    /// A program's name as goodERP stores it: letters, digits, spaces and . , &amp; + ( ) ' - _ only,
    /// starting with a letter or digit, at most 80 characters — the server's own pattern
    /// (HeartbeatRequest). Anything that could be a path or a window title (\ / :) never leaves the PC.
    /// </summary>
    public static class ProgramNames
    {
        private const string Allowed = " .,&+()'-_";

        /// <summary>Well-known programs whose file description is empty or unhelpful.</summary>
        private static readonly Dictionary<string, string> Known = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase)
        {
            { "chrome", "Google Chrome" },
            { "msedge", "Microsoft Edge" },
            { "firefox", "Firefox" },
            { "explorer", "File Explorer" },
            { "winword", "Microsoft Word" },
            { "excel", "Microsoft Excel" },
            { "powerpnt", "Microsoft PowerPoint" },
            { "outlook", "Microsoft Outlook" },
            { "olk", "Microsoft Outlook" },
            { "ms-teams", "Microsoft Teams" },
            { "teams", "Microsoft Teams" },
            { "zoom", "Zoom" },
            { "code", "Visual Studio Code" },
            { "whatsapp", "WhatsApp" },
            { "telegram", "Telegram" },
            { "photoshop", "Adobe Photoshop" },
            { "illustrator", "Adobe Illustrator" },
            { "acrobat", "Adobe Acrobat" },
            { "acrord32", "Adobe Acrobat Reader" },
            { "notepad", "Notepad" },
            { "windowsterminal", "Windows Terminal" },
            { "cmd", "Command Prompt" },
            { "powershell", "Windows PowerShell" },
            { "goodERP-Timer", "goodERP Timer" },
        };

        /// <summary>The name to send: a known name, else the file's description, else the process name.</summary>
        public static string For(string processName, string fileDescription)
        {
            string known;
            if (!string.IsNullOrEmpty(processName) && Known.TryGetValue(processName, out known))
            {
                return known;
            }

            string name = Sanitize(fileDescription);
            return name.Length > 0 ? name : Sanitize(processName);
        }

        public static string Sanitize(string raw)
        {
            if (string.IsNullOrEmpty(raw))
            {
                return "";
            }

            var sb = new StringBuilder(raw.Length);
            foreach (char c in raw)
            {
                sb.Append(char.IsLetterOrDigit(c) || Allowed.IndexOf(c) >= 0 ? c : ' ');
            }

            string s = Regex.Replace(sb.ToString(), "\\s+", " ").Trim();

            int start = 0;
            while (start < s.Length && !char.IsLetterOrDigit(s[start]))
            {
                start++;
            }
            s = s.Substring(start);

            if (s.EndsWith(".exe", StringComparison.OrdinalIgnoreCase))
            {
                s = s.Substring(0, s.Length - 4).TrimEnd();
            }

            if (s.Length > 80)
            {
                s = s.Substring(0, 80).TrimEnd();
            }

            return s;
        }
    }

    /// <summary>
    /// The website in front, as goodERP stores it: its name only (docs.google.com), never the rest of the address.
    /// The same rules as the extension's lib/sites.js and the server's SiteHost, which refuses anything else.
    /// A website is its name; the two other answers start with a space, which no name can.
    /// </summary>
    public static class Websites
    {
        public const string Private = " private";
        public const string BrowserPage = " browser_internal";

        private static readonly Regex Name = new Regex(@"^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$");
        private static readonly Regex Ip = new Regex(@"^(?:\d{1,3}\.){3}\d{1,3}$");

        /// <summary>
        /// "Page - Google Chrome (Incognito)": the browser's name with a word in brackets right after it, in any
        /// language. A profile's name comes after a dash, so it is not mistaken for one.
        /// </summary>
        private static readonly Regex PrivateFrame = new Regex(@"(?:Google Chrome|Microsoft\W{0,2}Edge|Brave)(?: Beta| Dev| Canary| Nightly)? ?[(\uFF08][^()\uFF08\uFF09]+[)\uFF09]\W?$");

        public static bool IsPrivate(string frame)
        {
            return frame != null && PrivateFrame.IsMatch(frame);
        }

        /// <summary>What the address box shows → a website's name, BrowserPage, or null when it is neither (words searched for).</summary>
        public static string Read(string address)
        {
            string s = (address ?? "").Trim();
            if (s.Length == 0)
            {
                return BrowserPage;
            }

            bool web = false;
            int slashes = s.IndexOf("://", StringComparison.Ordinal);
            int firstEnd = s.IndexOfAny(new[] { '/', '?', '#' });
            if (slashes > 0 && (firstEnd < 0 || slashes < firstEnd))
            {
                string scheme = s.Substring(0, slashes).ToLowerInvariant();
                if (scheme != "http" && scheme != "https")
                {
                    return BrowserPage;
                }
                web = true;
                s = s.Substring(slashes + 3);
            }
            else if (Regex.IsMatch(s, @"^[A-Za-z][A-Za-z0-9+.-]*:(?!\d)"))
            {
                // about:blank, view-source:…, or a file on the computer (C:/…).
                return BrowserPage;
            }

            int end = s.IndexOfAny(new[] { '/', '?', '#', '\\' });
            bool more = end >= 0;
            s = (more ? s.Substring(0, end) : s).ToLowerInvariant();
            s = s.Substring(s.LastIndexOf('@') + 1);

            string port = "";
            int colon = s.IndexOf(':');
            if (colon >= 0)
            {
                port = s.Substring(colon + 1);
                s = s.Substring(0, colon);
                if (!Regex.IsMatch(port, @"^\d{1,5}$"))
                {
                    return null;
                }
            }
            s = s.TrimEnd('.');
            if (s.StartsWith("www.", StringComparison.Ordinal))
            {
                s = s.Substring(4);
            }
            if (s.Any(c => c > 127))
            {
                try
                {
                    s = new System.Globalization.IdnMapping().GetAscii(s);
                }
                catch (ArgumentException)
                {
                    return null;
                }
            }

            bool local = s == "localhost" || Ip.IsMatch(s);
            // One word alone is a search, unless the address says it is a website.
            if (!Name.IsMatch(s) || (!local && !web && !more && s.IndexOf('.') < 0))
            {
                return null;
            }
            return local && port.Length > 0 ? s + ":" + port : s;
        }

        /// <summary>One website of a minute, the way the API takes it.</summary>
        public static Dictionary<string, object> Row(string site, int seconds)
        {
            bool named = !site.StartsWith(" ", StringComparison.Ordinal);
            return new Dictionary<string, object> { { "kind", named ? "site" : site.Trim() }, { "host", named ? site : "" }, { "seconds", seconds } };
        }
    }

    /// <summary>
    /// One minute's state, the extension's order (lib/classifier.js): any input → active; a locked
    /// screen → idle; a microphone in use or "I'm in a meeting" → call; sound playing → media; else idle.
    /// </summary>
    public static class Classifier
    {
        /// <summary>
        /// What a minute was. `present` is the quiet before idle begins (IdleClock.Begins) and `appWorking` a
        /// program at work with nobody typing (a render, an upload, a build): both are work, not idle.
        /// </summary>
        public static string State(bool hadInput, bool micInUse, bool manualMeeting, bool mediaPlaying, bool appWorking, bool present)
        {
            if (hadInput)
            {
                return "active";
            }
            if (manualMeeting || micInUse)
            {
                return "call";
            }
            if (mediaPlaying)
            {
                return "media";
            }
            return appWorking || present ? "active" : "idle";
        }

        public static string CallSource(string state, bool manualMeeting)
        {
            if (state != "call")
            {
                return null;
            }
            return manualMeeting ? "manual" : "detected";
        }

        /// <summary>
        /// A minute's programs or websites, longest first: at most 20, each and all together at most 60 seconds.
        /// An idle minute carries none, like the extension's sites.
        /// </summary>
        public static List<KeyValuePair<string, int>> Programs(string state, IDictionary<string, int> seconds)
        {
            var list = new List<KeyValuePair<string, int>>();
            if (state == "idle" || seconds == null)
            {
                return list;
            }

            int left = 60;
            foreach (var pair in seconds.Where(p => p.Value > 0 && p.Key.Length > 0).OrderByDescending(p => p.Value).ThenBy(p => p.Key, StringComparer.Ordinal).Take(20))
            {
                int s = Math.Min(Math.Min(pair.Value, 60), left);
                if (s <= 0)
                {
                    break;
                }
                list.Add(new KeyValuePair<string, int>(pair.Key, s));
                left -= s;
            }
            return list;
        }
    }

    /// <summary>
    /// When to take a screenshot (decision 13-11): one at a random moment of every 20 minutes. A moment
    /// that passes while the person is not working is not caught up on their return: a new one is drawn
    /// from what is left.
    /// </summary>
    public sealed class ShotClock
    {
        private readonly Func<double> random;
        private DateTime slotUtc = DateTime.MinValue;
        private DateTime dueUtc;
        private bool done;

        public ShotClock(Func<double> random)
        {
            this.random = random;
        }

        public bool Due(DateTime nowUtc, int slotMinutes, bool working)
        {
            long ticks = TimeSpan.FromMinutes(Math.Max(5, slotMinutes)).Ticks;
            var slot = new DateTime(nowUtc.Ticks - nowUtc.Ticks % ticks, DateTimeKind.Utc);
            if (slot != slotUtc)
            {
                slotUtc = slot;
                done = false;
                Draw(nowUtc, slot.AddTicks(ticks));
            }
            if (done || nowUtc < dueUtc)
            {
                return false;
            }
            if (!working)
            {
                Missed(nowUtc, slotMinutes);
                return false;
            }
            return true;
        }

        /// <summary>This stretch has its picture, or will not get one.</summary>
        public void Taken()
        {
            done = true;
        }

        /// <summary>It could not be taken now: another moment in the same stretch, at least half a minute away.</summary>
        public void Missed(DateTime nowUtc, int slotMinutes)
        {
            DateTime end = slotUtc.AddMinutes(Math.Max(5, slotMinutes));
            DateTime from = nowUtc.AddSeconds(30);
            if (from >= end)
            {
                done = true;
                return;
            }
            Draw(from, end);
        }

        private void Draw(DateTime from, DateTime end)
        {
            dueUtc = from.AddSeconds(random() * (end - from).TotalSeconds);
        }
    }

    /// <summary>
    /// The blur: a screen is shrunk to an eighth (more when Windows shows everything larger), so a program
    /// can be recognised and ordinary text cannot be read. The server refuses anything over 1000 × 600.
    /// </summary>
    public static class Blur
    {
        public const double Factor = 8;
        public const int MaxWidth = 1000;
        public const int MaxHeight = 600;

        /// <summary>The size one screen gets in the picture: { width, height }.</summary>
        public static int[] Size(int width, int height, double dpi)
        {
            double by = Factor * Math.Max(1, dpi / 96.0);
            return new[] { Math.Max(40, (int)Math.Round(width / by)), Math.Max(40, (int)Math.Round(height / by)) };
        }

        /// <summary>How much smaller several screens side by side must still get to fit: 1 or less.</summary>
        public static double Fit(int width, int height)
        {
            return Math.Min(1.0, Math.Min((double)MaxWidth / width, (double)MaxHeight / height));
        }
    }

    /// <summary>The idle clock (docs/extension-api.md §6): idle since the later of the last input and the last exemption.</summary>
    public static class IdleClock
    {
        public static DateTime IdleSince(DateTime lastInputUtc, DateTime lastExemptUtc)
        {
            return lastInputUtc > lastExemptUtc ? lastInputUtc : lastExemptUtc;
        }

        /// <summary>
        /// When idle time begins: `afterSeconds` (5 minutes) of nothing at all. The minutes before that are
        /// work, and the idle clock counts from here (the client, 23 Dec 2026: "idle time count hobe 5
        /// minute theke").
        /// </summary>
        public static DateTime Begins(DateTime quietSinceUtc, int afterSeconds)
        {
            return quietSinceUtc.AddSeconds(Math.Max(30, afterSeconds));
        }

        public static bool PromptDue(DateTime nowUtc, DateTime idleBeginsUtc, bool locked)
        {
            return !locked && nowUtc >= idleBeginsUtc;
        }
    }

    /// <summary>
    /// Is a program working by itself? Measured over half a minute, for the open programs and what they
    /// started: half a processor core kept busy, or a megabyte a second read, written or sent.
    /// </summary>
    public static class Workload
    {
        public const double BusyCore = 0.5;
        public const double BytesPerSecond = 1024 * 1024;

        public static bool IsWorking(double processorSeconds, double bytes, double elapsedSeconds)
        {
            return elapsedSeconds > 0
                && (processorSeconds / elapsedSeconds >= BusyCore || bytes / elapsedSeconds >= BytesPerSecond);
        }

        /// <summary>The processes `roots` started, however deep, with the roots themselves.</summary>
        public static HashSet<uint> Family(IEnumerable<uint> roots, IDictionary<uint, uint> parentOf)
        {
            var family = new HashSet<uint>(roots);
            bool grew = true;
            while (grew)
            {
                grew = false;
                foreach (var pair in parentOf)
                {
                    if (pair.Key != pair.Value && !family.Contains(pair.Key) && family.Contains(pair.Value))
                    {
                        family.Add(pair.Key);
                        grew = true;
                    }
                }
            }
            return family;
        }
    }

    /// <summary>Times as the server writes and reads them.</summary>
    public static class Times
    {
        public static DateTime MinuteStart(DateTime utc)
        {
            return new DateTime(utc.Year, utc.Month, utc.Day, utc.Hour, utc.Minute, 0, DateTimeKind.Utc);
        }

        public static string Iso(DateTime utc)
        {
            return utc.ToUniversalTime().ToString("yyyy-MM-dd'T'HH:mm:ss'Z'", CultureInfo.InvariantCulture);
        }

        public static DateTime? Parse(object value)
        {
            var s = value as string;
            DateTimeOffset parsed;
            if (string.IsNullOrEmpty(s) || !DateTimeOffset.TryParse(s, CultureInfo.InvariantCulture, DateTimeStyles.None, out parsed))
            {
                return null;
            }
            return parsed.UtcDateTime;
        }

        /// <summary>A time of day as people type it: "9", "9:30", "930", "2:15 pm", "14.15". Null when it is not one.</summary>
        public static TimeSpan? ClockTime(string text)
        {
            Match m = Regex.Match((text ?? "").Trim().ToLowerInvariant(), @"^(\d{1,2})(?:[:. ]?([0-5]\d))?\s*([ap])?\.?m?\.?$");
            if (!m.Success)
            {
                return null;
            }
            int hour = int.Parse(m.Groups[1].Value, CultureInfo.InvariantCulture);
            int minute = m.Groups[2].Success ? int.Parse(m.Groups[2].Value, CultureInfo.InvariantCulture) : 0;
            if (m.Groups[3].Success)
            {
                if (hour < 1 || hour > 12)
                {
                    return null;
                }
                hour = hour % 12 + (m.Groups[3].Value == "p" ? 12 : 0);
            }
            return hour > 23 ? (TimeSpan?)null : new TimeSpan(hour, minute, 0);
        }

        public static string Duration(double totalSeconds)
        {
            long s = (long)Math.Max(0, Math.Floor(totalSeconds));
            return string.Format(CultureInfo.InvariantCulture, "{0}:{1:00}:{2:00}", s / 3600, (s / 60) % 60, s % 60);
        }

        /// <summary>
        /// The running entry's elapsed seconds now: the server's figure at `server_time`, plus the
        /// time since, corrected by the clock offset — the one formula both clients use (§4).
        /// </summary>
        public static double Elapsed(double elapsedAtServer, bool running, DateTime serverTimeUtc, DateTime nowUtc, double offsetSeconds)
        {
            if (!running)
            {
                return elapsedAtServer;
            }
            return elapsedAtServer + Math.Max(0, (nowUtc.AddSeconds(offsetSeconds) - serverTimeUtc).TotalSeconds);
        }
    }

    /// <summary>JSON through the Framework's own JavaScriptSerializer, read as dictionaries.</summary>
    public static class Json
    {
        private static readonly JavaScriptSerializer Serializer = new JavaScriptSerializer { MaxJsonLength = 16 * 1024 * 1024 };

        public static string Write(object value)
        {
            return Serializer.Serialize(value);
        }

        public static Dictionary<string, object> Read(string text)
        {
            if (string.IsNullOrWhiteSpace(text))
            {
                return null;
            }
            try
            {
                return Serializer.DeserializeObject(text) as Dictionary<string, object>;
            }
            catch (ArgumentException)
            {
                return null;
            }
            catch (InvalidOperationException)
            {
                return null;
            }
        }

        public static Dictionary<string, object> Obj(Dictionary<string, object> d, string key)
        {
            object v;
            return d != null && d.TryGetValue(key, out v) ? v as Dictionary<string, object> : null;
        }

        public static string Str(Dictionary<string, object> d, string key)
        {
            object v;
            return d != null && d.TryGetValue(key, out v) && v != null ? Convert.ToString(v, CultureInfo.InvariantCulture) : null;
        }

        public static double Num(Dictionary<string, object> d, string key, double fallback)
        {
            object v;
            if (d == null || !d.TryGetValue(key, out v) || v == null)
            {
                return fallback;
            }
            double n;
            return double.TryParse(Convert.ToString(v, CultureInfo.InvariantCulture), NumberStyles.Float, CultureInfo.InvariantCulture, out n) ? n : fallback;
        }

        public static bool Bool(Dictionary<string, object> d, string key)
        {
            object v;
            return d != null && d.TryGetValue(key, out v) && v is bool && (bool)v;
        }

        public static List<Dictionary<string, object>> List(Dictionary<string, object> d, string key)
        {
            object v;
            var result = new List<Dictionary<string, object>>();
            if (d == null || !d.TryGetValue(key, out v) || v == null)
            {
                return result;
            }
            var items = v as IEnumerable;
            if (items == null || v is string)
            {
                return result;
            }
            foreach (object item in items)
            {
                var obj = item as Dictionary<string, object>;
                if (obj != null)
                {
                    result.Add(obj);
                }
            }
            return result;
        }
    }

    /// <summary>The samples waiting to be sent, per time entry, oldest first; at most 1440 per entry.</summary>
    public sealed class SampleQueue
    {
        public const int MaxPerEntry = 1440;
        public const int BatchSize = 120;

        private readonly Dictionary<string, List<Dictionary<string, object>>> byEntry = new Dictionary<string, List<Dictionary<string, object>>>();

        public void Add(long entryId, Dictionary<string, object> sample)
        {
            string key = entryId.ToString(CultureInfo.InvariantCulture);
            List<Dictionary<string, object>> list;
            if (!byEntry.TryGetValue(key, out list))
            {
                list = new List<Dictionary<string, object>>();
                byEntry[key] = list;
            }
            string minute = Json.Str(sample, "minute");
            list.RemoveAll(s => Json.Str(s, "minute") == minute);
            list.Add(sample);
            if (list.Count > MaxPerEntry)
            {
                list.RemoveRange(0, list.Count - MaxPerEntry);
            }
        }

        public IList<string> Entries()
        {
            return byEntry.Where(p => p.Value.Count > 0).Select(p => p.Key).ToList();
        }

        public List<Dictionary<string, object>> Batch(string entryId)
        {
            List<Dictionary<string, object>> list;
            return byEntry.TryGetValue(entryId, out list) ? list.Take(BatchSize).ToList() : new List<Dictionary<string, object>>();
        }

        public void Sent(string entryId, int count)
        {
            List<Dictionary<string, object>> list;
            if (byEntry.TryGetValue(entryId, out list))
            {
                list.RemoveRange(0, Math.Min(count, list.Count));
            }
        }

        public void Drop(string entryId)
        {
            byEntry.Remove(entryId);
        }

        public void Clear()
        {
            byEntry.Clear();
        }

        public int Count
        {
            get { return byEntry.Values.Sum(l => l.Count); }
        }

        public string Save()
        {
            return Json.Write(byEntry);
        }

        public void Load(string text)
        {
            byEntry.Clear();
            var d = Json.Read(text);
            if (d == null)
            {
                return;
            }
            foreach (var pair in d)
            {
                var items = new List<Dictionary<string, object>>();
                var list = pair.Value as IEnumerable;
                if (list != null)
                {
                    foreach (object item in list)
                    {
                        var obj = item as Dictionary<string, object>;
                        if (obj != null)
                        {
                            items.Add(obj);
                        }
                    }
                }
                byEntry[pair.Key] = items;
            }
        }
    }

    public static class Replaces
    {
        /// <summary>Whether a copy that is starting takes the running one's place: it is the newer of the two. A file with no version is from before 1.6.1.</summary>
        public static bool Running(string mine, string running)
        {
            Version a;
            Version b;
            return Version.TryParse(mine ?? "", out a) && (!Version.TryParse(running ?? "", out b) || a > b);
        }
    }

    /// <summary>
    /// The modern window's small rules (December 2026): a project's initials and colour, and short names.
    /// Here, not in Ui.cs, so SelfTest checks them.
    /// </summary>
    public static class Look
    {
        public const int Colours = 6;

        /// <summary>"Website redesign" → "WR", "Website" → "WE", nothing → "•".</summary>
        public static string Initials(string project)
        {
            var words = (project ?? "").Split(new[] { ' ', '-', '_', '.', '&', '+', '(', ')' }, StringSplitOptions.RemoveEmptyEntries)
                .Where(w => char.IsLetterOrDigit(w[0])).ToList();
            if (words.Count == 0)
            {
                return "\u2022";
            }
            string text = words.Count == 1
                ? words[0].Substring(0, Math.Min(2, words[0].Length))
                : words[0].Substring(0, 1) + words[1].Substring(0, 1);
            return text.ToUpper(CultureInfo.InvariantCulture);
        }

        /// <summary>Percent of the day's target, whole numbers, 0 with no target.</summary>
        public static int Percent(double done, double target)
        {
            if (target <= 0)
            {
                return 0;
            }
            return (int)Math.Floor(Math.Max(0, done) * 100 / target);
        }

        /// <summary>At most `max` characters, the last one an ellipsis when it was longer.</summary>
        public static string Short(string text, int max)
        {
            text = (text ?? "").Trim();
            return text.Length <= max ? text : text.Substring(0, max - 1).TrimEnd() + "\u2026";
        }
    }

    /// <summary>
    /// One colour per project in the task pills, given in name order after a Reset, so projects next
    /// to each other differ (six colours repeat past six projects).
    /// </summary>
    public sealed class ProjectColours
    {
        private readonly Dictionary<string, int> map = new Dictionary<string, int>(StringComparer.CurrentCultureIgnoreCase);

        public void Reset(IEnumerable<string> names)
        {
            map.Clear();
            foreach (string name in names.Select(n => n ?? "").Distinct(StringComparer.CurrentCultureIgnoreCase)
                .OrderBy(n => n, StringComparer.CurrentCultureIgnoreCase))
            {
                Index(name);
            }
        }

        public int Index(string name)
        {
            string key = name ?? "";
            int index;
            if (!map.TryGetValue(key, out index))
            {
                index = map.Count % Look.Colours;
                map[key] = index;
            }
            return index;
        }
    }
}
