/**
 * One person's day of activity — the payload `BuildsActivityDay` sends to "My activity" and to
 * the Admin's activity page. Domains and states only: never a URL, a title, a score or a rank.
 */
import type { TimeDateNav } from '@/Components/Time/time';

export type ActivityState = 'active' | 'media' | 'call' | 'idle';

export type ActivitySiteKind = 'site' | 'other_app' | 'browser_internal' | 'private';

export interface ActivityMinute {
    minute: string;
    state: ActivityState;
    call_source: string | null;
    host: string | null;
}

export interface ActivitySession {
    id: number;
    task: { id: number; name: string } | null;
    project: { id: number; name: string } | null;
    started_at: string;
    ended_at: string | null;
    state: 'running' | 'paused' | 'stopped';
    state_label: string;
    elapsed_seconds: number;
    activity_source: 'extension' | 'web' | null;
    has_activity_data: boolean;
    minutes: ActivityMinute[];
}

export interface ActivitySummary {
    tracked_seconds: number;
    active_minutes: number;
    media_minutes: number;
    call_minutes: number;
    idle_minutes: number;
    idle_percent: number;
    discarded_seconds: number;
}

export interface ActivitySite {
    kind: ActivitySiteKind;
    host: string;
    seconds: number;
    share: number;
}

export interface ActivityLegendItem {
    state: ActivityState;
    label: string;
}

/** December 2026 issue list, phase 4: a program the Windows timer app saw in front, over the day. */
export interface ActivityProgram {
    program: string;
    seconds: number;
    share: number;
}

/** Decision 13-03: one break on the day — when, how long, and why. */
export interface ActivityBreak {
    started_at: string;
    /** Null while the break is still going. */
    ended_at: string | null;
    seconds: number;
    reason: string | null;
    /** The reason in words; "No reason given" when none was. */
    label: string;
    note: string | null;
}

/** Decision 13-03: the day finished below target, and the reason written the next morning. */
export interface ActivityEarlyFinish {
    reason: string;
    worked_seconds: number;
    target_seconds: number;
    written_at: string;
}

/** Decision 13-11: one blurred screenshot. Deleted by its owner: no picture, and the time that went with it. */
export interface ActivityScreenshot {
    id: number;
    taken_at: string;
    /** The 20 minutes it stands for. */
    from: string;
    to: string;
    deleted_at: string | null;
    removed_seconds: number;
}

/** Null for anybody who may not see them. */
export interface ActivityScreenshots {
    enabled: boolean;
    keep_days: number;
    /** The person has confirmed, in the Windows timer, that screenshots are taken. */
    notice_seen: boolean;
    can_delete: boolean;
    items: ActivityScreenshot[];
}

/** Decision 13-13: what the person deleted from the day: how many and how long, never which. */
export interface ActivityDeleted {
    count: number;
    seconds: number;
    share: number;
}

export interface ActivityDayPayload {
    date: TimeDateNav;
    employee: { id: number; name: string };
    sessions: ActivitySession[];
    summary: ActivitySummary;
    sites: ActivitySite[];
    /** Polish 031: websites left out for being under `min_minutes` in the day. */
    sites_hidden: { count: number; seconds: number; min_minutes: number };
    /** The Windows timer app's programs; empty for anybody who does not run it. */
    programs: ActivityProgram[];
    programs_hidden: { count: number; seconds: number };
    deleted: { programs: ActivityDeleted; sites: ActivityDeleted };
    /** Polish 031: the month around this day, tracked seconds per date. */
    month: { label: string; previous: string; next: string; days: { date: string; seconds: number }[] };
    legend: ActivityLegendItem[];
    /** Decision 13-03: the day's breaks, oldest first. */
    breaks: ActivityBreak[];
    /** Set only when the day finished early and its reason has been written. */
    early_finish: ActivityEarlyFinish | null;
}

const STATE_LABELS: Record<ActivityState, string> = {
    active: 'Active',
    media: 'Video or audio',
    call: 'Call',
    idle: 'Idle',
};

const STATE_CLASSES: Record<ActivityState, string> = {
    active: 'bg-chart-2',
    media: 'bg-chart-4',
    call: 'bg-chart-3',
    idle: 'bg-muted-foreground/40',
};

export function stateLabel(state: ActivityState): string {
    return STATE_LABELS[state];
}

/** Token classes only. A minute with no sample is a gap, drawn by the caller as `bg-transparent`. */
export function stateClass(state: ActivityState): string {
    return STATE_CLASSES[state];
}
