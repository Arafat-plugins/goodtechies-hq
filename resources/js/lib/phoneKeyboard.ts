/**
 * The iPhone app (decision 13-18): while the on-screen keyboard is up it covers the home bar, so
 * nothing has to keep clear of the bar. `data-keyboard` on `<html>` says so; `app.css` drops
 * `--home-bar` to 0 there, or the message box would float above the keyboard.
 */
const OPEN_FROM = 120; // less is a toolbar, not a keyboard

export function isKeyboardOpen(pageHeight: number, visibleHeight: number): boolean {
    return pageHeight - visibleHeight > OPEN_FROM;
}

export function followKeyboard(): void {
    const view = typeof window === 'undefined' ? null : window.visualViewport;

    if (!view) {
        return;
    }

    const root = document.documentElement;
    const follow = (): void => {
        root.toggleAttribute('data-keyboard', view.scale <= 1.01 && isKeyboardOpen(root.clientHeight, view.height));
    };

    view.addEventListener('resize', follow);
    follow();
}
