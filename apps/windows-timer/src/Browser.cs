// Browser.cs — the WEBSITE in front (its name only, e.g. docs.google.com) in Chrome, Edge and Brave, for
// people without the Chrome extension (decision 13-17). It reads the browser window's own address box
// through Windows' accessibility interface, on a thread of its own: a browser that does not answer never
// holds up the timer. The address becomes a name on the spot (Websites.Read); the rest of it is not kept.
//   * a private window is "private", never a name. When that cannot be told, nothing is recorded
//   * while somebody types in the address box, the page they are still on counts, not what they type
//   * the page itself is never opened: the search stops at the browser's own toolbar

using System;
using System.Collections.Generic;
using System.Runtime.InteropServices;
using System.Text;
using System.Threading;
using System.Windows.Automation;

namespace GoodErpTimer
{
    internal sealed class Browser
    {
        [DllImport("user32.dll")]
        private static extern IntPtr GetForegroundWindow();

        [DllImport("user32.dll")]
        private static extern IntPtr GetAncestor(IntPtr window, uint flags);

        [DllImport("user32.dll", CharSet = CharSet.Unicode)]
        private static extern int GetClassName(IntPtr window, StringBuilder name, int size);

        /// <summary>The programs whose address box is known, by the name the Programs list uses.</summary>
        private static readonly HashSet<string> Known = new HashSet<string> { "Google Chrome", "Microsoft Edge", "Brave Browser", "Brave" };

        private const int MostNodes = 600;

        private sealed class Page
        {
            public AutomationElement Root;
            public AutomationElement Address;
            public string Site;
            public DateTime SearchedUtc = DateTime.MinValue;
        }

        private readonly object gate = new object();
        private readonly AutoResetEvent asked = new AutoResetEvent(false);
        private readonly Dictionary<IntPtr, Page> pages = new Dictionary<IntPtr, Page>();
        private Thread worker;
        private IntPtr wanted;
        private IntPtr answeredFor;
        private string answer;
        private bool answered;
        private int waiting;

        /// <summary>
        /// Once a second with the program in front. Adds the seconds to `sites` (see Websites for its keys) as
        /// the answers come, a moment later than they were asked.
        /// </summary>
        public void Count(string program, IDictionary<string, int> sites)
        {
            if (!Known.Contains(program))
            {
                waiting = 0;
                return;
            }

            // A bubble or a menu of the browser belongs to its window.
            IntPtr window = GetAncestor(GetForegroundWindow(), 3 /* GA_ROOTOWNER */);
            if (window == IntPtr.Zero)
            {
                return;
            }

            lock (gate)
            {
                if (window != wanted)
                {
                    waiting = 0;
                    answered = false;
                }
                wanted = window;
                waiting = Math.Min(waiting + 1, 5);
                if (answered && answeredFor == window)
                {
                    if (answer != null)
                    {
                        int s;
                        sites.TryGetValue(answer, out s);
                        sites[answer] = s + waiting;
                    }
                    waiting = 0;
                    answered = false;
                }
            }

            if (worker == null)
            {
                worker = new Thread(Work) { IsBackground = true, Name = "website" };
                worker.SetApartmentState(ApartmentState.MTA);
                worker.Start();
            }
            asked.Set();
        }

        private void Work()
        {
            while (true)
            {
                asked.WaitOne();
                IntPtr window;
                lock (gate)
                {
                    window = wanted;
                }
                string site = Look(window);
                lock (gate)
                {
                    answeredFor = window;
                    answer = site;
                    answered = true;
                }
            }
        }

        /// <summary>The website a browser window shows, as a key of Websites, or null when it cannot be told.</summary>
        public string Look(IntPtr window)
        {
            Page page;
            if (!pages.TryGetValue(window, out page))
            {
                if (pages.Count > 40)
                {
                    pages.Clear();
                }
                pages[window] = page = new Page();
            }

            for (int attempt = 0; attempt < 2; attempt++)
            {
                try
                {
                    if (page.Address == null)
                    {
                        // An app window (no address box) is searched again only now and then.
                        if ((DateTime.UtcNow - page.SearchedUtc).TotalSeconds < 10)
                        {
                            return page.Site;
                        }
                        page.SearchedUtc = DateTime.UtcNow;
                        Find(window, page);
                        if (page.Address == null)
                        {
                            // A video or a call over the whole screen hides the address box: still the same page.
                            return page.Site;
                        }
                    }

                    // The browser's own label of its window: it alone says "(Incognito)". Looked at, never kept.
                    if (Websites.IsPrivate(page.Root.Current.Name))
                    {
                        return page.Site = Websites.Private;
                    }
                    string address = ((ValuePattern)page.Address.GetCurrentPattern(ValuePattern.Pattern)).Current.Value;
                    if (address.Length > 0 && page.Address.Current.HasKeyboardFocus)
                    {
                        return page.Site;
                    }
                    return page.Site = Websites.Read(address);
                }
                catch (Exception)
                {
                    // The box went away (a new toolbar, a closed window): look for it once more.
                    page.Address = null;
                    page.Root = null;
                    page.SearchedUtc = DateTime.MinValue;
                }
            }
            return null;
        }

        /// <summary>The address box and the browser's frame, going through the browser's own controls and never into a page.</summary>
        private static void Find(IntPtr window, Page page)
        {
            var name = new StringBuilder(64);
            GetClassName(window, name, name.Capacity);
            if (!name.ToString().StartsWith("Chrome_WidgetWin", StringComparison.Ordinal))
            {
                return;
            }

            AutomationElement frame = null;
            var queue = new Queue<AutomationElement>();
            queue.Enqueue(AutomationElement.FromHandle(window));
            for (int n = 0; queue.Count > 0 && n < MostNodes; n++)
            {
                AutomationElement element = queue.Dequeue();
                AutomationElement.AutomationElementInformation about = element.Current;
                string kind = about.ClassName ?? "";
                if (kind.EndsWith("BrowserRootView", StringComparison.Ordinal))
                {
                    frame = element;
                }
                if (kind.EndsWith("OmniboxViewViews", StringComparison.Ordinal))
                {
                    if (frame != null)
                    {
                        page.Root = frame;
                        page.Address = element;
                    }
                    return;
                }
                if (about.ControlType == ControlType.Document || kind.StartsWith("Chrome_RenderWidgetHost", StringComparison.Ordinal))
                {
                    continue;
                }
                for (AutomationElement child = TreeWalker.RawViewWalker.GetFirstChild(element); child != null; child = TreeWalker.RawViewWalker.GetNextSibling(child))
                {
                    queue.Enqueue(child);
                }
            }
        }
    }
}
