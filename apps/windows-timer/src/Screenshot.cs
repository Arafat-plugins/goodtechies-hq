// Screenshot.cs — one blurred picture of the screens (decision 13-11). It is shrunk in memory before
// anything else happens to it: the readable picture is never written to disk and never sent.

using System;
using System.Collections.Generic;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Drawing.Imaging;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Windows.Forms;

namespace GoodErpTimer
{
    internal static class Screenshot
    {
        private const int Gap = 4;

        [StructLayout(LayoutKind.Sequential)]
        private struct NativePoint
        {
            public int X;
            public int Y;
        }

        [DllImport("user32.dll")]
        private static extern IntPtr MonitorFromPoint(NativePoint point, uint flags);

        [DllImport("shcore.dll")]
        private static extern int GetDpiForMonitor(IntPtr monitor, int type, out uint dpiX, out uint dpiY);

        /// <summary>Every screen, left to right, blurred, as a JPEG. Null when Windows will not give the picture.</summary>
        public static byte[] Take()
        {
            var parts = new List<Bitmap>();
            try
            {
                foreach (Screen screen in Screen.AllScreens.OrderBy(s => s.Bounds.X))
                {
                    parts.Add(Shrunk(screen.Bounds));
                }
                int width = parts.Sum(p => p.Width) + Gap * (parts.Count - 1);
                int height = parts.Max(p => p.Height);
                double fit = Blur.Fit(width, height);
                using (var whole = new Bitmap(Math.Max(40, (int)(width * fit)), Math.Max(40, (int)(height * fit)), PixelFormat.Format24bppRgb))
                using (Graphics g = Graphics.FromImage(whole))
                using (var stream = new MemoryStream())
                {
                    g.InterpolationMode = InterpolationMode.HighQualityBicubic;
                    float x = 0;
                    foreach (Bitmap part in parts)
                    {
                        g.DrawImage(part, x, 0, (float)(part.Width * fit), (float)(part.Height * fit));
                        x += (float)((part.Width + Gap) * fit);
                    }
                    ImageCodecInfo jpeg = ImageCodecInfo.GetImageEncoders().First(c => c.MimeType == "image/jpeg");
                    using (var settings = new EncoderParameters(1))
                    {
                        settings.Param[0] = new EncoderParameter(Encoder.Quality, 75L);
                        whole.Save(stream, jpeg, settings);
                    }
                    return stream.ToArray();
                }
            }
            catch (Exception)
            {
                // The secure desktop (a password prompt of Windows itself), or a screen just unplugged.
                return null;
            }
            finally
            {
                foreach (Bitmap part in parts)
                {
                    part.Dispose();
                }
            }
        }

        private static Bitmap Shrunk(Rectangle bounds)
        {
            int[] size = Blur.Size(bounds.Width, bounds.Height, Dpi(bounds));
            var small = new Bitmap(size[0], size[1], PixelFormat.Format24bppRgb);
            try
            {
                using (var full = new Bitmap(bounds.Width, bounds.Height, PixelFormat.Format24bppRgb))
                {
                    using (Graphics g = Graphics.FromImage(full))
                    {
                        g.CopyFromScreen(bounds.Location, Point.Empty, bounds.Size);
                    }
                    using (Graphics g = Graphics.FromImage(small))
                    {
                        g.InterpolationMode = InterpolationMode.HighQualityBicubic;
                        g.DrawImage(full, 0, 0, small.Width, small.Height);
                    }
                }
                return small;
            }
            catch (Exception)
            {
                small.Dispose();
                throw;
            }
        }

        private static double Dpi(Rectangle bounds)
        {
            try
            {
                uint x, y;
                var middle = new NativePoint { X = bounds.X + bounds.Width / 2, Y = bounds.Y + bounds.Height / 2 };
                return GetDpiForMonitor(MonitorFromPoint(middle, 2), 0, out x, out y) == 0 ? x : 96;
            }
            catch (Exception)
            {
                return 96; // Windows before 8.1
            }
        }
    }
}
