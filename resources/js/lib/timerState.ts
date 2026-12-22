/**
 * What the browser remembers about a timer session it could not deliver.
 *
 * ## `localStorage` is a cache of intent, never the truth
 *
 * The truth is `time_entries` on the server. This exists for one case: a laptop that was
 * closed, or a connection that dropped, while a session was going. It holds the `client_uuid`
 * the widget generated before the session started, the pings it could not send, and the stop
 * it never managed to post — and on reconnect it replays all of that to
 * `POST /employee/time/replay` and then takes whatever the server says back.
 *
 * The server wins every conflict. Nothing here is ever displayed as a total, nothing here is
 * ever added to one, and the buffer is cleared the moment the server has acknowledged it.
 *
 * It lives in `lib/` with `tableState.ts`, `sidebarState.ts` and `theme.ts` because that is
 * where every `localStorage` key in this application lives (DESIGN.md §5.9) — a key written
 * from a component is a key nobody can find, migrate or clear. Every call is wrapped: Safari's
 * private mode throws on write, a blocked-cookies setting throws on read, and neither is a
 * reason for the timer to stop working. A viewer who cannot store simply loses the buffer, and
 * the watchdog then ends their session at its last delivered heartbeat — which is exactly what
 * the watchdog is for.
 */

/** `hq.timer.session` — the one buffered session. There is only ever one; the index says so. */
const SESSION_KEY = 'hq.timer.session';

/** `hq.timer.bar` — `'0'` when the viewer has hidden the persistent bar. Personal, not shared. */
const BAR_KEY = 'hq.timer.bar';

/**
 * A session as the browser has it. Every field is the CLIENT's account, and the server treats
 * it as a claim to be checked against `heartbeats` rather than as a record.
 */
export interface BufferedSession {
    clientUuid: string;
    taskId: number;
    /** ISO, from the client's clock. The server clamps anything in the future. */
    startedAt: string;
    /** Pings that never reached the server. The only part of this the server treats as evidence. */
    heartbeats: string[];
    pausedSeconds: number;
    /** Set when the session ended while offline. A claim, capped at the last heartbeat. */
    stoppedAt: string | null;
    /**
     * Whose session this is (`auth.user.id` when it was written). A buffer is replayed only by
     * its owner, so on a shared PC one person's tracked time is never sent as another's. `null`
     * for a buffer written before the field existed — those still replay, as they always did.
     */
    userId?: number | null;
}

/**
 * A fortnight of once-a-minute pings would be 20 000 entries, and the server only ever reads
 * the latest one. Keep the tail: the newest ping is the one that decides where the entry ends.
 */
const MAX_BUFFERED_HEARTBEATS = 2000;

function read(key: string): string | null {
    if (typeof window === 'undefined') {
        return null;
    }

    try {
        return window.localStorage.getItem(key);
    } catch {
        return null;
    }
}

function write(key: string, value: string): void {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        window.localStorage.setItem(key, value);
    } catch {
        /* Private mode: the buffer just does not survive. The watchdog covers the rest. */
    }
}

function remove(key: string): void {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        window.localStorage.removeItem(key);
    } catch {
        /* Nothing to do, and nothing that matters. */
    }
}

/**
 * The buffered session, or null.
 *
 * Anything that does not parse into the shape above is discarded rather than repaired: a
 * half-written record from a tab that was killed mid-write is not evidence of anything, and
 * feeding it to the replay endpoint would be feeding it a guess.
 */
export function readSession(): BufferedSession | null {
    const raw = read(SESSION_KEY);

    if (raw === null) {
        return null;
    }

    try {
        const parsed: unknown = JSON.parse(raw);

        if (typeof parsed !== 'object' || parsed === null) {
            return null;
        }

        const session = parsed as Partial<BufferedSession>;

        if (
            typeof session.clientUuid !== 'string' ||
            typeof session.taskId !== 'number' ||
            typeof session.startedAt !== 'string'
        ) {
            return null;
        }

        return {
            clientUuid: session.clientUuid,
            taskId: session.taskId,
            startedAt: session.startedAt,
            heartbeats: Array.isArray(session.heartbeats)
                ? session.heartbeats.filter((beat): beat is string => typeof beat === 'string')
                : [],
            pausedSeconds: typeof session.pausedSeconds === 'number' ? session.pausedSeconds : 0,
            stoppedAt: typeof session.stoppedAt === 'string' ? session.stoppedAt : null,
            userId: typeof session.userId === 'number' ? session.userId : null,
        };
    } catch {
        return null;
    }
}

export function writeSession(session: BufferedSession | null): void {
    if (session === null) {
        remove(SESSION_KEY);

        return;
    }

    write(
        SESSION_KEY,
        JSON.stringify({
            ...session,
            heartbeats: session.heartbeats.slice(-MAX_BUFFERED_HEARTBEATS),
        }),
    );
}

/**
 * Add an undelivered ping to the buffer, if there is a session to add it to.
 *
 * Not once the session has a `stoppedAt` (reliability slice 4): a ping after the stop would be
 * evidence the session went on after it ended, and the server ends an entry at its latest
 * evidence — so a tab left open offline after a Stop would add the minutes it sat there.
 */
export function bufferHeartbeat(at: string): void {
    const session = readSession();

    if (session === null || session.stoppedAt !== null) {
        return;
    }

    writeSession({ ...session, heartbeats: [...session.heartbeats, at] });
}

/* ------------------------------------------------------------ the start intent */

/** `hq.timer.start` — a Start the server has not yet confirmed. */
const START_KEY = 'hq.timer.start';

/**
 * Reliability slice 4: one `client_uuid` per start INTENT, not per request.
 *
 * Minted when the person presses Start and kept — here, so a reload keeps it too — across every
 * retry of that same start, until the server has answered. `TimerService::start()` hands back
 * the entry a uuid already made, so a retry whose first attempt DID land (its reply was the part
 * that got lost) lands on the same row instead of being refused as a second timer. A Start on a
 * different task is a new intent and gets a new uuid.
 *
 * This is deliberately not part of `BufferedSession`: a buffered session is replayed, and
 * replaying a start the server never confirmed would open an entry nobody saw start.
 */
export interface StartIntent {
    clientUuid: string;
    /** The task the start was for; null is "Start work" — general work (decision 13-03). */
    taskId: number | null;
    userId: number | null;
    /** `Date.now()` when the intent was minted. */
    createdAt: number;
}

/**
 * An intent older than this is discarded and the next Start mints a fresh uuid. A retry is a
 * matter of seconds or minutes; an intent from an hour ago could name a row the watchdog has
 * since stopped, and reusing it would "start" a timer that is already over.
 */
export const START_INTENT_MAX_AGE_MS = 10 * 60_000;

export function readStartIntent(): StartIntent | null {
    const raw = read(START_KEY);

    if (raw === null) {
        return null;
    }

    try {
        const parsed = JSON.parse(raw) as Partial<StartIntent> | null;

        if (
            parsed === null ||
            typeof parsed.clientUuid !== 'string' ||
            (typeof parsed.taskId !== 'number' && parsed.taskId !== null) ||
            typeof parsed.createdAt !== 'number'
        ) {
            return null;
        }

        // Stale (or from a clock that jumped backwards): not a retry of anything.
        const age = Date.now() - parsed.createdAt;

        if (age < 0 || age > START_INTENT_MAX_AGE_MS) {
            remove(START_KEY);

            return null;
        }

        return {
            clientUuid: parsed.clientUuid,
            taskId: parsed.taskId,
            userId: typeof parsed.userId === 'number' ? parsed.userId : null,
            createdAt: parsed.createdAt,
        };
    } catch {
        return null;
    }
}

export function writeStartIntent(intent: StartIntent | null): void {
    if (intent === null) {
        remove(START_KEY);

        return;
    }

    write(START_KEY, JSON.stringify(intent));
}

export function readBarVisible(): boolean {
    return read(BAR_KEY) !== '0';
}

export function writeBarVisible(visible: boolean): void {
    write(BAR_KEY, visible ? '1' : '0');
}
