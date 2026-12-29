import type { NavGroup, NavItem } from '@/navigation/types';
import { isActiveItem, isLiveItem } from '@/navigation/types';

/**
 * The top bar's breadcrumb, derived from the nav tree and the current URL — never
 * hard-coded per page.
 *
 * Three crumbs at most: the nav group, the nav row, and one trailing crumb for what the
 * URL adds on top of that row (`/admin/clients/1` → the client's name, `/admin/clients/create`
 * → `Create`). The last crumb is always the current page and therefore never a link.
 *
 * Everything here is a pure function of its arguments, so it is unit-testable without a
 * browser: `buildBreadcrumbs(adminNav, '/admin/clients/1', …)` is the whole contract.
 */

export interface Crumb {
    label: string;
    /** Absent on the current page and on a group, which is a heading, not a route. */
    href?: string;
}

export interface BreadcrumbOptions {
    /** A crumb the page supplies itself; it wins over anything derived from the URL. */
    trailing?: string | null;
    /** The Inertia page props, used to name a record the URL only identifies by id. */
    pageProps?: Record<string, unknown> | null;
}

interface NavMatch {
    group: NavGroup;
    item: NavItem;
}

/** The path without its query string, which the matcher tolerates but slicing does not. */
export function pathOf(url: string): string {
    return url.split(/[?#]/)[0] ?? url;
}

/** Does the URL carry every query value this row's own link names? A row without a query always fits. */
function queryFits(url: string, href: string | undefined): boolean {
    const wanted = new URLSearchParams((href ?? '').split('?')[1] ?? '');
    const has = new URLSearchParams(url.split('#')[0]!.split('?')[1] ?? '');

    return [...wanted].every(([key, value]) => has.get(key) === value);
}

/**
 * The deepest live nav row this URL sits under. A row that names a query (`Users & Roles` is the
 * Employees list with `?view=access`) is matched on it, or the page wears the other row's name. Longest href wins, so `/admin/projects/1`
 * would prefer a future `/admin/projects/1/tasks` row over `/admin/projects`.
 */
export function matchNavItem(groups: NavGroup[], url: string): NavMatch | null {
    const path = pathOf(url);
    let best: NavMatch | null = null;

    for (const group of groups) {
        for (const item of group.items) {
            // activePrefix, not href: the Tasks row points at the Board but owns the List and
            // the Calendar too, and a breadcrumb on those must still find it.
            const claim = { ...item, href: pathOf(item.href ?? '') || undefined };

            if (!isLiveItem(item) || !isActiveItem(path, claim) || !queryFits(url, item.href)) {
                continue;
            }

            if (!best || (item.href?.length ?? 0) > (best.item.href?.length ?? 0)) {
                best = { group, item };
            }
        }
    }

    return best;
}

/** `1`, `42`, a uuid — a segment that identifies a record rather than naming a screen. */
export function isIdSegment(segment: string): boolean {
    return /^\d+$/.test(segment) || /^[0-9a-f]{8}-[0-9a-f]{4}-/i.test(segment);
}

/** `financial-reports` → `Financial reports`. Sentence case, not title case. */
export function humanizeSegment(segment: string): string {
    const words = segment.replace(/[-_]+/g, ' ').trim();

    return words.charAt(0).toUpperCase() + words.slice(1);
}

/**
 * The name of the one record this page is about, taken from the Inertia props the page already
 * receives. Two candidates is ambiguous, so it returns null and the caller falls back to the
 * id; no page has to be edited to get its own name in the breadcrumb.
 *
 * **Two shapes, because this repo serializes both.** A `JsonResource` sent whole arrives
 * wrapped — `{ data: { name } }`, what `ClientResource` and `ProjectResource` do — and a
 * resource sent through `->resolve()` arrives flat, which is what the Employees screens and
 * every `MeetingResource` collection do. Reading only the wrapped shape is why
 * `/admin/employees/3` said **"#3"** in the top bar while the page under it said *"Tapu"*: two
 * breadcrumbs for one record, on one screen, disagreeing.
 *
 * A flat candidate must carry an **`id` as well as a name**, which is what keeps this from
 * picking up a stray prop: `filters`, `options` and `weekdays` have no id, and a page's one
 * record does.
 */
export function resourceName(pageProps: Record<string, unknown> | null | undefined): string | null {
    if (!pageProps) {
        return null;
    }

    const found: string[] = [];

    for (const value of Object.values(pageProps)) {
        if (!value || typeof value !== 'object' || Array.isArray(value)) {
            continue;
        }

        const wrapped = (value as { data?: unknown }).data;
        const isWrapped = Boolean(wrapped) && typeof wrapped === 'object' && !Array.isArray(wrapped);

        const record = (isWrapped ? wrapped : value) as Record<string, unknown>;

        // A flat prop has to look like a record rather than like a bag of options.
        if (!isWrapped && record.id === undefined) {
            continue;
        }

        const name = record.name ?? record.title;

        if (typeof name === 'string' && name.trim() !== '') {
            found.push(name.trim());
        }
    }

    return found.length === 1 ? found[0]! : null;
}

/** What the URL adds beyond the matched nav row, as one crumb. */
export function trailingCrumb(
    url: string,
    href: string,
    pageProps?: Record<string, unknown> | null,
): string | null {
    const rest = pathOf(url).slice(href.length).replace(/^\/+|\/+$/g, '');

    if (rest === '') {
        return null;
    }

    const segments = rest.split('/');
    const last = segments[segments.length - 1]!;

    if (!isIdSegment(last)) {
        return humanizeSegment(last);
    }

    return resourceName(pageProps) ?? `#${last}`;
}

export function buildBreadcrumbs(
    groups: NavGroup[],
    url: string,
    options: BreadcrumbOptions = {},
): Crumb[] {
    const match = matchNavItem(groups, url);

    if (!match) {
        // The two live screens outside every role's nav tree: a person's own account, and a
        // person's own mail. Neither has a sidebar row — the bell is how the Notification
        // Center is reached, and the Admin sidebar's `Notifications` row is Phase 12's
        // per-type settings, a different screen that happens to share the word.
        const path = pathOf(url);

        if (path.startsWith('/profile')) {
            return [{ label: 'Profile' }];
        }

        return path.startsWith('/notifications') ? [{ label: 'Notifications' }] : [];
    }

    const crumbs: Crumb[] = [];
    const groupLabel = match.group.label;

    // A one-group nav has no sections to name (`Menu`), and a group that repeats its only
    // row's label ("Company / Company Dashboard") says nothing twice.
    if (groups.length > 1 && groupLabel.toLowerCase() !== match.item.label.toLowerCase()) {
        crumbs.push({ label: groupLabel });
    }

    crumbs.push({ label: match.item.title ?? match.item.label, href: match.item.href });

    const trailing =
        options.trailing?.trim() || trailingCrumb(url, pathOf(match.item.href!), options.pageProps);

    if (trailing) {
        crumbs.push({ label: trailing });
    }

    // The last crumb is the page you are on, so it is text, not a link.
    const last = crumbs[crumbs.length - 1]!;
    crumbs[crumbs.length - 1] = { label: last.label };

    return crumbs;
}
