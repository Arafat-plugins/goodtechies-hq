import UIKit
import WebKit

/// Swipe from the left edge to go back, from the right edge to go forward (1.2.0).
///
/// WebKit's own gesture slides the previous page in from a picture it took. When it has none — often,
/// because goodERP changes screens without loading a page — it slides in a white sheet, glaring in
/// dark mode. Here the page stays where it is: an arrow follows the finger, turns solid when letting
/// go will do it, and the page changes in place.
final class EdgeSwipe: NSObject, UIGestureRecognizerDelegate {

    private static let size: CGFloat = 44
    /// How far the finger travels before letting go counts.
    private static let distance: CGFloat = 90

    private unowned let root: UIView
    private unowned let webView: WKWebView
    private let bubble = UIView()
    private let arrow = UIImageView()
    private let tick = UIImpactFeedbackGenerator(style: .light)
    private var isReady = false

    init(over root: UIView, webView: WKWebView) {
        self.root = root
        self.webView = webView
        super.init()

        bubble.frame = CGRect(x: 0, y: 0, width: Self.size, height: Self.size)
        bubble.layer.cornerRadius = Self.size / 2
        bubble.isUserInteractionEnabled = false
        bubble.isHidden = true
        arrow.frame = bubble.bounds.insetBy(dx: 13, dy: 13)
        arrow.contentMode = .scaleAspectFit
        arrow.tintColor = .white
        bubble.addSubview(arrow)
        root.addSubview(bubble)

        for edge in [UIRectEdge.left, .right] {
            let pan = UIScreenEdgePanGestureRecognizer(target: self, action: #selector(moved))
            pan.edges = edge
            pan.delegate = self
            root.addGestureRecognizer(pan)
            webView.scrollView.panGestureRecognizer.require(toFail: pan)
        }
    }

    func gestureRecognizerShouldBegin(_ gesture: UIGestureRecognizer) -> Bool {
        guard let pan = gesture as? UIScreenEdgePanGestureRecognizer else { return true }
        return pan.edges == .left ? webView.canGoBack : webView.canGoForward
    }

    @objc private func moved(_ pan: UIScreenEdgePanGestureRecognizer) {
        let isBack = pan.edges == .left
        let travelled = max(0, isBack ? pan.translation(in: root).x : -pan.translation(in: root).x)

        switch pan.state {
        case .began:
            isReady = false
            tick.prepare()
            arrow.image = UIImage(systemName: isBack ? "chevron.left" : "chevron.right")
            bubble.isHidden = false
            place(travelled, isBack, at: pan.location(in: root).y)
        case .changed:
            if (travelled >= Self.distance) != isReady {
                isReady.toggle()
                if isReady { tick.impactOccurred() }
            }
            place(travelled, isBack, at: pan.location(in: root).y)
        case .ended:
            bubble.isHidden = true
            if isReady {
                if isBack { webView.goBack() } else { webView.goForward() }
            }
        default:
            bubble.isHidden = true
        }
    }

    private func place(_ travelled: CGFloat, _ isBack: Bool, at y: CGFloat) {
        let out = min(travelled, Self.distance) / Self.distance * (Self.size + 12) - Self.size / 2
        bubble.center = CGPoint(x: isBack ? out : root.bounds.width - out, y: y)
        bubble.alpha = isReady ? 1 : 0.7
        bubble.backgroundColor = isReady ? UIColor(red: 0.82, green: 0.18, blue: 0, alpha: 1) : .systemGray
    }
}

extension UIColor {
    convenience init(_ colour: PageColours.Colour) {
        self.init(red: CGFloat(colour.red) / 255, green: CGFloat(colour.green) / 255, blue: CGFloat(colour.blue) / 255, alpha: 1)
    }
}
