import BackgroundTasks
import UIKit
import UserNotifications
import WebKit

/// Notifications on the phone's screen (13-15): banner, lock screen and Notification Centre.
///
/// Apple delivers push only to apps signed with a paid developer account, and this one is installed
/// with a free Apple ID, so nothing can be sent to it. Instead the app asks goodERP what is new
/// (`GET /live/alerts`, with the person's own sign-in) and shows it as the phone's own notification:
/// - while the app is open: every 15 seconds;
/// - every 5 seconds for about half a minute after it is left — all iOS allows;
/// - after that only when iOS wakes the app (`BGAppRefreshTask`): iOS picks the moment, often 15
///   minutes or more, and never after the person swipes the app away.
/// A message the moment it is sent, on a locked phone, needs the paid account.
final class PhoneAlerts: NSObject, UNUserNotificationCenterDelegate {

    static let taskIdentifier = "com.goodtechies.erp.alerts"

    private static let memoryKey = "alerts.memory"
    private static let agentKey = "alerts.userAgent"

    private unowned let screen: WebViewController
    private let center = UNUserNotificationCenter.current()
    private var timer: Timer?
    private var isAsking = false
    private var background: UIBackgroundTaskIdentifier = .invalid
    private var interval: TimeInterval = 15

    #if DEBUG
    /// UI tests: the answers to give, one per question, instead of asking the server.
    private var testAnswers: [String]?
    #endif

    private lazy var session: URLSession = {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.httpCookieStorage = nil
        configuration.httpShouldSetCookies = false
        configuration.requestCachePolicy = .reloadIgnoringLocalCacheData
        configuration.timeoutIntervalForRequest = 15
        return URLSession(configuration: configuration, delegate: NoRedirects(), delegateQueue: nil)
    }()

    init(screen: WebViewController) {
        self.screen = screen
        super.init()
        center.delegate = self
        #if DEBUG
        if let json = ProcessInfo.processInfo.environment["GOODERP_TEST_ALERTS"] {
            testAnswers = try? JSONDecoder().decode([String].self, from: Data(json.utf8))
            memory = AlertMemory()
            interval = 3
        }
        #endif
        // Must be registered before the app has finished launching.
        BGTaskScheduler.shared.register(forTaskWithIdentifier: Self.taskIdentifier, using: .main) { [weak self] task in
            self?.wokenByIOS(task)
        }
    }

    // MARK: - When to ask

    func appIsOpen() {
        endBackground()
        start(every: interval)
    }

    func appIsLeft() {
        scheduleWakeUp()
        guard background == .invalid else { return }
        background = UIApplication.shared.beginBackgroundTask(withName: "alerts") { [weak self] in
            self?.stop()
            self?.endBackground()
        }
        if background == .invalid { stop() } else { start(every: min(interval, 5)) }
    }

    private func start(every interval: TimeInterval) {
        timer?.invalidate()
        timer = Timer.scheduledTimer(withTimeInterval: interval, repeats: true) { [weak self] _ in self?.ask() }
        ask()
    }

    private func stop() {
        timer?.invalidate()
        timer = nil
    }

    private func endBackground() {
        guard background != .invalid else { return }
        UIApplication.shared.endBackgroundTask(background)
        background = .invalid
    }

    private func scheduleWakeUp() {
        let request = BGAppRefreshTaskRequest(identifier: Self.taskIdentifier)
        request.earliestBeginDate = Date(timeIntervalSinceNow: 15 * 60)
        // Refused when the person turned Background App Refresh off: nothing to do about it here.
        try? BGTaskScheduler.shared.submit(request)
    }

    private func wokenByIOS(_ task: BGTask) {
        scheduleWakeUp()
        var isDone = false
        let finish = { (ok: Bool) in
            guard !isDone else { return }
            isDone = true
            task.setTaskCompleted(success: ok)
        }
        task.expirationHandler = { DispatchQueue.main.async { finish(false) } }
        ask { finish(true) }
    }

    // MARK: - Asking goodERP

    private var memory: AlertMemory {
        get {
            UserDefaults.standard.data(forKey: Self.memoryKey)
                .flatMap { try? JSONDecoder().decode(AlertMemory.self, from: $0) } ?? AlertMemory()
        }
        set { UserDefaults.standard.set(try? JSONEncoder().encode(newValue), forKey: Self.memoryKey) }
    }

    /// On the main thread, like everything here; `done` too.
    private func ask(_ done: @escaping () -> Void = {}) {
        guard !isAsking else { return done() }
        isAsking = true
        let finish = { [weak self] in
            self?.isAsking = false
            done()
        }

        #if DEBUG
        if testAnswers != nil {
            // The last answer waits until the app has been left.
            guard let next = testAnswers?.first,
                  testAnswers?.count != 1 || UIApplication.shared.applicationState == .background
            else { return finish() }
            testAnswers?.removeFirst()
            return answered(200, Data(next.utf8), finish)
        }
        #endif

        screen.cookies { [weak self] cookies in
            guard let self, let header = SitePolicy.cookieHeader(cookies) else { return finish() }
            var request = URLRequest(url: SitePolicy.alertsURL)
            request.setValue(header, forHTTPHeaderField: "Cookie")
            request.setValue("application/json", forHTTPHeaderField: "Accept")
            request.setValue("XMLHttpRequest", forHTTPHeaderField: "X-Requested-With")
            // The page's own name for this phone, so the list of signed-in devices on Profile does
            // not change what it calls it.
            if let agent = UserDefaults.standard.string(forKey: Self.agentKey) {
                request.setValue(agent, forHTTPHeaderField: "User-Agent")
            }
            self.session.dataTask(with: request) { data, response, _ in
                let status = (response as? HTTPURLResponse)?.statusCode ?? 0
                DispatchQueue.main.async { self.answered(status, data ?? Data(), finish) }
            }.resume()
        }
    }

    func remember(userAgent: String) {
        UserDefaults.standard.set(userAgent, forKey: Self.agentKey)
    }

    private func answered(_ status: Int, _ data: Data, _ done: @escaping () -> Void) {
        if status == 401 {
            // Signed out: the last person's messages leave the screen with them.
            if memory.user != nil {
                memory.forget()
                center.removeAllDeliveredNotifications()
                UIApplication.shared.applicationIconBadgeNumber = 0
            }
            return done()
        }
        // Offline, or the server is being updated: the next question tries again.
        guard status == 200, let feed = try? JSONDecoder().decode(AlertFeed.self, from: data) else { return done() }

        center.getNotificationSettings { [weak self] settings in
            DispatchQueue.main.async {
                guard let self else { return done() }
                if settings.authorizationStatus == .notDetermined {
                    // Asked here rather than at the first launch: now somebody is signed in, and
                    // nothing is marked as shown until they have answered.
                    self.center.requestAuthorization(options: [.alert, .sound, .badge]) { _, _ in
                        DispatchQueue.main.async { self.show(feed, done) }
                    }
                } else {
                    self.show(feed, done)
                }
            }
        }
    }

    // MARK: - Showing

    private func show(_ feed: AlertFeed, _ done: @escaping () -> Void) {
        var memory = self.memory
        if memory.user != nil, memory.user != feed.user {
            center.removeAllDeliveredNotifications()
        }
        let fresh = memory.take(feed)
        self.memory = memory

        UIApplication.shared.applicationIconBadgeNumber = feed.items.count
        removeWhatIsRead(keeping: Set(feed.items.map(\.tag)))

        let group = DispatchGroup()
        for item in fresh {
            let content = UNMutableNotificationContent()
            content.title = item.title
            content.body = item.body
            content.sound = .default
            content.threadIdentifier = item.tag
            content.userInfo = ["url": item.url]
            group.enter()
            // The tag as the identifier: the newest message of a chat replaces the one before it.
            center.add(UNNotificationRequest(identifier: item.tag, content: content, trigger: nil)) { _ in group.leave() }
        }
        group.notify(queue: .main, execute: done)
    }

    /// Read on the computer or in the app: it leaves the lock screen too.
    private func removeWhatIsRead(keeping tags: Set<String>) {
        center.getDeliveredNotifications { [center] delivered in
            let read = delivered.map(\.request.identifier).filter { !tags.contains($0) }
            if !read.isEmpty { center.removeDeliveredNotifications(withIdentifiers: read) }
        }
    }

    /// With the app open the banner still shows, except over the very chat it is about. No sound:
    /// the page plays its own.
    func userNotificationCenter(
        _ center: UNUserNotificationCenter,
        willPresent notification: UNNotification,
        withCompletionHandler completionHandler: @escaping (UNNotificationPresentationOptions) -> Void
    ) {
        let url = notification.request.content.userInfo["url"] as? String
        DispatchQueue.main.async {
            completionHandler(SitePolicy.isShowing(url, in: self.screen.currentURL) ? [] : [.banner, .list])
        }
    }

    func userNotificationCenter(
        _ center: UNUserNotificationCenter,
        didReceive response: UNNotificationResponse,
        withCompletionHandler completionHandler: @escaping () -> Void
    ) {
        let url = response.notification.request.content.userInfo["url"] as? String
        DispatchQueue.main.async {
            self.screen.open(SitePolicy.alertURL(url))
            completionHandler()
        }
    }
}

/// The question carries the person's sign-in, so it never follows a redirect anywhere.
private final class NoRedirects: NSObject, URLSessionTaskDelegate {
    func urlSession(
        _ session: URLSession,
        task: URLSessionTask,
        willPerformHTTPRedirection response: HTTPURLResponse,
        newRequest request: URLRequest,
        completionHandler: @escaping (URLRequest?) -> Void
    ) {
        completionHandler(nil)
    }
}
