// TaskbarTime.cs — the working day's clock as the window's taskbar icon (decision 13-13). Windows
// hides the text of taskbar buttons by default, so the icon itself says the time. Only the big icon
// changes: the title bar keeps the goodERP logo. Hovering the button shows a small card with the time
// and the whole task name, in place of a picture of the window too small to read.

using System;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Drawing.Text;
using System.Runtime.InteropServices;
using System.Windows.Interop;

namespace GoodErpTimer
{
    internal sealed class TaskbarTime
    {
        private const int WmSetIcon = 0x80;
        private const int IconBig = 1;

        private string shown;
        private IntPtr original = IntPtr.Zero;
        private IntPtr mine = IntPtr.Zero;

        // Windows asks for the hover card with this message, and takes the answer from DwmSetIconicThumbnail.
        private const int WmSendCard = 0x0323;
        private const int ForceCard = 7;
        private const int HasCard = 10;
        private const int NoPeek = 11;
        private string card;
        private string cardTime;
        private string cardNow;
        private string cardProject;
        private bool cardPaused;
        private bool hooked;

        [DllImport("dwmapi.dll")]
        private static extern int DwmSetWindowAttribute(IntPtr hwnd, int attribute, ref int value, int size);

        [DllImport("dwmapi.dll")]
        private static extern int DwmSetIconicThumbnail(IntPtr hwnd, IntPtr bitmap, uint flags);

        [DllImport("dwmapi.dll")]
        private static extern int DwmInvalidateIconicBitmaps(IntPtr hwnd);

        [DllImport("gdi32.dll")]
        private static extern bool DeleteObject(IntPtr thing);

        [DllImport("user32.dll")]
        private static extern IntPtr SendMessage(IntPtr hwnd, int message, IntPtr which, IntPtr icon);

        [DllImport("user32.dll")]
        private static extern bool DestroyIcon(IntPtr icon);

        [DllImport("user32.dll")]
        private static extern int GetSystemMetrics(int index);

        /// <summary>"1:24" on a tile: violet while working, amber on a break.</summary>
        public void Show(IntPtr hwnd, string time, bool paused)
        {
            string key = time + (paused ? "p" : "");
            if (hwnd == IntPtr.Zero || key == shown)
            {
                return;
            }
            IntPtr icon;
            using (Bitmap picture = Draw(Math.Max(32, GetSystemMetrics(11)), time, paused))
            {
                icon = picture.GetHicon();
            }
            IntPtr before = SendMessage(hwnd, WmSetIcon, new IntPtr(IconBig), icon);
            if (shown == null)
            {
                original = before;
            }
            Forget();
            mine = icon;
            shown = key;
        }

        /// <summary>Nothing runs: the logo again.</summary>
        public void Clear(IntPtr hwnd)
        {
            if (shown == null)
            {
                return;
            }
            SendMessage(hwnd, WmSetIcon, new IntPtr(IconBig), original);
            Forget();
            shown = null;
        }

        /// <summary>What hovering the taskbar button shows. Null: Windows' own picture of the window.</summary>
        public void Card(IntPtr hwnd, string time, string now, string project, bool paused)
        {
            string key = time == null ? null : time + "\n" + now + "\n" + project + "\n" + paused;
            if (key == card)
            {
                return;
            }
            bool switched = (key == null) != (card == null);
            card = key;
            cardTime = time;
            cardNow = now;
            cardProject = project;
            cardPaused = paused;
            if (!hooked)
            {
                hooked = true;
                HwndSource.FromHwnd(hwnd).AddHook(OnMessage);
            }
            if (switched)
            {
                int on = key == null ? 0 : 1;
                DwmSetWindowAttribute(hwnd, ForceCard, ref on, 4);
                DwmSetWindowAttribute(hwnd, HasCard, ref on, 4);
                DwmSetWindowAttribute(hwnd, NoPeek, ref on, 4);
            }
            if (key != null)
            {
                DwmInvalidateIconicBitmaps(hwnd);
            }
        }

        private IntPtr OnMessage(IntPtr hwnd, int message, IntPtr w, IntPtr l, ref bool handled)
        {
            if (message == WmSendCard && card != null)
            {
                int most = unchecked((int)l.ToInt64());
                using (Bitmap picture = DrawCard((most >> 16) & 0xFFFF, most & 0xFFFF, cardTime, cardNow, cardProject, cardPaused))
                {
                    IntPtr bits = picture.GetHbitmap();
                    DwmSetIconicThumbnail(hwnd, bits, 0);
                    DeleteObject(bits);
                }
                handled = true;
            }
            return IntPtr.Zero;
        }

        public static Bitmap DrawCard(int width, int height, string time, string now, string project, bool paused)
        {
            width = Math.Max(1, width);
            height = Math.Max(1, height);
            var bitmap = new Bitmap(width, height);
            float unit = height / 120f;
            using (Graphics g = Graphics.FromImage(bitmap))
            using (var big = new Font("Segoe UI", 30 * unit, FontStyle.Bold, GraphicsUnit.Pixel))
            using (var middle = new Font("Segoe UI", 15 * unit, FontStyle.Bold, GraphicsUnit.Pixel))
            using (var small = new Font("Segoe UI", 12 * unit, FontStyle.Regular, GraphicsUnit.Pixel))
            using (var soft = new SolidBrush(Color.FromArgb(225, 226, 255)))
            using (var cut = new StringFormat { Trimming = StringTrimming.EllipsisWord })
            using (var oneLine = new StringFormat(StringFormatFlags.NoWrap) { Trimming = StringTrimming.EllipsisCharacter })
            {
                g.Clear(Tile(paused));
                g.TextRenderingHint = TextRenderingHint.AntiAliasGridFit;
                float edge = 10 * unit;
                float room = width - 2 * edge;
                g.DrawString(time, big, Brushes.White, edge - 3 * unit, 2 * unit);
                bool named = !string.IsNullOrEmpty(project);
                g.DrawString(now, middle, Brushes.White, new RectangleF(edge, 43 * unit, room, (named ? 42 : 63) * unit), cut);
                if (named)
                {
                    g.DrawString(project, small, soft, new RectangleF(edge, 92 * unit, room, 20 * unit), oneLine);
                }
            }
            return bitmap;
        }

        private static Color Tile(bool paused)
        {
            return paused ? Color.FromArgb(180, 83, 9) : Color.FromArgb(79, 70, 229);
        }

        private void Forget()
        {
            if (mine != IntPtr.Zero)
            {
                DestroyIcon(mine);
                mine = IntPtr.Zero;
            }
        }

        public static Bitmap Draw(int size, string time, bool paused)
        {
            var bitmap = new Bitmap(size, size);
            using (Graphics g = Graphics.FromImage(bitmap))
            using (var tile = new GraphicsPath())
            using (var back = new SolidBrush(Tile(paused)))
            using (var text = new GraphicsPath())
            using (var family = new FontFamily("Segoe UI"))
            {
                g.SmoothingMode = SmoothingMode.AntiAlias;
                g.PixelOffsetMode = PixelOffsetMode.HighQuality;
                float round = size * 0.4f;
                tile.AddArc(0, 0, round, round, 180, 90);
                tile.AddArc(size - round, 0, round, round, 270, 90);
                tile.AddArc(size - round, size - round, round, round, 0, 90);
                tile.AddArc(0, size - round, round, round, 90, 90);
                tile.CloseFigure();
                g.FillPath(back, tile);

                // Hours over minutes: one line of "1:24" is too small to read at the taskbar's size.
                string[] parts = time.Split(':');
                Line(g, text, family, parts[0] + "h", size, 0.05f, 0.40f, 0.62f);
                Line(g, text, family, parts[1], size, 0.50f, 0.45f, 0.80f);
                g.FillPath(Brushes.White, text);
            }
            return bitmap;
        }

        /// <summary>One line of figures, as large as its band allows.</summary>
        private static void Line(Graphics g, GraphicsPath into, FontFamily family, string words, int size, float top, float height, float width)
        {
            using (var line = new GraphicsPath())
            using (var fit = new Matrix())
            {
                line.AddString(words, family, (int)FontStyle.Bold, 100, PointF.Empty, StringFormat.GenericTypographic);
                RectangleF box = line.GetBounds();
                float by = Math.Min(size * height / box.Height, size * width / box.Width);
                fit.Translate(size / 2f - (box.X + box.Width / 2) * by, size * top + (size * height - box.Height * by) / 2 - box.Y * by);
                fit.Scale(by, by);
                line.Transform(fit);
                into.AddPath(line, false);
            }
        }
    }
}
