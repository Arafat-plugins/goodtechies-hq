import UIKit

/// goodERP for iPhone and iPad (December 2026): one screen, the live site in the app's own
/// WebView — the same design as the Android app 1.0.7. Every screen comes live from the server,
/// so a deploy reaches the app with no new build.
@main
final class AppDelegate: UIResponder, UIApplicationDelegate {
    var window: UIWindow?

    func application(
        _ application: UIApplication,
        didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]? = nil
    ) -> Bool {
        let window = UIWindow(frame: UIScreen.main.bounds)
        window.rootViewController = WebViewController()
        window.makeKeyAndVisible()
        self.window = window
        return true
    }
}
