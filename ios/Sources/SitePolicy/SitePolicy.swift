import Foundation

/// Which addresses are goodERP and stay inside the app, and where the app opens.
///
/// Plain Foundation, no UIKit: the same file is compiled into the app and into the `swift test`
/// package (`ios/Package.swift`), so these rules are tested on the build Mac without a simulator.
/// It mirrors the Android app's `SitePolicy.kt`.
public enum SitePolicy {
    public static let host = "erp.goodtechies.com"
    public static let siteURL = URL(string: "https://erp.goodtechies.com/")!

    /// goodERP itself: https, this host, the default port. Everything else opens outside the app.
    public static func isInside(_ url: URL?) -> Bool {
        guard let url, let scheme = url.scheme?.lowercased(), let host = url.host?.lowercased() else {
            return false
        }
        return scheme == "https" && host == SitePolicy.host && (url.port == nil || url.port == 443)
    }

    /// A string address, for callers that hold one.
    public static func isInside(_ address: String?) -> Bool {
        guard let address, !address.isEmpty else { return false }
        return isInside(URL(string: address))
    }

    /// Where the app opens: a goodERP link it was handed, else the home page.
    public static func startURL(_ url: URL?) -> URL {
        isInside(url) ? url! : siteURL
    }

    /// Navigations the page makes to itself without a network address (a blob it built, a data URL,
    /// about:blank) stay inside; they are not "another site".
    public static func isPageInternal(_ url: URL?) -> Bool {
        guard let scheme = url?.scheme?.lowercased() else { return false }
        return scheme == "about" || scheme == "blob" || scheme == "data"
    }

    /// A media request the app grants: the microphone, and only for goodERP (voice messages).
    /// The site never asks for a camera stream, so that is always refused.
    public static func grantsMicrophone(host requestHost: String, wantsCamera: Bool) -> Bool {
        !wantsCamera && requestHost.lowercased() == host
    }
}
