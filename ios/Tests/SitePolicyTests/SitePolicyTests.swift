import XCTest
@testable import SitePolicy

/// Which addresses stay in the app, where it opens, and who gets the microphone.
/// Mirrors the Android app's SitePolicyTest.kt.
final class SitePolicyTests: XCTestCase {

    func testGoodErpItselfStaysInside() {
        XCTAssertTrue(SitePolicy.isInside("https://erp.goodtechies.com/"))
        XCTAssertTrue(SitePolicy.isInside("https://erp.goodtechies.com/messages?conversation=12"))
        XCTAssertTrue(SitePolicy.isInside("https://ERP.goodtechies.com/holidays"))
        XCTAssertTrue(SitePolicy.isInside("https://erp.goodtechies.com:443/holidays"))
    }

    func testEverythingElseOpensOutside() {
        XCTAssertFalse(SitePolicy.isInside("http://erp.goodtechies.com/"))
        XCTAssertFalse(SitePolicy.isInside("https://goodtechies.com/"))
        XCTAssertFalse(SitePolicy.isInside("https://erp.goodtechies.com.evil.example/"))
        XCTAssertFalse(SitePolicy.isInside("https://evil.example/?next=https://erp.goodtechies.com/"))
        XCTAssertFalse(SitePolicy.isInside("https://erp.goodtechies.com:8443/"))
        XCTAssertFalse(SitePolicy.isInside("https://meet.google.com/abc-defg-hij"))
        XCTAssertFalse(SitePolicy.isInside("mailto:someone@example.com"))
        XCTAssertFalse(SitePolicy.isInside("tel:+8801700000000"))
        XCTAssertFalse(SitePolicy.isInside(""))
        XCTAssertFalse(SitePolicy.isInside(nil as String?))
    }

    func testTheAppOpensAGoodErpLinkOrTheHomePage() {
        let page = URL(string: "https://erp.goodtechies.com/holidays")!
        XCTAssertEqual(SitePolicy.startURL(page), page)
        XCTAssertEqual(SitePolicy.startURL(URL(string: "https://evil.example/")), SitePolicy.siteURL)
        XCTAssertEqual(SitePolicy.startURL(nil), SitePolicy.siteURL)
    }

    func testPageInternalAddressesAreNotAnotherSite() {
        XCTAssertTrue(SitePolicy.isPageInternal(URL(string: "about:blank")))
        XCTAssertTrue(SitePolicy.isPageInternal(URL(string: "blob:https://erp.goodtechies.com/1234")))
        XCTAssertFalse(SitePolicy.isPageInternal(URL(string: "https://evil.example/")))
    }

    func testTheMicrophoneGoesToGoodErpOnlyAndTheCameraToNobody() {
        XCTAssertTrue(SitePolicy.grantsMicrophone(host: "erp.goodtechies.com", wantsCamera: false))
        XCTAssertTrue(SitePolicy.grantsMicrophone(host: "ERP.goodtechies.com", wantsCamera: false))
        XCTAssertFalse(SitePolicy.grantsMicrophone(host: "evil.example", wantsCamera: false))
        XCTAssertFalse(SitePolicy.grantsMicrophone(host: "erp.goodtechies.com", wantsCamera: true))
    }
}
