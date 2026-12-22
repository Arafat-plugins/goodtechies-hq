/**
 * The main timer's pure half (decision 13-03, docs/extension-api.md §4a): the new state types,
 * the words every client uses, and the checks the two dialogs run before they send. No Vue, no
 * Inertia — so `tests/js/mainTimer.test.ts` runs it with Node's own runner.
 *
 * A remote person's day is ONE main timer. `task: null` on a running entry (or on a stopped one)
 * is **general work** — the day going on with no task chosen — never "No task" and never a task
 * that was removed: a removed task takes its entries with it (`cascadeOnDelete`).
 */

/** One of the reasons a break may be taken for — `BreakReason::choices()`, sent in the state. */
export interface BreakReasonChoice {
    code: string;
    label: string;
    /** `other`: a note is required (≤ 200 characters). */
    needs_note: boolean;
}

/** The open break while the main timer is paused — `state.break`. */
export interface OpenBreak {
    reason: string | null;
    label: string;
    note: string | null;
    started_at: string;
}

/** The short day a reason is owed for — `state.early_finish`, only while nothing runs. */
export interface EarlyFinishOwed {
    /** `Y-m-d`, the day that ended early. */
    date: string;
    worked_seconds: number;
    target_seconds: number;
}

/** Finished, counted time per task today — `state.today.by_task`. `task_id` null = general work. */
export interface TodayByTask {
    task_id: number | null;
    title: string | null;
    project: string | null;
    seconds: number;
}

/** What the break dialog sends to `pause`. */
export interface BreakChoice {
    reason: string;
    note: string | null;
}

export const GENERAL_WORK_LABEL = 'General work';

/** `WorkDayService::assertMayStart` refuses under 3 trimmed characters; the request caps at 500. */
export const EARLY_REASON_MIN = 3;
export const EARLY_REASON_MAX = 500;

/** `PausesWithReason`: `note` max 200, required for `other`. */
export const BREAK_NOTE_MAX = 200;

/**
 * The server's list (`BreakReason::choices()`), used only until a state has arrived — the dialog
 * on a task card can open before the persistent timer's first read. The state's own list wins
 * whenever it is there.
 */
export const DEFAULT_BREAK_REASONS: readonly BreakReasonChoice[] = [
    { code: 'lunch', label: 'Lunch', needs_note: false },
    { code: 'prayer', label: 'Prayer', needs_note: false },
    { code: 'rest', label: 'Tea or rest', needs_note: false },
    { code: 'personal', label: 'Personal', needs_note: false },
    { code: 'other', label: 'Other', needs_note: true },
];

/** The name an entry's task reads as. A null task is general work. */
export function entryTaskName(task: { name: string } | null | undefined): string {
    return task?.name ?? GENERAL_WORK_LABEL;
}

/** "3:25" — hours and minutes, as the early-finish question reads them. */
export function formatHourMinute(seconds: number | null | undefined): string {
    const total = typeof seconds === 'number' && Number.isFinite(seconds) && seconds > 0 ? Math.floor(seconds) : 0;
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);

    return `${hours}:${String(minutes).padStart(2, '0')}`;
}

/**
 * "Mon 22 Dec" for a `Y-m-d` day. Built from the parts, never `new Date('2026-12-22')`, which is
 * midnight UTC and in a zone west of Greenwich reads as the day before.
 */
export function formatWorkDay(date: string): string {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(date);

    if (match === null) {
        return date;
    }

    const day = new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]));

    return new Intl.DateTimeFormat('en-GB', { weekday: 'short', day: 'numeric', month: 'short' }).format(day);
}

/** The question the early-finish dialog asks, in the owner's words (decision 13-03). */
export function earlyFinishQuestion(owed: EarlyFinishOwed | null | undefined): string {
    if (owed === null || owed === undefined) {
        return 'Your last working day ended early. Why?';
    }

    return `Your last working day (${formatWorkDay(owed.date)}) ended at ${formatHourMinute(owed.worked_seconds)} of ${formatHourMinute(owed.target_seconds)}. Why?`;
}

/** Whether a typed early-finish reason will be accepted: 3–500 characters once trimmed. */
export function earlyReasonValid(text: string): boolean {
    const length = text.trim().length;

    return length >= EARLY_REASON_MIN && length <= EARLY_REASON_MAX;
}

/**
 * The break dialog's answer, or null while it is not one the server would accept: a reason from
 * the list, and — when that reason needs one — a note of 1–200 characters. A note on a reason
 * that does not need one is kept (trimmed) if given, dropped if blank.
 */
export function breakChoice(reasons: readonly BreakReasonChoice[], code: string | null, note: string): BreakChoice | null {
    const choice = reasons.find((reason) => reason.code === code);

    if (choice === undefined) {
        return null;
    }

    const trimmed = note.trim();

    if (trimmed.length > BREAK_NOTE_MAX) {
        return null;
    }

    if (choice.needs_note && trimmed.length === 0) {
        return null;
    }

    return { reason: choice.code, note: trimmed.length === 0 ? null : trimmed };
}

/** "On a break: Lunch" — the paused main timer, in words. */
export function breakLine(open: OpenBreak | null | undefined): string {
    return open ? `On a break: ${open.label}` : 'On a break';
}

/**
 * The task id the offline replay can carry for an entry, or null when it cannot be replayed.
 * `POST /employee/time/replay` requires a task, so a general-work entry is not buffered: its
 * running timer is still shown, only the replay bookkeeping is skipped.
 */
export function replayTaskId(entry: { task: { id: number } | null; started_at: string | null }): number | null {
    if (entry.task === null || entry.started_at === null) {
        return null;
    }

    return entry.task.id;
}
