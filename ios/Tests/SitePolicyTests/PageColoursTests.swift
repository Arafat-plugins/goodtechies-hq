import XCTest
@testable import SitePolicy

final class PageColoursTests: XCTestCase {

    func testItReadsTheTopAndTheBottom() throws {
        let colours = try XCTUnwrap(PageColours(message: [23, 24, 27, 252, 253, 254]))
        XCTAssertTrue(colours.top.isDark)
        XCTAssertFalse(colours.bottom.isDark)
        XCTAssertEqual(colours.numbers, [23, 24, 27, 252, 253, 254])
        XCTAssertEqual(PageColours(message: colours.numbers), colours)
    }

    func testAnythingElseIsIgnored() {
        XCTAssertNil(PageColours(message: []))
        XCTAssertNil(PageColours(message: [1, 2, 3]))
        XCTAssertNil(PageColours(message: [1, 2, 3, 4, 5, 256]))
        XCTAssertNil(PageColours(message: [1, 2, 3, 4, 5, "6"]))
        XCTAssertNil(PageColours(message: [1, 2, 3, 4, 5, 6, 7]))
    }
}
