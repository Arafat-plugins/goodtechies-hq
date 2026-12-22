// Probe.cs — a check run on a real PC against a real server (local by default), without the tray:
//   probe.exe                     → 3 seconds of Windows readings (program in front, input, sound, mic)
//   probe.exe <server> <code>     → pair as a desktop app, start the first task, send one minute with
//                                   programs, stop, and print what the server answered.
using System;
using System.Collections.Generic;
using System.Threading;
using GoodErpTimer;

internal static class Probe
{
    private static int Main(string[] args)
    {
        for (int i = 0; i < 3; i++)
        {
            Console.WriteLine("program='" + Activity.ForegroundProgram() + "' idle=" + Activity.SecondsSinceInput().ToString("0.0")
                + "s audio=" + Activity.AudioPlaying() + " mic=" + Activity.MicrophoneInUse());
            Thread.Sleep(1000);
        }
        if (args.Length < 2)
        {
            return 0;
        }

        var api = new Api();
        string server = args[0];
        var pair = api.Send(server, null, "POST", "/api/extension/exchange", new Dictionary<string, object>
        {
            { "code", args[1] }, { "device_name", "Probe on " + Environment.MachineName },
            { "install_uuid", Guid.NewGuid().ToString() }, { "client", "desktop" },
        }).Result;
        Console.WriteLine("exchange " + pair.Status);
        string token = Json.Str(pair.Data, "token");
        if (token == null) { return 1; }

        var tasks = api.Send(server, token, "GET", "/api/timer/tasks", null).Result;
        var list = Json.List(tasks.Data, "tasks");
        Console.WriteLine("tasks " + tasks.Status + " count=" + list.Count);
        if (list.Count == 0) { return 1; }

        var start = api.Send(server, token, "POST", "/api/timer/start", new Dictionary<string, object>
        {
            { "task_id", (long)Json.Num(list[0], "id", 0) }, { "client_uuid", Guid.NewGuid().ToString() },
        }).Result;
        var running = Json.Obj(start.Data, "running");
        long entryId = (long)Json.Num(running, "id", 0);
        Console.WriteLine("start " + start.Status + " entry=" + entryId + " state=" + Json.Str(running, "state"));

        DateTime minute = Times.MinuteStart(DateTime.UtcNow);
        var beat = api.Send(server, token, "POST", "/api/timer/heartbeat", new Dictionary<string, object>
        {
            { "time_entry_id", entryId }, { "client_uuid", Json.Str(running, "client_uuid") ?? Guid.NewGuid().ToString() },
            { "client", "desktop" },
            { "samples", new object[] { new Dictionary<string, object> {
                { "minute", Times.Iso(minute) }, { "state", "active" }, { "call_source", null }, { "sites", new object[0] },
                { "programs", new object[] {
                    new Dictionary<string, object> { { "name", ProgramNames.For("WINWORD", "") }, { "seconds", 40 } },
                    new Dictionary<string, object> { { "name", Activity.ForegroundProgram() == "" ? "Probe" : Activity.ForegroundProgram() }, { "seconds", 20 } } } } } } },
        }).Result;
        Console.WriteLine("heartbeat " + beat.Status + " accepted=" + Json.Str(beat.Data, "accepted")
            + " desktop_alive=" + Json.Bool(Json.Obj(beat.Data, "activity"), "desktop_alive"));

        var stop = api.Send(server, token, "POST", "/api/timer/stop", new Dictionary<string, object> { { "time_entry_id", entryId } }).Result;
        Console.WriteLine("stop " + stop.Status + " last_stop.by_server=" + Json.Bool(Json.Obj(stop.Data, "last_stop"), "by_server"));
        var bye = api.Send(server, token, "POST", "/api/extension/disconnect", null).Result;
        Console.WriteLine("disconnect " + bye.Status + " entry=" + entryId);
        return beat.Status == 200 ? 0 : 1;
    }
}
