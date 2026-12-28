import XCTest
@testable import SitePolicy

/// Which alerts are new to this phone, where a tap goes, and which cookies leave the app.
final class AlertFeedTests: XCTestCase {

    private func item(_ key: String) -> AlertItem {
        AlertItem(key: key, tag: "conversation-7", title: "Shahadat", body: "Hello", url: "/messages?conversation=7")
    }

    func testItReadsTheServersAnswer() throws {
        let json = #"{"user":4,"items":[{"key":"message-9","tag":"conversation-7","title":"Shahadat","body":"Hello","url":"/messages?conversation=7"}]}"#
        let feed = try JSONDecoder().decode(AlertFeed.self, from: Data(json.utf8))
        XCTAssertEqual(feed, AlertFeed(user: 4, items: [item("message-9")]))
    }

    func testWhatWasWaitingBeforeTheFirstAnswerIsNotShown() {
        var memory = AlertMemory()
        XCTAssertEqual(memory.take(AlertFeed(user: 4, items: [item("message-1")])), [])
        XCTAssertEqual(memory.take(AlertFeed(user: 4, items: [item("message-1")])), [])
    }

    func testANewOneIsShownOnceOldestFirst() {
        var memory = AlertMemory()
        _ = memory.take(AlertFeed(user: 4, items: []))
        let feed = AlertFeed(user: 4, items: [item("message-3"), item("message-2")])
        XCTAssertEqual(memory.take(feed).map(\.key), ["message-2", "message-3"])
        XCTAssertEqual(memory.take(feed), [])
    }

    func testSomebodyElseSigningInStartsAgain() {
        var memory = AlertMemory(user: 4, shown: ["message-1"])
        XCTAssertEqual(memory.take(AlertFeed(user: 5, items: [item("message-8")])), [])
        XCTAssertEqual(memory.user, 5)
        XCTAssertEqual(memory.shown, ["message-8"])
        memory.forget()
        XCTAssertEqual(memory, AlertMemory())
    }

    func testItRemembersOnlyTheLastTwoHundred() {
        var memory = AlertMemory()
        _ = memory.take(AlertFeed(user: 4, items: (1...250).map { item("message-\($0)") }))
        XCTAssertEqual(memory.shown.count, 200)
        XCTAssertEqual(memory.shown.last, "message-250")
    }

    func testATapOnlyEverOpensGoodErp() {
        XCTAssertEqual(SitePolicy.alertURL("/messages?conversation=7").absoluteString, "https://erp.goodtechies.com/messages?conversation=7")
        XCTAssertEqual(SitePolicy.alertURL("//evil.example/x"), SitePolicy.siteURL)
        XCTAssertEqual(SitePolicy.alertURL("https://evil.example/"), SitePolicy.siteURL)
        XCTAssertEqual(SitePolicy.alertURL("javascript:alert(1)"), SitePolicy.siteURL)
        XCTAssertEqual(SitePolicy.alertURL(nil), SitePolicy.siteURL)
    }

    func testTheChatOnScreenIsKnown() {
        let page = URL(string: "https://erp.goodtechies.com/messages?conversation=7")
        XCTAssertTrue(SitePolicy.isShowing("/messages?conversation=7", in: page))
        XCTAssertFalse(SitePolicy.isShowing("/messages?conversation=8", in: page))
        XCTAssertFalse(SitePolicy.isShowing("/employee/tasks/7", in: page))
        XCTAssertFalse(SitePolicy.isShowing("/", in: SitePolicy.siteURL))
        XCTAssertFalse(SitePolicy.isShowing("/messages?conversation=7", in: nil))
    }

    func testOnlyGoodErpsOwnCookiesAreSent() {
        func cookie(_ name: String, _ domain: String, expires: Date? = nil) -> HTTPCookie {
            var parts: [HTTPCookiePropertyKey: Any] = [.name: name, .value: "v", .domain: domain, .path: "/"]
            parts[.expires] = expires
            return HTTPCookie(properties: parts)!
        }
        let cookies = [
            cookie("session", "erp.goodtechies.com"),
            cookie("other", "evil.example"),
            cookie("parent", "goodtechies.com"),
            cookie("old", "erp.goodtechies.com", expires: Date(timeIntervalSince1970: 1000)),
        ]
        XCTAssertEqual(SitePolicy.cookieHeader(cookies), "session=v")
        XCTAssertNil(SitePolicy.cookieHeader([]))
    }
}
