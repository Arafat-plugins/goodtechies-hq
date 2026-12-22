// stopNotice.js — saying WHY a timer stopped when the person did not stop it
// (December 2026 issue list, phase 2: "remote user er extension timer naki majhe
// majhe off hoye jay").
//
// The server ends a session on its own in one case the person cannot see: it
// stopped hearing from this browser for longer than the timeout (the computer
// slept, went offline for good, or Chrome was closed). When the extension
// reconnects and proves it kept recording, the server carries the session on
// instead, so what is left to explain is a real stop. The State's `last_stop`
// (docs/extension-api.md §4) says how the last session ended; these two pure
// functions turn it into the notification and the popup line.

import { TEXT } from '../ui/text.js';

function clock(iso) {
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return '';
    }
    return date.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
}

/** The server stopped this entry by itself (`by_server`), and nothing runs now. */
function serverStop(state) {
    if (!state || typeof state !== 'object' || state.running) {
        return null;
    }
    const stop = state.last_stop;
    return stop && stop.by_server === true && typeof stop.ended_at === 'string' ? stop : null;
}

/**
 * The notification to show when an update moves the timer from running to a
 * stop the SERVER made — or null. A stop the person pressed, a pause, or a
 * state that was not running before says nothing.
 *
 * @returns {{ title: string, message: string } | null}
 */
export function stopNotice(before, after) {
    const wasRunning = before?.running?.state === 'running';
    const stop = serverStop(after);
    if (!wasRunning || !stop || stop.entry_id !== before.running.id) {
        return null;
    }
    return {
        title: TEXT.STOPPED_TITLE,
        // The task's own name goes in last, so nothing in it is mistaken for a placeholder.
        message: TEXT.STOPPED_MESSAGE
            .replace('HH:MM', clock(stop.ended_at))
            .replace('N_MINUTES', String(after.heartbeat_timeout_minutes ?? 5))
            .replace('TASK_NAME', () => stop.task ?? TEXT.STOPPED_TASK_FALLBACK),
    };
}

/** The popup's line while nothing runs, after a stop the server made — or null. */
export function stopLine(state) {
    const stop = serverStop(state);
    if (!stop) {
        return null;
    }
    return TEXT.STOPPED_LINE
        .replace('HH:MM', clock(stop.ended_at))
        .replace('N_MINUTES', String(state.heartbeat_timeout_minutes ?? 5));
}
