// mainTimer.js — the main timer's controls (docs/extension-api.md §4a, decision 13-03).
//
// A remote person's day is ONE main timer: Start work → (switch tasks, breaks with a
// reason) → End day. These pure functions decide what the popup shows for a State and
// check what it sends; the popup only puts their answers on screen.

import { TEXT } from '../ui/text.js';

export const EARLY_REASON_MIN = 3;
export const EARLY_REASON_MAX = 500;
export const BREAK_NOTE_MAX = 200;

const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/** The running entry's name: its task, or "General work" when `running.task` is null. */
export function taskLabel(running) {
    return running?.task?.name || TEXT.GENERAL_WORK;
}

/** The short day a reason is owed for, or null when there is none (or it is malformed). */
export function earlyFinishOf(state) {
    const early = state?.early_finish ?? null;
    return early && typeof early === 'object' && typeof early.date === 'string' ? early : null;
}

/**
 * What the popup shows for a State.
 *   start   — nothing running: Start work (asking the early-finish reason first when owed)
 *   working — running: Break, End day, the task switcher, Stop task when a task runs
 *   break   — paused: "On a break: …", Back to work, End day
 */
export function controlsFor(state) {
    const running = state?.running ?? null;
    if (running?.state === 'running') {
        return { mode: 'working', taskLabel: taskLabel(running), canSwitch: true, canStopTask: !!running.task, breakLabel: null, earlyFinish: null };
    }
    if (running?.state === 'paused') {
        const label = state.break?.label;
        return { mode: 'break', taskLabel: taskLabel(running), canSwitch: false, canStopTask: false, breakLabel: typeof label === 'string' && label ? label : null, earlyFinish: null };
    }
    return { mode: 'start', taskLabel: null, canSwitch: false, canStopTask: false, breakLabel: null, earlyFinish: earlyFinishOf(state) };
}

/** "H:MM", e.g. 12300 → "3:25" (minutes rounded down, never negative). */
export function formatHm(seconds) {
    const n = Math.floor(Number(seconds) || 0);
    const total = n > 0 ? n : 0;
    const h = Math.floor(total / 3600);
    const m = Math.floor((total % 3600) / 60);
    return `${h}:${String(m).padStart(2, '0')}`;
}

/** "2026-12-22" → "Tue 22 Dec"; anything else is returned as it came. */
export function formatDay(isoDate) {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(isoDate ?? ''));
    if (!match) {
        return String(isoDate ?? '');
    }
    const date = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3])));
    if (Number.isNaN(date.getTime())) {
        return String(isoDate);
    }
    return `${DAYS[date.getUTCDay()]} ${date.getUTCDate()} ${MONTHS[date.getUTCMonth()]}`;
}

/** "Your last working day (Tue 22 Dec) ended at 3:25 of 5:00. Why?" */
export function earlyFinishQuestion(early) {
    return TEXT.EARLY_QUESTION
        .replace('DATE', () => formatDay(early?.date))
        .replace('WORKED', () => formatHm(early?.worked_seconds))
        .replace('TARGET', () => formatHm(early?.target_seconds));
}

/** null when the early-finish reason can be sent, otherwise the message to show. */
export function earlyReasonError(text) {
    const length = String(text ?? '').trim().length;
    if (length < EARLY_REASON_MIN) {
        return TEXT.EARLY_REASON_SHORT;
    }
    if (length > EARLY_REASON_MAX) {
        return TEXT.EARLY_REASON_LONG;
    }
    return null;
}

/** The break reasons the server offers ({code, label, needs_note}); malformed ones are left out. */
export function breakReasons(state) {
    const list = Array.isArray(state?.break_reasons) ? state.break_reasons : [];
    return list.filter((r) => r && typeof r.code === 'string' && r.code !== '' && typeof r.label === 'string');
}

/**
 * The pause body's reason part for a chosen reason and note.
 * @returns {{payload: {reason: string, note?: string}} | {error: string}}
 */
export function breakPayload(reasons, code, note) {
    const reason = reasons.find((r) => r.code === code);
    if (!reason) {
        return { error: TEXT.BREAK_REASON_REQUIRED };
    }
    if (reason.needs_note !== true) {
        return { payload: { reason: reason.code } };
    }
    const text = String(note ?? '').trim();
    if (text === '') {
        return { error: TEXT.BREAK_NOTE_REQUIRED };
    }
    if (text.length > BREAK_NOTE_MAX) {
        return { error: TEXT.BREAK_NOTE_LONG };
    }
    return { payload: { reason: reason.code, note: text } };
}

/**
 * Today's time per task: the server's finished rows (`today.by_task`) with the running
 * entry's live `elapsed` added to its own row (a row of its own when it has none yet).
 * @returns {{taskId: number|null, label: string, seconds: number}[]}
 */
export function todayRows(state, elapsed) {
    const rows = [];
    for (const row of Array.isArray(state?.today?.by_task) ? state.today.by_task : []) {
        if (!row || typeof row !== 'object') {
            continue;
        }
        const taskId = row.task_id ?? null;
        rows.push({ taskId, label: taskId === null ? TEXT.GENERAL_WORK : (row.title || TEXT.GENERAL_WORK), seconds: Number(row.seconds) || 0 });
    }
    const running = state?.running ?? null;
    let live = null;
    if (running?.state === 'running' || running?.state === 'paused') {
        const taskId = running.task?.id ?? null;
        live = rows.find((row) => row.taskId === taskId) ?? null;
        if (live) {
            live.seconds += Number(elapsed) || 0;
        } else {
            live = { taskId, label: taskLabel(running), seconds: Number(elapsed) || 0 };
            rows.push(live);
        }
    }
    return rows.filter((row) => row.seconds > 0 || row === live);
}
