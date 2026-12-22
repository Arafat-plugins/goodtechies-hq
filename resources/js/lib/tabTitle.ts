/**
 * The unread count in the browser tab's title — "(3) Messages — goodERP" — the way Facebook and
 * Telegram Web show it (December 2026 issue list, phase 1).
 *
 * Two counts feed it: the bell's unread notifications and the Messages total less the
 * conversation on screen — the same two numbers the top bar shows, so the title and the badges
 * cannot disagree. Inertia's `title` callback (app.ts) passes every page title through
 * `titleWithCount()`, and a change of either count rewrites `document.title` at once, which is
 * what makes it visible from another tab.
 */

export type TitleCountSource = 'bell' | 'messages';

const counts: Record<TitleCountSource, number> = { bell: 0, messages: 0 };

/** The page's own title, without the count. */
let base = '';

const PREFIX = /^\(\d+\)\s+/;

function render(): string {
    const total = counts.bell + counts.messages;

    return total > 0 ? `(${total}) ${base}` : base;
}

/** Inertia's `title` callback: remember the page's title and return it with the count. */
export function titleWithCount(title: string): string {
    base = title.replace(PREFIX, '');

    return render();
}

/** One of the two counts moved. */
export function setTitleCount(source: TitleCountSource, count: number): void {
    const next = Math.max(0, Math.floor(count));

    if (counts[source] === next || typeof document === 'undefined') {
        return;
    }

    counts[source] = next;

    // The first page's title is server-rendered, before Inertia has called the callback.
    if (base === '') {
        base = document.title.replace(PREFIX, '');
    }

    document.title = render();
}
