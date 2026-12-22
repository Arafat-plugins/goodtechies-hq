// Seed.cs — a test helper for screenshots of the real window: pairs THIS Windows user's goodERP
// Timer settings with a server (a code minted for a remote employee) and optionally starts a timer;
// `--clear` stops it, disconnects and removes the settings again. Never part of the app.
using System;
using System.Collections.Generic;
using System.IO;
using GoodErpTimer;

internal static class Seed
{
    private static int Main(string[] args)
    {
        var api = new Api();
        var store = new Store();
        if (args.Length > 0 && args[0] == "--clear")
        {
            if (store.Paired)
            {
                var state = api.Send(store.Server, store.Token, "GET", "/api/timer/state", null).Result;
                var running = Json.Obj(state.Data, "running");
                if (running != null)
                {
                    api.Send(store.Server, store.Token, "POST", "/api/timer/stop", new Dictionary<string, object> { { "time_entry_id", (long)Json.Num(running, "id", 0) } }).Wait();
                }
                api.Send(store.Server, store.Token, "POST", "/api/extension/disconnect", null).Wait();
            }
            string folder = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ApplicationData), "goodERP Timer");
            if (Directory.Exists(folder)) Directory.Delete(folder, true);
            Store.StartsWithWindows = false;
            Console.WriteLine("cleared");
            return 0;
        }

        var pair = api.Send(args[0], null, "POST", "/api/extension/exchange", new Dictionary<string, object>
        {
            { "code", args[1] }, { "device_name", "Windows on " + Environment.MachineName },
            { "install_uuid", store.InstallUuid }, { "client", "desktop" },
        }).Result;
        Console.WriteLine("exchange " + pair.Status);
        store.Server = args[0];
        store.Token = Json.Str(pair.Data, "token");
        store.UserName = Json.Str(Json.Obj(pair.Data, "user"), "name");
        store.Save();
        if (args.Length > 2 && args[2] == "--start")
        {
            var tasks = Json.List(api.Send(store.Server, store.Token, "GET", "/api/timer/tasks", null).Result.Data, "tasks");
            var start = api.Send(store.Server, store.Token, "POST", "/api/timer/start", new Dictionary<string, object>
            {
                { "task_id", (long)Json.Num(tasks[0], "id", 0) }, { "client_uuid", Guid.NewGuid().ToString() },
            }).Result;
            Console.WriteLine("start " + start.Status);
        }
        return 0;
    }
}
