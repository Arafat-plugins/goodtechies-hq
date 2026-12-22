import { adoptBackgroundInbox } from '@/Components/Realtime/shell';
import { isSessionLive } from '@/lib/session';

/**
 * A goodERP tab in the BACKGROUND keeps its unread counts moving (December 2026 issue list,
 * phase 1: *"onno tab thakle ashena … facebook er moto real time vabe ashte hobe"*).
 *
 * Every live screen stops reading while its tab is hidden (`useLiveRefresh`), and that is right
 * for screens: a thread re-read behind a hidden tab would mark messages read that nobody has
 * looked at. But it also meant the chime and the badge waited for the tab to come back. So a
 * hidden tab asks `GET /live/unread` — the two counts and nothing else, read-only — every
 * `BACKGROUND_POLL_MS`, and at once when the socket rings (`readUnreadNow`, called by the bell's
 * `inbox.message` handler while hidden). The answers go to the same places the visible reads
 * go, so the chime's rules (`lib/sound.ts`: one chime per arrival, shared across tabs) and the
 * tab title (`lib/tabTitle.ts`) apply unchanged.
 *
 * Chrome slows a timer in a tab hidden for over five minutes to once a minute; the socket path
 * is what keeps it instant there.
 */

export const BACKGROUND_POLL_MS = 20_000;

interface UnreadPayload {
    unreadMessages: number;
    unreadByConversation: Record<string, number>;
    unreadNotifications: number;
}

let started = false;
let timer: ReturnType<typeof setInterval> | null = null;
let inFlight = false;
let onBell: ((count: number) => void) | null = null;

function hidden(): boolean {
    return typeof document !== 'undefined' && document.visibilityState === 'hidden';
}

/** Read the two counts now. Quietly does nothing when signed out or when a read is already out. */
export async function readUnreadNow(): Promise<void> {
    if (inFlight || !isSessionLive()) {
        return;
    }

    inFlight = true;

    try {
        const response = await fetch('/live/unread', {
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });

        if (!response.ok) {
            return;
        }

        const payload = (await response.json()) as UnreadPayload;

        adoptBackgroundInbox(payload.unreadMessages, payload.unreadByConversation ?? {});
        onBell?.(payload.unreadNotifications);
    } catch {
        // Offline or the server is away: the next tick, or the tab coming back, asks again.
    } finally {
        inFlight = false;
    }
}

function sync(): void {
    if (hidden()) {
        if (timer === null) {
            timer = setInterval(() => void readUnreadNow(), BACKGROUND_POLL_MS);
        }

        return;
    }

    if (timer !== null) {
        clearInterval(timer);
        timer = null;
    }
}

/**
 * Start once per page load (the bell calls it). `bell` receives the notification count; the
 * message count goes to the shell's own state.
 */
export function startBackgroundUnread(bell: (count: number) => void): void {
    onBell = bell;

    if (started || typeof document === 'undefined') {
        return;
    }

    started = true;
    document.addEventListener('visibilitychange', sync);
    sync();
}
