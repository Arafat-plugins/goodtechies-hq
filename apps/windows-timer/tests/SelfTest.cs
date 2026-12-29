// SelfTest.cs — the app's rules (src/Logic.cs), checked without Windows calls. Built and run by
// build.cmd before the app itself; a failure stops the build.

using System;
using System.Collections.Generic;
using System.Linq;
using GoodErpTimer;

internal static class SelfTest
{
    private static int failures;
    private static int passes;

    private static void Check(bool ok, string what)
    {
        if (ok)
        {
            passes++;
        }
        else
        {
            failures++;
            Console.WriteLine("FAIL " + what);
        }
    }

    private static void Equal(object expected, object actual, string what)
    {
        Check(Equals(expected, actual), what + " (expected " + expected + ", got " + actual + ")");
    }

    private static int Main()
    {
        // ---- program names: what may leave the PC
        Equal("Google Chrome", ProgramNames.For("chrome", "Google Chrome"), "known name");
        Equal("Microsoft Word", ProgramNames.For("WINWORD", ""), "known name, any case");
        Equal("Adobe Photoshop 2025", ProgramNames.For("Photoshop2025", "Adobe Photoshop 2025"), "file description");
        Equal("someapp", ProgramNames.For("someapp", null), "process name when there is no description");
        Equal("C Program Files Secret app", ProgramNames.Sanitize("C:\\Program Files\\Secret\\app.exe"), "a path loses its separators");
        Equal("Inbox salary review", ProgramNames.Sanitize("Inbox: salary review"), "no colon");
        Equal("app", ProgramNames.Sanitize("app.exe"), ".exe dropped");
        Equal("", ProgramNames.Sanitize("   "), "blank");
        Equal("", ProgramNames.Sanitize("\\\\:"), "nothing left");
        Equal(80, ProgramNames.Sanitize(new string('a', 200)).Length, "80 characters at most");
        Equal("Zoom", ProgramNames.Sanitize("-- Zoom"), "starts with a letter or digit");
        Equal("Café Notes", ProgramNames.Sanitize("Café Notes"), "letters beyond ASCII stay");

        // The server's own pattern, the last word on what is accepted.
        var serverPattern = new System.Text.RegularExpressions.Regex("^[\\p{L}\\p{N}][\\p{L}\\p{N} .,&+()'\\-_]{0,79}$");
        foreach (string raw in new[] { "C:\\x\\y.exe", "a/b", "Title: x", "  ", "Microsoft® Word", "Zoom™ Workplace", "1Password 8", "R&D (beta)", "it's" })
        {
            string clean = ProgramNames.Sanitize(raw);
            Check(clean.Length == 0 || serverPattern.IsMatch(clean), "server accepts \"" + clean + "\" from \"" + raw + "\"");
        }

        // ---- the minute's state: the extension's order
        Equal("active", Classifier.State(true, true, true, true, true, true), "input wins");
        Equal("call", Classifier.State(false, true, false, false, false, true), "microphone in use is a call");
        Equal("call", Classifier.State(false, false, true, false, false, false), "a meeting is a call");
        Equal("media", Classifier.State(false, false, false, true, false, false), "a video or sound is media");
        Equal("active", Classifier.State(false, false, false, false, true, false), "a program at work is not idle");
        Equal("active", Classifier.State(false, false, false, false, false, true), "the first five quiet minutes are work");
        Equal("idle", Classifier.State(false, false, false, false, false, false), "nothing at all is idle");
        Equal("manual", Classifier.CallSource("call", true), "manual meeting");
        Equal("detected", Classifier.CallSource("call", false), "detected call");
        Equal(null, Classifier.CallSource("active", false), "no call source unless a call");

        // ---- a minute's programs
        var secs = new Dictionary<string, int> { { "Word", 40 }, { "Chrome", 30 }, { "Zoom", 5 } };
        var programs = Classifier.Programs("active", secs);
        Equal(60, programs.Sum(p => p.Value), "never more than 60 seconds a minute");
        Equal("Word", programs[0].Key, "longest first");
        Equal(0, Classifier.Programs("idle", secs).Count, "an idle minute carries no programs");
        var many = Enumerable.Range(1, 30).ToDictionary(i => "P" + i, i => 2);
        Equal(20, Classifier.Programs("active", many).Count, "at most 20 programs");

        // ---- the website in front: its name, and nothing else of the address
        Equal("example.com", Websites.Read("example.com/secret/path?q=1"), "Chrome's short address");
        Equal("example.org", Websites.Read("https://www.example.org/a?b=c#d"), "Edge's full address, no www");
        Equal("docs.google.com", Websites.Read("Docs.Google.com"), "lower case");
        Equal("example.com", Websites.Read("https://me:secret@example.com:8443/x"), "never a password or a port");
        Equal("example.com", Websites.Read("example.com?next=https://other.com/"), "an address inside an address");
        Equal("localhost:8000", Websites.Read("localhost:8000/admin"), "a local site keeps its port");
        Equal("192.168.0.1:81", Websites.Read("http://192.168.0.1:81/"), "and so does an IP address");
        Equal("intranet", Websites.Read("http://intranet/"), "one word is a website when the address says so");
        Equal("xn--bcher-kva.example", Websites.Read("https://b\u00FCcher.example/"), "other alphabets as the server takes them");
        Equal(null, Websites.Read("salary review"), "searched words are not sent");
        Equal(null, Websites.Read("salary"), "nor is one word");
        Equal(null, Websites.Read("my_site.example.com/x"), "a name the server refuses is not sent");
        Equal(null, Websites.Read("https://[::1]/"), "nor an IPv6 address");
        foreach (string own in new[] { "", "chrome://settings", "edge://newtab/", "about:blank", "file:///C:/Payroll.pdf", "C:/Users/me/Payroll.html", "chrome-extension://abc/x.html", "view-source:https://example.com" })
        {
            Equal(Websites.BrowserPage, Websites.Read(own), "the browser's own page: " + own);
        }
        Check(Websites.IsPrivate("Bank - Google Chrome (Incognito)") && Websites.IsPrivate("Bank - Google Chrome (Inkognito)"), "a private Chrome window, in any language");
        Check(Websites.IsPrivate("Bank - Microsoft\u200B Edge (InPrivate)") && Websites.IsPrivate("Bank - Brave (Private)"), "a private Edge and Brave window");
        Check(!Websites.IsPrivate("Sales (2026) - Google Chrome") && !Websites.IsPrivate("Sales - Google Chrome - Work (GoodTechies)"), "a page or a profile with brackets is not");
        Equal("site docs.google.com 40", string.Join(" ", Websites.Row("docs.google.com", 40).Values), "a website for the API");
        Equal("private  5", string.Join(" ", Websites.Row(Websites.Private, 5).Values), "a private window has no name");

        // ---- the idle clock
        var t0 = new DateTime(2026, 12, 22, 9, 0, 0, DateTimeKind.Utc);
        Equal(t0.AddMinutes(1), IdleClock.IdleSince(t0, t0.AddMinutes(1)), "an exemption pushes idle later");
        Equal(t0.AddMinutes(5), IdleClock.Begins(t0, 300), "idle begins after five minutes");
        Equal(t0.AddSeconds(30), IdleClock.Begins(t0, 0), "a broken setting never means at once");
        Check(IdleClock.PromptDue(t0.AddMinutes(5), IdleClock.Begins(t0, 300), false), "asked at five minutes");
        Check(!IdleClock.PromptDue(t0.AddSeconds(299), IdleClock.Begins(t0, 300), false), "not before");
        Check(!IdleClock.PromptDue(t0.AddMinutes(10), IdleClock.Begins(t0, 300), true), "never while locked");

        // ---- a program at work
        Check(Workload.IsWorking(15, 0, 30), "half a core for half a minute");
        Check(!Workload.IsWorking(5, 1024 * 1024, 30), "a quiet program");
        Check(Workload.IsWorking(0, 40.0 * 1024 * 1024, 30), "an upload");
        Check(!Workload.IsWorking(5, 0, 0), "nothing measured yet");
        var family = Workload.Family(new uint[] { 10 }, new Dictionary<uint, uint> { { 10, 1 }, { 11, 10 }, { 12, 11 }, { 20, 1 }, { 1, 1 } });
        Equal("10,11,12", string.Join(",", family.OrderBy(x => x)), "a program and what it started, not its neighbours");

        // ---- times
        Equal("2026-12-22T09:00:00Z", Times.Iso(t0.AddSeconds(59).AddMilliseconds(999).AddSeconds(-59.999)), "ISO UTC");
        Equal(t0, Times.MinuteStart(t0.AddSeconds(42)), "minute start");
        Equal(t0.AddHours(-6), Times.Parse("2026-12-22T09:00:00+06:00").Value, "offset parsed to UTC");
        Equal("1:02:03", Times.Duration(3723), "duration");
        Equal(100.0, Times.Elapsed(100, false, t0, t0.AddMinutes(5), 0), "paused: no growth");
        Equal(160.0, Times.Elapsed(100, true, t0, t0.AddSeconds(60), 0), "running: grows");
        Equal(170.0, Times.Elapsed(100, true, t0, t0.AddSeconds(60), 10), "clock offset applied");

        // ---- the queue
        var q = new SampleQueue();
        for (int i = 0; i < 130; i++)
        {
            q.Add(7, new Dictionary<string, object> { { "minute", "m" + i }, { "state", "active" } });
        }
        q.Add(7, new Dictionary<string, object> { { "minute", "m3" }, { "state", "call" } });
        Equal(130, q.Count, "a minute is replaced, not doubled");
        Equal(120, q.Batch("7").Count, "batches of 120");
        q.Sent("7", 120);
        Equal(10, q.Count, "sent samples leave");
        var copy = new SampleQueue();
        copy.Load(q.Save());
        Equal(10, copy.Count, "the queue survives a restart");
        copy.Drop("7");
        Equal(0, copy.Count, "drop");

        // ---- JSON
        var d = Json.Read("{\"running\":{\"id\":41,\"state\":\"running\",\"elapsed_seconds\":12.5},\"activity\":{\"desktop_alive\":true},\"tasks\":[{\"id\":1},{\"id\":2}]}");
        Equal(41.0, Json.Num(Json.Obj(d, "running"), "id", 0), "number");
        Equal("running", Json.Str(Json.Obj(d, "running"), "state"), "string");
        Check(Json.Bool(Json.Obj(d, "activity"), "desktop_alive"), "bool");
        Equal(2, Json.List(d, "tasks").Count, "list");
        Check(Json.Read("not json") == null, "bad JSON is null, not an exception");

        // ---- a typed time of day (Add time)
        Equal(new TimeSpan(9, 0, 0), Times.ClockTime("9"), "9");
        Equal(new TimeSpan(9, 30, 0), Times.ClockTime(" 9:30 "), "9:30");
        Equal(new TimeSpan(9, 30, 0), Times.ClockTime("930"), "930");
        Equal(new TimeSpan(14, 15, 0), Times.ClockTime("14.15"), "14.15");
        Equal(new TimeSpan(14, 15, 0), Times.ClockTime("2:15 PM"), "2:15 PM");
        Equal(new TimeSpan(0, 5, 0), Times.ClockTime("12:05 am"), "12:05 am");
        Equal(new TimeSpan(12, 0, 0), Times.ClockTime("12pm"), "12pm");
        foreach (string bad in new[] { "", null, "abc", "25:00", "9:75", "13 pm", "0 am", "9:3" })
        {
            Check(Times.ClockTime(bad) == null, "not a time: " + bad);
        }

        // ---- screenshots: one at a random moment of every 20 minutes
        double draw = 0.5;
        var shot = new ShotClock(delegate { return draw; });
        var ten = new DateTime(2026, 12, 23, 10, 0, 0, DateTimeKind.Utc);
        Check(!shot.Due(ten, 20, true), "not at the start");
        Check(!shot.Due(ten.AddSeconds(599), 20, true), "not before its moment");
        Check(shot.Due(ten.AddMinutes(10), 20, true), "at its moment");
        shot.Taken();
        Check(!shot.Due(ten.AddMinutes(19), 20, true), "one is enough");
        Check(!shot.Due(ten.AddMinutes(20), 20, true) && shot.Due(ten.AddMinutes(30), 20, true), "another in the next 20 minutes");
        Check(!shot.Due(ten.AddMinutes(31), 20, false), "none on a break");
        Check(!shot.Due(ten.AddMinutes(31).AddSeconds(1), 20, true), "and none the second the person is back");
        Check(shot.Due(ten.AddMinutes(36), 20, true), "a new moment in what is left");
        shot.Missed(ten.AddMinutes(39).AddSeconds(45), 20);
        Check(!shot.Due(ten.AddMinutes(39).AddSeconds(59), 20, true), "too late for this stretch");
        Check(!shot.Due(ten.AddMinutes(40), 20, true) && shot.Due(ten.AddMinutes(50), 20, true), "and on with the next");

        Equal("240x135", string.Join("x", Blur.Size(1920, 1080, 96)), "a screen is shrunk to an eighth");
        Equal("160x90", string.Join("x", Blur.Size(1920, 1080, 144)), "more when Windows shows text larger");
        Equal(1.0, Blur.Fit(480, 135), "two screens fit");
        Check(Blur.Fit(1448, 270) * 1448 <= Blur.MaxWidth, "three 4K screens are made to fit");

        // ---- the modern window's rules
        Equal("WR", Look.Initials("Website redesign"), "initials of two words");
        Equal("WE", Look.Initials("Website"), "initials of one word");
        Equal("\u2022", Look.Initials(null), "no project");
        Equal("GI", Look.Initials("(goodERP) - internal"), "brackets and dashes are not initials");
        Equal(78, Look.Percent(14040, 18000), "percent of the target");
        Equal(0, Look.Percent(500, 0), "no target, no percent");
        Equal(112, Look.Percent(20160, 18000), "past the target");
        Equal("Homepage design", Look.Short(" Homepage design ", 32), "a short task as it is");
        Equal("Homepage design for the\u2026", Look.Short("Homepage design for the new website", 25), "a long one cut, no space before the dots");
        Equal("", Look.Short(null, 32), "no task");
        Check(Replaces.Running("1.6.2", "1.6.1") && Replaces.Running("1.10.0", "1.9.9"), "a newer file takes the running one's place");
        Check(Replaces.Running("1.6.2", "0.0.0.0") && Replaces.Running("1.6.2", null), "and one from before files had a version");
        Check(!Replaces.Running("1.6.2", "1.6.2") && !Replaces.Running("1.6.1", "1.6.2"), "the same or an older one does not");
        Equal("goodERP Timer", ProgramNames.For("goodERP-Timer-1.6.2", "goodERP Timer"), "its own name has no version in it");
        var colours = new ProjectColours();
        colours.Reset(new[] { "Website", "App", "website", null });
        Equal(0, colours.Index(""), "no project sorts first");
        Equal(1, colours.Index("App"), "sorted");
        Equal(2, colours.Index("WEBSITE"), "any case");
        Equal(3, colours.Index("New one"), "a new name gets the next colour");

        Console.WriteLine(failures == 0 ? "selftest: " + passes + " passed" : "selftest: " + failures + " FAILED, " + passes + " passed");
        return failures == 0 ? 0 : 1;
    }
}
