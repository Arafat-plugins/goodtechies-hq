import UIKit
import WebKit

/// The app's one screen: goodERP in a WKWebView.
///
/// What it adds to a bare web view, each a thing the site needs on a phone:
/// - **Microphone** for voice messages — granted to goodERP only; iOS asks the person once
///   (`NSMicrophoneUsageDescription`). Any camera stream is refused: the site never asks for one.
/// - **Attachments** — the page's file input opens iOS's own menu (Photo Library, Take Photo,
///   Choose File); the camera and photo texts are in Info.plist.
/// - **Downloads** — a goodERP file is saved, then offered in the share sheet (Save to Files, …).
/// - **alert / confirm / prompt** — WKWebView shows none of them unless the app draws them, and the
///   site asks "Leave without saving?" with one.
/// - Links to other sites, mail and phone open outside the app; pull to reload.
/// - **The screen's edges** — the page starts under the clock, so nothing slides behind it, and runs to
///   the end of the screen, under the home bar (1.3.0; 1.2.0 left an empty strip there). The strip
///   above takes the page's own colour, and so does everything shown before a page is drawn: no white
///   in dark mode.
/// - **Swipe back** — the app's own (`EdgeSwipe`): WebKit's slides in a white sheet whenever it has no
///   picture of the page before, which on goodERP is often.
final class WebViewController: UIViewController, WKNavigationDelegate, WKUIDelegate, WKDownloadDelegate, WKScriptMessageHandler {

    private var webView: WKWebView!
    private let refresher = UIRefreshControl()
    private let topStrip = UIView()
    private var swipe: EdgeSwipe?

    private static let coloursKey = "page.colours"
    private var colours = UserDefaults.standard.array(forKey: WebViewController.coloursKey).flatMap(PageColours.init(message:))

    /// Told once what the page calls itself to the server (`PhoneAlerts` asks under the same name).
    var userAgentKnown: ((String) -> Void)?

    /// Where each running download is being written.
    private var destinations: [ObjectIdentifier: URL] = [:]

    override func loadView() {
        let configuration = WKWebViewConfiguration()
        configuration.websiteDataStore = .default()
        configuration.allowsInlineMediaPlayback = true
        // The message chimes play without a tap first, as in a browser tab that is open.
        configuration.mediaTypesRequiringUserActionForPlayback = []
        configuration.applicationNameForUserAgent = "goodERP-iOS/\(Self.appVersion)"
        configuration.userContentController.add(self, name: PageColours.messageName)
        configuration.userContentController.addUserScript(
            WKUserScript(source: PageColours.script, injectionTime: .atDocumentEnd, forMainFrameOnly: true)
        )

        let webView = WKWebView(frame: .zero, configuration: configuration)
        webView.navigationDelegate = self
        webView.uiDelegate = self
        webView.isOpaque = false
        // The page keeps clear of the home bar itself (`--home-bar` in app.css), so a long one runs on under it.
        webView.scrollView.contentInsetAdjustmentBehavior = .never
        webView.accessibilityIdentifier = "goodERP.web"
        #if DEBUG
        if #available(iOS 16.4, *) { webView.isInspectable = true }
        #endif

        refresher.addTarget(self, action: #selector(pullToReload), for: .valueChanged)
        webView.scrollView.refreshControl = refresher

        self.webView = webView

        let root = UIView()
        for part in [topStrip, webView] {
            part.translatesAutoresizingMaskIntoConstraints = false
            root.addSubview(part)
        }
        let safe = root.safeAreaLayoutGuide
        NSLayoutConstraint.activate([
            topStrip.topAnchor.constraint(equalTo: root.topAnchor),
            topStrip.leadingAnchor.constraint(equalTo: root.leadingAnchor),
            topStrip.trailingAnchor.constraint(equalTo: root.trailingAnchor),
            topStrip.bottomAnchor.constraint(equalTo: safe.topAnchor),
            webView.topAnchor.constraint(equalTo: safe.topAnchor),
            webView.bottomAnchor.constraint(equalTo: root.bottomAnchor),
            webView.leadingAnchor.constraint(equalTo: safe.leadingAnchor),
            webView.trailingAnchor.constraint(equalTo: safe.trailingAnchor),
        ])
        view = root
        swipe = EdgeSwipe(over: root, webView: webView)
        paint()
    }

    // MARK: - The page's colours

    override var preferredStatusBarStyle: UIStatusBarStyle {
        guard let colours else { return .default }
        return colours.top.isDark ? .lightContent : .darkContent
    }

    func userContentController(_ userContentController: WKUserContentController, didReceive message: WKScriptMessage) {
        guard message.name == PageColours.messageName, message.frameInfo.isMainFrame,
              let numbers = message.body as? [Any], let new = PageColours(message: numbers), new != colours
        else { return }
        colours = new
        // Kept, so the next start is this colour from the first moment.
        UserDefaults.standard.set(new.numbers, forKey: Self.coloursKey)
        paint()
    }

    private func paint() {
        let top = colours.map { UIColor($0.top) } ?? .systemBackground
        let bottom = colours.map { UIColor($0.bottom) } ?? .systemBackground
        topStrip.backgroundColor = top
        view.backgroundColor = bottom
        webView.backgroundColor = bottom
        webView.scrollView.backgroundColor = bottom
        webView.underPageBackgroundColor = bottom
        setNeedsStatusBarAppearanceUpdate()
    }

    override func viewDidLoad() {
        super.viewDidLoad()
        #if DEBUG
        // UI tests only (ios/UITests): a test page served AS goodERP — its address is the site's,
        // so every rule below (links, dialogs, microphone, downloads) treats it exactly like the
        // real pages. A Release build, the one people install, has no such switch.
        if let page = ProcessInfo.processInfo.environment["GOODERP_TEST_PAGE"] {
            webView.loadHTMLString(page, baseURL: SitePolicy.siteURL)
            return
        }
        #endif
        webView.load(URLRequest(url: SitePolicy.siteURL))
    }

    // MARK: - For the notifications (PhoneAlerts)

    var currentURL: URL? { webView?.url }

    /// A tapped notification: its page, in this screen.
    func open(_ url: URL) {
        guard SitePolicy.isInside(url), webView.url != url else { return }
        webView.load(URLRequest(url: url))
    }

    func cookies(_ done: @escaping ([HTTPCookie]) -> Void) {
        webView.configuration.websiteDataStore.httpCookieStore.getAllCookies(done)
    }

    @objc private func pullToReload() {
        webView.reload()
    }

    private static var appVersion: String {
        Bundle.main.object(forInfoDictionaryKey: "CFBundleShortVersionString") as? String ?? "?"
    }

    // MARK: - Navigation

    func webView(
        _ webView: WKWebView,
        decidePolicyFor navigationAction: WKNavigationAction,
        decisionHandler: @escaping (WKNavigationActionPolicy) -> Void
    ) {
        guard let url = navigationAction.request.url else {
            decisionHandler(.cancel)
            return
        }
        if navigationAction.shouldPerformDownload {
            decisionHandler(.download)
            return
        }
        // Frames inside the page (an embedded preview, a video) are the page's own business.
        let isMainFrame = navigationAction.targetFrame?.isMainFrame ?? true
        if !isMainFrame || SitePolicy.isInside(url) || SitePolicy.isPageInternal(url) {
            decisionHandler(.allow)
            return
        }
        decisionHandler(.cancel)
        openOutside(url)
    }

    func webView(
        _ webView: WKWebView,
        decidePolicyFor navigationResponse: WKNavigationResponse,
        decisionHandler: @escaping (WKNavigationResponsePolicy) -> Void
    ) {
        let disposition = (navigationResponse.response as? HTTPURLResponse)?
            .value(forHTTPHeaderField: "Content-Disposition")?
            .lowercased() ?? ""
        if !navigationResponse.canShowMIMEType || disposition.hasPrefix("attachment") {
            decisionHandler(.download)
        } else {
            decisionHandler(.allow)
        }
    }

    func webView(_ webView: WKWebView, navigationAction: WKNavigationAction, didBecome download: WKDownload) {
        download.delegate = self
    }

    func webView(_ webView: WKWebView, navigationResponse: WKNavigationResponse, didBecome download: WKDownload) {
        download.delegate = self
    }

    func webView(_ webView: WKWebView, didFinish navigation: WKNavigation!) {
        refresher.endRefreshing()
        guard let known = userAgentKnown else { return }
        userAgentKnown = nil
        webView.evaluateJavaScript("navigator.userAgent") { value, _ in
            if let agent = value as? String { known(agent) }
        }
    }

    func webView(_ webView: WKWebView, didFail navigation: WKNavigation!, withError error: Error) {
        refresher.endRefreshing()
    }

    func webView(_ webView: WKWebView, didFailProvisionalNavigation navigation: WKNavigation!, withError error: Error) {
        refresher.endRefreshing()
    }

    /// The web content process ended (memory pressure in the background): load again rather than
    /// leave a blank screen.
    func webViewWebContentProcessDidTerminate(_ webView: WKWebView) {
        webView.reload()
    }

    private func openOutside(_ url: URL) {
        UIApplication.shared.open(url, options: [:], completionHandler: nil)
    }

    // MARK: - New windows, dialogs, microphone

    /// `target="_blank"` and `window.open`: goodERP in this screen, anything else outside the app.
    func webView(
        _ webView: WKWebView,
        createWebViewWith configuration: WKWebViewConfiguration,
        for navigationAction: WKNavigationAction,
        windowFeatures: WKWindowFeatures
    ) -> WKWebView? {
        if let url = navigationAction.request.url {
            if SitePolicy.isInside(url) {
                webView.load(navigationAction.request)
            } else if !SitePolicy.isPageInternal(url) {
                openOutside(url)
            }
        }
        return nil
    }

    func webView(
        _ webView: WKWebView,
        runJavaScriptAlertPanelWithMessage message: String,
        initiatedByFrame frame: WKFrameInfo,
        completionHandler: @escaping () -> Void
    ) {
        let alert = UIAlertController(title: nil, message: message, preferredStyle: .alert)
        alert.addAction(UIAlertAction(title: "OK", style: .default) { _ in completionHandler() })
        presentOrSkip(alert) { completionHandler() }
    }

    func webView(
        _ webView: WKWebView,
        runJavaScriptConfirmPanelWithMessage message: String,
        initiatedByFrame frame: WKFrameInfo,
        completionHandler: @escaping (Bool) -> Void
    ) {
        let alert = UIAlertController(title: nil, message: message, preferredStyle: .alert)
        alert.addAction(UIAlertAction(title: "Cancel", style: .cancel) { _ in completionHandler(false) })
        alert.addAction(UIAlertAction(title: "OK", style: .default) { _ in completionHandler(true) })
        presentOrSkip(alert) { completionHandler(false) }
    }

    func webView(
        _ webView: WKWebView,
        runJavaScriptTextInputPanelWithPrompt prompt: String,
        defaultText: String?,
        initiatedByFrame frame: WKFrameInfo,
        completionHandler: @escaping (String?) -> Void
    ) {
        let alert = UIAlertController(title: nil, message: prompt, preferredStyle: .alert)
        alert.addTextField { $0.text = defaultText }
        alert.addAction(UIAlertAction(title: "Cancel", style: .cancel) { _ in completionHandler(nil) })
        alert.addAction(UIAlertAction(title: "OK", style: .default) { _ in completionHandler(alert.textFields?.first?.text) })
        presentOrSkip(alert) { completionHandler(nil) }
    }

    /// Voice messages: the microphone for goodERP only. iOS then asks the person once.
    func webView(
        _ webView: WKWebView,
        requestMediaCapturePermissionFor origin: WKSecurityOrigin,
        initiatedByFrame frame: WKFrameInfo,
        type: WKMediaCaptureType,
        decisionHandler: @escaping (WKPermissionDecision) -> Void
    ) {
        let isSecure = origin.protocol.lowercased() == "https"
        let grants = isSecure && SitePolicy.grantsMicrophone(host: origin.host, wantsCamera: type != .microphone)
        decisionHandler(grants ? .grant : .deny)
    }

    /// A dialog can only be shown when nothing else is on screen; otherwise the page gets the
    /// "cancelled" answer rather than waiting for ever.
    private func presentOrSkip(_ alert: UIAlertController, otherwise skipped: () -> Void) {
        guard presentedViewController == nil, view.window != nil else {
            skipped()
            return
        }
        present(alert, animated: true)
    }

    // MARK: - Downloads

    func download(
        _ download: WKDownload,
        decideDestinationUsing response: URLResponse,
        suggestedFilename: String,
        completionHandler: @escaping (URL?) -> Void
    ) {
        let folder = FileManager.default.temporaryDirectory.appendingPathComponent("downloads", isDirectory: true)
        try? FileManager.default.createDirectory(at: folder, withIntermediateDirectories: true)
        let name = suggestedFilename.isEmpty ? "download" : suggestedFilename
        let destination = folder.appendingPathComponent(name)
        try? FileManager.default.removeItem(at: destination)
        destinations[ObjectIdentifier(download)] = destination
        completionHandler(destination)
    }

    func downloadDidFinish(_ download: WKDownload) {
        guard let file = destinations.removeValue(forKey: ObjectIdentifier(download)) else { return }
        let share = UIActivityViewController(activityItems: [file], applicationActivities: nil)
        share.popoverPresentationController?.sourceView = view
        share.popoverPresentationController?.sourceRect = CGRect(x: view.bounds.midX, y: view.bounds.midY, width: 1, height: 1)
        present(share, animated: true)
    }

    func download(_ download: WKDownload, didFailWithError error: Error, resumeData: Data?) {
        destinations.removeValue(forKey: ObjectIdentifier(download))
        let alert = UIAlertController(title: "Download failed", message: error.localizedDescription, preferredStyle: .alert)
        alert.addAction(UIAlertAction(title: "OK", style: .default))
        presentOrSkip(alert) {}
    }
}
