import Foundation

/// What `GET /live/alerts` answers: the signed-in person's unread messages and alerts.
public struct AlertFeed: Decodable, Equatable {
    public let user: Int
    public let items: [AlertItem]

    public init(user: Int, items: [AlertItem]) {
        self.user = user
        self.items = items
    }
}

public struct AlertItem: Decodable, Equatable {
    /// One arrival: shown once.
    public let key: String
    /// What it is about: a newer message in the same chat replaces the older notification.
    public let tag: String
    public let title: String
    public let body: String
    /// Where a tap goes: a path on goodERP, never a whole address.
    public let url: String

    public init(key: String, tag: String, title: String, body: String, url: String) {
        self.key = key
        self.tag = tag
        self.title = title
        self.body = body
        self.url = url
    }
}

/// Which of those are new to this phone. Plain Foundation, tested by `swift test`.
public struct AlertMemory: Codable, Equatable {
    /// Whose alerts these are; nil when nobody is signed in.
    public private(set) var user: Int?
    public private(set) var shown: [String]

    private static let limit = 200

    public init(user: Int? = nil, shown: [String] = []) {
        self.user = user
        self.shown = shown
    }

    /// The items to show now, oldest first, and they count as shown from here on.
    ///
    /// The first answer for a person — a new install, or somebody else signing in — shows nothing:
    /// what was already waiting is not news, and ten banners at once is not a welcome.
    public mutating func take(_ feed: AlertFeed) -> [AlertItem] {
        let isFirst = user != feed.user
        if isFirst {
            user = feed.user
            shown = []
        }
        let known = Set(shown)
        let fresh = feed.items.filter { !known.contains($0.key) }
        shown = Array((shown + fresh.map(\.key)).suffix(Self.limit))
        return isFirst ? [] : fresh.reversed()
    }

    /// Signed out: the next person starts from nothing.
    public mutating func forget() {
        user = nil
        shown = []
    }
}

extension SitePolicy {
    public static let alertsURL = URL(string: "https://erp.goodtechies.com/live/alerts")!

    /// The page a tapped notification opens: a path on goodERP, else the home page.
    public static func alertURL(_ path: String?) -> URL {
        guard let path, path.hasPrefix("/"), !path.hasPrefix("//"),
              let url = URL(string: path, relativeTo: siteURL)?.absoluteURL
        else { return siteURL }
        return startURL(url)
    }

    /// Is the person already looking at what this alert is about? Then no banner over it.
    public static func isShowing(_ path: String?, in page: URL?) -> Bool {
        guard let page, isInside(page), let path, path != "/" else { return false }
        let target = alertURL(path)
        guard target.path == page.path else { return false }
        return value("conversation", of: target) == value("conversation", of: page)
    }

    /// The cookies that go with the question: goodERP's own, and only those.
    public static func cookieHeader(_ cookies: [HTTPCookie], now: Date = Date()) -> String? {
        let own = cookies.filter { cookie in
            let domain = cookie.domain.hasPrefix(".") ? String(cookie.domain.dropFirst()) : cookie.domain
            return domain.lowercased() == host && (cookie.expiresDate ?? .distantFuture) > now
        }
        return own.isEmpty ? nil : own.map { "\($0.name)=\($0.value)" }.joined(separator: "; ")
    }

    private static func value(_ name: String, of url: URL) -> String? {
        URLComponents(url: url, resolvingAgainstBaseURL: true)?.queryItems?.first { $0.name == name }?.value
    }
}
