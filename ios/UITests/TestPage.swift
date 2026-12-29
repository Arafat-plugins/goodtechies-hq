/// The page the UI tests load AS goodERP (`GOODERP_TEST_PAGE`, a Debug build only). One button per
/// thing a phone does for the site; each writes what happened into the "result" line, which the
/// tests read back.
enum TestPage {
    static let html = """
    <!doctype html>
    <html lang="en">
    <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>goodERP app test</title>
    <style>
      body { font: 17px -apple-system, sans-serif; margin: 24px; }
      button, a { display: block; width: 100%; margin: 10px 0; padding: 14px; font-size: 17px;
                  border-radius: 12px; border: 1px solid #ccc; background: #f4f5f7; color: #111;
                  text-align: center; text-decoration: none; box-sizing: border-box; }
      #result { margin-top: 16px; font-weight: 600; }
      @media (prefers-color-scheme: dark) { body { background: #000; color: #eee; } button, a { background: #222; color: #eee; border-color: #444; } }
    </style>
    </head>
    <body>
    <h1>goodERP app test</h1>
    <button onclick="alert('Hello from goodERP'); say('alert done')">Show alert</button>
    <button onclick="say('confirm ' + confirm('Leave without saving?'))">Ask confirm</button>
    <button onclick="say('prompt ' + prompt('Your name?', 'Tapu'))">Ask prompt</button>
    <a href="https://erp.goodtechies.com/login" target="_blank">Open goodERP in a new window</a>
    <a href="https://www.apple.com/">Open another site</a>
    <button onclick="document.getElementById('file').click()">Attach a file</button>
    <input type="file" id="file" style="display:none" onchange="say('file ' + this.files.length)">
    <button onclick="download()">Download a file</button>
    <button onclick="fits()">Measure the screen</button>
    <button onclick="screen(++at)">Open another screen</button>
    <button onclick="media({ audio: true }, 'mic')">Try the microphone</button>
    <button onclick="media({ video: true }, 'camera')">Try the camera</button>
    <p id="result">result: none</p>
    <script>
      function say(text) { document.getElementById('result').textContent = 'result: ' + text; }
      // iOS keeps no history entry for a page loaded from a string, so screen 1 is the first to go back to.
      var at = 0;
      function screen(n) { history.pushState({ n: n }, '', '/screen-' + n); say('screen number ' + n); }
      window.addEventListener('popstate', function (e) { say('back on ' + (e.state ? e.state.n : 'nothing')); });
      function fits() {
        // The two ways a page says "the whole screen" must both be what can be seen.
        var seen = ['100vh', '100dvh'].map(function (h) {
          var probe = document.createElement('div');
          probe.style.cssText = 'position:absolute;visibility:hidden;height:' + h;
          document.body.appendChild(probe);
          var px = Math.round(probe.getBoundingClientRect().height); probe.remove();
          return px === window.innerHeight;
        });
        say(seen[0] && seen[1] ? 'screen fits' : 'screen ' + window.innerHeight + ' is not 100vh or 100dvh');
      }
      function download() {
        var a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob(['goodERP test file'], { type: 'text/plain' }));
        a.download = 'goodERP-test.txt';
        document.body.appendChild(a); a.click(); a.remove();
        say('download started');
      }
      function media(constraints, name) {
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { say(name + ' unsupported'); return; }
        navigator.mediaDevices.getUserMedia(constraints)
          .then(function (stream) { stream.getTracks().forEach(function (t) { t.stop(); }); say(name + ' granted'); })
          .catch(function (e) { say(name + ' ' + e.name); });
      }
    </script>
    </body>
    </html>
    """
}
