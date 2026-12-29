import Foundation

/// The colour at the top edge of the page and the page's own, told by the page itself, so the strip
/// beside the clock and what shows behind the page match it in light and dark. Plain Foundation, tested by
/// `swift test`.
public struct PageColours: Equatable {
    public struct Colour: Equatable {
        public let red: Int, green: Int, blue: Int

        /// Dark enough for white text on it (the clock and the battery).
        public var isDark: Bool { (299 * red + 587 * green + 114 * blue) / 1000 < 128 }
    }

    public let top: Colour
    public let bottom: Colour

    public static let messageName = "pageColours"

    public var numbers: [Int] { [top.red, top.green, top.blue, bottom.red, bottom.green, bottom.blue] }

    /// Six numbers from 0 to 255: red, green, blue of the top, then of the page.
    public init?(message: [Any]) {
        let numbers = message.compactMap { ($0 as? NSNumber)?.intValue }
        guard numbers.count == 6, message.count == 6, numbers.allSatisfy({ (0...255).contains($0) }) else { return nil }
        top = Colour(red: numbers[0], green: numbers[1], blue: numbers[2])
        bottom = Colour(red: numbers[3], green: numbers[4], blue: numbers[5])
    }

    /// Runs in the page: reads what is painted there (every layer from the page up, so a see-through
    /// bar comes out right) when a page opens, when the theme changes, and when the app comes back.
    public static let script = """
    (function () {
      var canvas = document.createElement('canvas'); canvas.width = canvas.height = 1;
      var pen = canvas.getContext('2d', { willReadFrequently: true });
      if (!pen) { return; }
      function at(el) {
        var layers = [];
        for (; el; el = el.parentElement) { layers.unshift(getComputedStyle(el).backgroundColor); }
        pen.fillStyle = '#fff'; pen.fillRect(0, 0, 1, 1);
        layers.forEach(function (c) { pen.fillStyle = 'transparent'; pen.fillStyle = c; pen.fillRect(0, 0, 1, 1); });
        return Array.prototype.slice.call(pen.getImageData(0, 0, 1, 1).data, 0, 3);
      }
      var last = '';
      function tell() {
        if (!document.body || document.visibilityState === 'hidden' || document.querySelector('[role=dialog]')) { return; }
        var now = at(document.elementFromPoint(window.innerWidth / 2, 1) || document.body).concat(at(document.body));
        if (String(now) === last) { return; }
        last = String(now);
        window.webkit.messageHandlers.pageColours.postMessage(now);
      }
      function soon() { requestAnimationFrame(tell); setTimeout(tell, 400); }
      new MutationObserver(soon).observe(document.documentElement, { attributes: true, attributeFilter: ['class', 'data-theme'] });
      ['inertia:navigate', 'visibilitychange'].forEach(function (name) { document.addEventListener(name, soon); });
      window.addEventListener('load', soon);
      window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', soon);
      soon();
    })();
    """
}
