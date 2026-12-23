/**
 * When a rise in an unread count stays quiet (`lib/sound.ts` plays, this decides). No imports, so
 * `tests/js/chimeRules.test.ts` runs it as it is.
 */

export type ChimeSource = 'bell' | 'messages';

/** At most one chime of the same kind in this window. */
export const CHIME_QUIET_MS = 10_000;

/**
 * One DM is TWO rises: the bell gains a *message.received* row and the Messages total goes up —
 * read by different polls (15 s and 30 s) that can land up to one shell interval apart. So a rise
 * in the OTHER count within this window of a chime is taken for the same arrival and stays quiet —
 * unless it is known not to be (`aboutMessage` below).
 */
export const CHIME_SAME_ARRIVAL_MS = 30_000;

/** A rise to the very count another tab already chimed for stays quiet this long. */
export const SHARED_SAME_COUNT_MS = 5 * 60_000;

export interface Chime {
    at: number;
    source: ChimeSource;
    count: number;
    /**
     * Was it about a message? A bell rise whose newest row is a task, a comment, a leave request …
     * is `false`: it is nobody's other half. Absent when only a count was read, so nobody knows.
     */
    aboutMessage?: boolean;
}

/** Can these two be the two halves of one DM? Not when a bell chime is known to be something else. */
function sameArrivalPossible(a: Chime, b: Chime): boolean {
    return a.source !== b.source && a.aboutMessage !== false && b.aboutMessage !== false;
}

/**
 * Should `next` stay quiet, given the last chime heard from any goodERP tab in this browser?
 *
 * The client, 23 Dec 2026: messages rang in a background tab and other notifications did not.
 * Half of that was this rule: every notification within 30 s of a message was swallowed, whatever
 * it was about.
 */
export function chimeHeld(next: Chime, last: Chime | null): boolean {
    if (last === null) {
        return false;
    }

    const since = next.at - last.at;

    if (last.source === next.source) {
        return since < CHIME_QUIET_MS || (next.count === last.count && since < SHARED_SAME_COUNT_MS);
    }

    return sameArrivalPossible(next, last) && since < CHIME_SAME_ARRIVAL_MS;
}
