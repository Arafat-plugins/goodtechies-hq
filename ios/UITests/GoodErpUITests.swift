import XCTest

/// The iPhone app, tested on GitHub's Mac in the iOS Simulator (.github/workflows/ios.yml), so the
/// team does not have to install a build to find out whether it works.
///
/// Two kinds of test:
/// - the LIVE site (erp.goodtechies.com) opens on the sign-in page — in light, dark and landscape,
///   with a screenshot of each;
/// - a TEST PAGE served as goodERP (`TestPage`, Debug builds only) with one button per thing the
///   app does for the site: alert / confirm / prompt, links inside and outside, the file picker,
///   downloads, the microphone (granted) and the camera (refused).
///
/// Every step leaves a screenshot in the result bundle; the workflow exports them as an artifact.
final class GoodErpUITests: XCTestCase {

    override func setUpWithError() throws {
        continueAfterFailure = false
        XCUIDevice.shared.orientation = .portrait
    }

    // MARK: - Helpers

    private func launch(testPage: Bool) -> XCUIApplication {
        let app = XCUIApplication()
        if testPage {
            app.launchEnvironment["GOODERP_TEST_PAGE"] = TestPage.html
        }
        app.launch()
        return app
    }

    private func page(_ app: XCUIApplication) -> XCUIElement {
        let web = app.webViews.firstMatch
        XCTAssertTrue(web.waitForExistence(timeout: 30), "the web view never appeared")
        return web
    }

    /// A screenshot kept in the result bundle, named after the device so the sizes sort together.
    private func snap(_ name: String) {
        let shot = XCTAttachment(screenshot: XCUIScreen.main.screenshot())
        shot.name = "\(Self.device) — \(name)"
        shot.lifetime = .keepAlways
        add(shot)
    }

    private static var device: String {
        ProcessInfo.processInfo.environment["SIMULATOR_DEVICE_NAME"] ?? UIDevice.current.name
    }

    private func button(_ web: XCUIElement, _ label: String) -> XCUIElement {
        let match = web.buttons[label].firstMatch
        XCTAssertTrue(match.waitForExistence(timeout: 15), "no \"\(label)\" button on the test page")
        return match
    }

    /// A link, once the page has drawn it: the web view is there before its page is.
    private func link(_ web: XCUIElement, _ label: String, timeout: TimeInterval = 30) -> XCUIElement {
        let match = web.links[label].firstMatch
        XCTAssertTrue(match.waitForExistence(timeout: timeout), "no \"\(label)\" link on the page")
        return match
    }

    /// Waits for the test page's result line to read `expected`.
    @discardableResult
    private func expectResult(_ web: XCUIElement, _ expected: String, timeout: TimeInterval = 15) -> Bool {
        let line = web.staticTexts["result: \(expected)"]
        let found = line.waitForExistence(timeout: timeout)
        XCTAssertTrue(found, "result was not \"\(expected)\" — it was \"\(currentResult(web))\"")
        return found
    }

    private func currentResult(_ web: XCUIElement) -> String {
        web.staticTexts.matching(NSPredicate(format: "label BEGINSWITH 'result:'")).firstMatch.label
    }

    private func signInPage(_ app: XCUIApplication) -> Bool {
        let web = page(app)
        let signIn = web.buttons["Sign in"].firstMatch
        return signIn.waitForExistence(timeout: 60)
    }

    private func setDark(_ on: Bool) {
        if #available(iOS 17.0, *) {
            XCUIDevice.shared.appearance = on ? .dark : .light
        }
    }

    // MARK: - The live site

    func test1_LiveSiteOpensOnTheSignInPage() {
        setDark(false)
        let app = launch(testPage: false)
        XCTAssertTrue(signInPage(app), "erp.goodtechies.com did not show its sign-in page in the app")
        let web = page(app)
        XCTAssertTrue(web.textFields.firstMatch.exists || web.otherElements["Email"].exists, "no email field on the sign-in page")
        snap("1 sign-in (light)")

        setDark(true)
        sleep(2)
        snap("2 sign-in (dark)")
        setDark(false)

        XCUIDevice.shared.orientation = .landscapeLeft
        sleep(2)
        XCTAssertTrue(web.buttons["Sign in"].firstMatch.exists, "the sign-in page lost its button in landscape")
        snap("3 sign-in (landscape)")
        XCUIDevice.shared.orientation = .portrait
    }

    func test2_PullToReloadKeepsThePage() {
        let app = launch(testPage: false)
        XCTAssertTrue(signInPage(app))
        let web = page(app)
        web.swipeDown()
        sleep(3)
        XCTAssertTrue(web.buttons["Sign in"].firstMatch.waitForExistence(timeout: 30), "pull to reload lost the page")
    }

    // MARK: - What the app does for the site

    func test3_AlertConfirmPrompt() {
        let app = launch(testPage: true)
        let web = page(app)
        snap("4 test page")

        button(web, "Show alert").tap()
        let alert = app.alerts.firstMatch
        XCTAssertTrue(alert.waitForExistence(timeout: 10), "alert() showed nothing")
        XCTAssertTrue(alert.staticTexts["Hello from goodERP"].exists)
        snap("5 alert")
        alert.buttons["OK"].tap()
        expectResult(web, "alert done")

        button(web, "Ask confirm").tap()
        XCTAssertTrue(app.alerts.firstMatch.waitForExistence(timeout: 10), "confirm() showed nothing")
        snap("6 confirm")
        app.alerts.firstMatch.buttons["Cancel"].tap()
        expectResult(web, "confirm false")

        button(web, "Ask confirm").tap()
        XCTAssertTrue(app.alerts.firstMatch.waitForExistence(timeout: 10))
        app.alerts.firstMatch.buttons["OK"].tap()
        expectResult(web, "confirm true")

        button(web, "Ask prompt").tap()
        let prompt = app.alerts.firstMatch
        XCTAssertTrue(prompt.waitForExistence(timeout: 10), "prompt() showed nothing")
        let field = prompt.textFields.firstMatch
        XCTAssertEqual(field.value as? String, "Tapu", "the prompt's default text is missing")
        field.tap()
        field.typeText(" Rahman")
        snap("7 prompt")
        prompt.buttons["OK"].tap()
        expectResult(web, "prompt Tapu Rahman")
    }

    func test4_GoodErpLinksStayInsideOtherSitesOpenInSafari() {
        let app = launch(testPage: true)
        let web = page(app)

        link(web, "Open goodERP in a new window").tap()
        XCTAssertTrue(web.buttons["Sign in"].firstMatch.waitForExistence(timeout: 60), "a goodERP target=_blank link did not open inside the app")
        XCTAssertEqual(app.state, .runningForeground, "a goodERP link left the app")
        snap("8 goodERP link stays inside")

        let app2 = launch(testPage: true)
        let web2 = page(app2)
        link(web2, "Open another site").tap()
        let safari = XCUIApplication(bundleIdentifier: "com.apple.mobilesafari")
        XCTAssertTrue(safari.wait(for: .runningForeground, timeout: 20), "another site did not open in Safari")
        sleep(2)
        snap("9 other site opens in Safari")
        app2.activate()
        XCTAssertTrue(app2.wait(for: .runningForeground, timeout: 10))
    }

    func test5_AttachAFileOffersPhotosAndFiles() {
        let app = launch(testPage: true)
        let web = page(app)
        button(web, "Attach a file").tap()

        // iOS's own menu for a file input: Photo Library / Take Photo / Choose File (the camera
        // item is missing on a Simulator, which has none).
        let library = app.buttons["Photo Library"].firstMatch
        let files = app.buttons["Choose File"].firstMatch
        let menu = library.waitForExistence(timeout: 10) || files.waitForExistence(timeout: 5)
        XCTAssertTrue(menu, "the file input did not open iOS's photo / file menu")
        snap("10 attach menu")

        if files.exists {
            files.tap()
            sleep(3)
            snap("11 choose file")
            let cancel = app.buttons["Cancel"].firstMatch
            if cancel.waitForExistence(timeout: 5) { cancel.tap() }
        }
    }

    func test6_DownloadsOpenTheShareSheet() {
        let app = launch(testPage: true)
        let web = page(app)
        button(web, "Download a file").tap()

        let sheet = app.otherElements["ActivityListView"].firstMatch
        let save = app.buttons["Save to Files"].firstMatch
        let saveCell = app.cells["Save to Files"].firstMatch
        let shown = sheet.waitForExistence(timeout: 20) || save.waitForExistence(timeout: 3) || saveCell.waitForExistence(timeout: 3)
        // Before the check, so a failure can be seen (the iPad's, 28 Dec 2026, could not).
        snap("12 download share sheet")
        XCTAssertTrue(shown, "a download did not open the share sheet; buttons: \(app.buttons.allElementsBoundByIndex.prefix(12).map(\.label))")
    }

    /// The page starts under the clock and runs to the end of the screen, under the home bar (13-16, 13-18).
    func test9_ThePageRunsFromTheClockToTheEndOfTheScreen() {
        let app = launch(testPage: true)
        let web = page(app)
        button(web, "Measure the screen").tap()
        // The page keeps clear of the home bar by itself, so it has to be told the bar's height.
        let hasHomeBar = app.frame.height > 700
        expectResult(web, "screen fits, home bar " + (hasHomeBar ? "known" : "none"))
        XCTAssertGreaterThan(web.frame.minY, app.frame.minY + 15, "the page runs behind the clock")
        XCTAssertEqual(app.frame.maxY, web.frame.maxY, accuracy: 1, "an empty strip under the page")
        snap("19 fits")
    }

    private func swipe(_ app: XCUIApplication, from: CGFloat, to: CGFloat) {
        let start = app.coordinate(withNormalizedOffset: CGVector(dx: from, dy: 0.85))
        start.press(forDuration: 0.05, thenDragTo: app.coordinate(withNormalizedOffset: CGVector(dx: to, dy: 0.85)))
    }

    /// Swipe from an edge goes back or forward, a short one does nothing (13-16). On goodERP itself, in dark
    /// mode: iOS gives the test page, loaded from a string, no history to go back in.
    func test10_SwipeBackAndForwardOnTheLiveSite() {
        setDark(true)
        let app = launch(testPage: false)
        XCTAssertTrue(signInPage(app))
        let web = page(app)
        web.links["Forgot password?"].firstMatch.tap()
        let back = web.links["Back to sign in"].firstMatch
        XCTAssertTrue(back.waitForExistence(timeout: 30), "the link did not open the reset page")
        snap("20 before swiping back (dark)")
        swipe(app, from: 0.002, to: 0.08)
        sleep(2)
        XCTAssertTrue(back.exists, "a short swipe left the page")
        swipe(app, from: 0.002, to: 0.7)
        XCTAssertTrue(web.buttons["Sign in"].firstMatch.waitForExistence(timeout: 20), "swiping back did not return to the sign-in page")
        snap("21 after swiping back (dark)")
        swipe(app, from: 0.998, to: 0.3)
        XCTAssertTrue(back.waitForExistence(timeout: 20), "swiping forward did not return to the reset page")
        setDark(false)
    }

    /// Notifications (13-15): what was already waiting stays quiet, a new message shows as a banner
    /// over the app, and one that arrives just after the app is left shows over the home screen.
    func test8_ANewMessageShowsOnThePhonesScreen() {
        func answer(_ ids: [Int]) -> String {
            let items = ids.map { id in
                #"{"key":"message-\#(id)","tag":"conversation-\#(id)","title":"Shahadat \#(id)","body":"Test message \#(id)","url":"/login?from=\#(id)"}"#
            }
            return #"{"user":4,"items":[\#(items.joined(separator: ","))]}"#
        }
        // One answer every 3 seconds: 1 was waiting; 2 arrives with the app open; the last answer, with
        // 3, is held back until the app is left.
        let answers = [answer([1]), answer([1]), answer([2, 1]), answer([3, 2, 1])]
        let app = XCUIApplication()
        app.launchEnvironment["GOODERP_TEST_PAGE"] = TestPage.html
        app.launchEnvironment["GOODERP_TEST_ALERTS"] = String(data: try! JSONEncoder().encode(answers), encoding: .utf8)
        app.launch()

        let springboard = XCUIApplication(bundleIdentifier: "com.apple.springboard")
        let allow = springboard.alerts.buttons["Allow"].firstMatch
        if allow.waitForExistence(timeout: 20) {
            snap("15 notification permission")
            allow.tap()
        }

        func banner(_ id: Int) -> XCUIElement {
            springboard.descendants(matching: .any)
                .matching(NSPredicate(format: "label CONTAINS %@", "Test message \(id)")).firstMatch
        }
        XCTAssertTrue(banner(2).waitForExistence(timeout: 25), "a new message showed no banner over the open app")
        snap("16 banner over the app")
        XCTAssertFalse(banner(1).exists, "a message that was already waiting was shown as new")

        XCUIDevice.shared.press(.home)
        XCTAssertTrue(banner(3).waitForExistence(timeout: 35), "no banner after the app was left")
        snap("17 banner over the home screen")

        banner(3).tap()
        XCTAssertTrue(app.wait(for: .runningForeground, timeout: 20), "a tapped notification did not open goodERP")
        XCTAssertTrue(app.webViews.firstMatch.buttons["Sign in"].firstMatch.waitForExistence(timeout: 60), "the tapped notification did not open its page")
        snap("18 opened from the notification")
    }

    func test7_MicrophoneForGoodErpOnlyAndNeverTheCamera() {
        let app = launch(testPage: true)
        let web = page(app)

        // iOS asks once for the microphone; allow it, as a person recording a voice message would.
        let springboard = XCUIApplication(bundleIdentifier: "com.apple.springboard")
        button(web, "Try the microphone").tap()
        let allow = springboard.alerts.buttons["Allow"].firstMatch
        if allow.waitForExistence(timeout: 8) {
            snap("13 microphone permission")
            allow.tap()
        }
        let result = web.staticTexts.matching(NSPredicate(format: "label BEGINSWITH 'result: mic'")).firstMatch
        XCTAssertTrue(result.waitForExistence(timeout: 20), "the microphone request never answered")
        // "granted", or — on a Simulator with no microphone — a device error. Never NotAllowedError,
        // which is what the app answers when it refuses.
        XCTAssertFalse(result.label.contains("NotAllowedError"), "the app refused the microphone to goodERP: \(result.label)")
        snap("14 microphone result")

        button(web, "Try the camera").tap()
        let camera = web.staticTexts.matching(NSPredicate(format: "label BEGINSWITH 'result: camera'")).firstMatch
        XCTAssertTrue(camera.waitForExistence(timeout: 20), "the camera request never answered")
        XCTAssertTrue(camera.label.contains("NotAllowedError") || camera.label.contains("NotFoundError"),
                      "the camera should never be granted: \(camera.label)")
    }
}
