// swift-tools-version:5.9
// The app's address rules, tested on the build Mac with `swift test` (no simulator needed).
// The same Sources/SitePolicy file is compiled into the app by project.yml.
import PackageDescription

let package = Package(
    name: "GoodErpPolicy",
    platforms: [.iOS(.v15), .macOS(.v12)],
    targets: [
        .target(name: "SitePolicy", path: "Sources/SitePolicy"),
        .testTarget(name: "SitePolicyTests", dependencies: ["SitePolicy"], path: "Tests/SitePolicyTests"),
    ]
)
