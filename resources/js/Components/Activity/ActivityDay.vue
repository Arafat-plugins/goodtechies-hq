<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { Coffee, Flag } from '@lucide/vue';
import { computed } from 'vue';
import type { ActivityBreak, ActivityDayPayload, ActivityScreenshots, ActivitySession } from '@/Components/Activity/activity';
import ActivityDayTimeline from '@/Components/Activity/ActivityDayTimeline.vue';
import ActivityMonthCalendar from '@/Components/Activity/ActivityMonthCalendar.vue';
import ProgramTable from '@/Components/Activity/ProgramTable.vue';
import ScreenshotCard from '@/Components/Activity/ScreenshotCard.vue';
import SiteTable from '@/Components/Activity/SiteTable.vue';
import DateStepper from '@/Components/DateStepper.vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import type { StatusKey } from '@/Components/StatusBadge.vue';
import { entryTaskName } from '@/Components/Timer/mainTimer';
import { formatDuration } from '@/Components/Timer/timer';
import { Badge } from '@/Components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';

/**
 * One person's day: the totals in one line, a card per timer session with its minute bar, the
 * breaks and why (decision 13-03), and the website table. Shared by "My activity" and the
 * Admin's activity page. A day that finished early says so, with the reason written for it.
 */
const props = defineProps<{
    activity: ActivityDayPayload;
    screenshots?: ActivityScreenshots | null;
    /** The person's own page: they may delete a program or website (decision 13-13). */
    canDelete?: boolean;
}>();

const page = usePage();

/** The same page on another day: this page's path with `?date=`. */
function dayHref(date?: string): string {
    const path = page.url.split('?')[0];

    return date ? `${path}?date=${date}` : path;
}

const summaryLine = computed(() => {
    const s = props.activity.summary;

    return [
        `${formatDuration(s.tracked_seconds)} tracked`,
        `${formatDuration(s.active_minutes * 60)} active`,
        `${formatDuration(s.media_minutes * 60)} video or audio`,
        `${formatDuration(s.call_minutes * 60)} call`,
        `${formatDuration(s.idle_minutes * 60)} idle (${s.idle_percent} %)`,
    ].join(' · ');
});

function clock(iso: string): string {
    return new Date(iso).toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit', hour12: true });
}

/** This page's path, for the calendar's `?date=` links. */
const path = computed(() => page.url.split('?')[0]);

function span(session: ActivitySession): string {
    return `${clock(session.started_at)} – ${session.ended_at ? clock(session.ended_at) : 'now'}`;
}

/** Decision 13-03. Absent on a payload built before the main timer is the same as none. */
const breaks = computed<ActivityBreak[]>(() => props.activity.breaks ?? []);
const earlyFinish = computed(() => props.activity.early_finish ?? null);

function breakSpan(item: ActivityBreak): string {
    return `${clock(item.started_at)} – ${item.ended_at ? clock(item.ended_at) : 'now'}`;
}

const STATE_STATUS: Record<ActivitySession['state'], StatusKey> = {
    running: 'progress',
    paused: 'changes',
    stopped: 'done',
};
</script>

<template>
    <div class="flex min-w-0 flex-col gap-4">
        <DateStepper
            :label="activity.date.label"
            :previous-href="dayHref(activity.date.previous)"
            :next-href="dayHref(activity.date.next)"
            :today-href="activity.date.value !== activity.date.today ? dayHref() : null"
        />

        <!-- Decision 13-03: a short day says so, with the reason written for it. Words, not a tint alone. -->
        <p
            v-if="earlyFinish"
            class="flex min-w-0 items-start gap-2 rounded-md bg-status-review-bg px-3 py-2 text-sm text-status-review-fg"
            data-activity-early-finish
        >
            <Flag class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <span class="min-w-0 break-words">
                <span class="font-medium tabular-nums">Finished early: {{ formatDuration(earlyFinish.worked_seconds) }} of {{ formatDuration(earlyFinish.target_seconds) }}.</span>
                Reason: {{ earlyFinish.reason }}
            </span>
        </p>

        <!-- Polish 031: one day, one line — and the month beside it as a calendar. -->
        <div class="grid min-w-0 items-start gap-4 lg:grid-cols-[minmax(0,1fr)_22rem]">
            <div class="flex min-w-0 flex-col gap-4">
                <Card class="min-w-0 gap-4">
                    <CardHeader class="min-w-0">
                        <CardTitle class="text-sm font-medium">The day</CardTitle>
                        <p class="text-xs text-muted-foreground tabular-nums">{{ summaryLine }}</p>
                    </CardHeader>
                    <CardContent class="flex min-w-0 flex-col gap-4">
                        <ActivityDayTimeline v-if="activity.sessions.length" :sessions="activity.sessions" />
                        <p v-else class="py-6 text-center text-sm text-muted-foreground">Nothing was tracked on this day.</p>

                        <Table v-if="activity.sessions.length">
                            <TableHeader>
                                <TableRow>
                                    <TableHead class="text-xs text-muted-foreground uppercase">Time</TableHead>
                                    <TableHead class="text-xs text-muted-foreground uppercase">Task</TableHead>
                                    <TableHead class="text-right text-xs text-muted-foreground uppercase">Length</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                <TableRow v-for="session in activity.sessions" :key="session.id">
                                    <TableCell class="align-top tabular-nums max-sm:whitespace-normal">{{ span(session) }}</TableCell>
                                    <TableCell class="min-w-0 align-top whitespace-normal">
                                        <div class="flex min-w-0 flex-wrap items-center gap-2">
                                            <span class="font-medium break-words">{{ entryTaskName(session.task) }}</span>
                                            <span v-if="session.project" class="text-muted-foreground">{{ session.project.name }}</span>
                                            <StatusBadge :status="STATE_STATUS[session.state]" :label="session.state_label" size="sm" />
                                            <Badge v-if="!session.has_activity_data" variant="outline">No activity data</Badge>
                                        </div>
                                    </TableCell>
                                    <TableCell class="text-right align-top tabular-nums">{{ formatDuration(session.elapsed_seconds) }}</TableCell>
                                </TableRow>
                            </TableBody>
                        </Table>
                    </CardContent>
                </Card>

                <!-- Decision 13-03: every break and why. No breaks, no section. -->
                <Card v-if="breaks.length > 0" class="min-w-0 gap-4" data-activity-breaks>
                    <CardHeader class="min-w-0">
                        <CardTitle class="flex items-center gap-2 text-sm font-medium">
                            <Coffee class="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
                            Breaks
                        </CardTitle>
                    </CardHeader>
                    <CardContent class="min-w-0">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead class="text-xs text-muted-foreground uppercase">Time</TableHead>
                                    <TableHead class="text-xs text-muted-foreground uppercase">Reason</TableHead>
                                    <TableHead class="text-right text-xs text-muted-foreground uppercase">Length</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                <TableRow v-for="item in breaks" :key="item.started_at">
                                    <TableCell class="whitespace-nowrap tabular-nums">{{ breakSpan(item) }}</TableCell>
                                    <TableCell class="min-w-0 whitespace-normal">
                                        <span class="font-medium">{{ item.label }}</span>
                                        <span v-if="item.note" class="block text-xs break-words text-muted-foreground">{{ item.note }}</span>
                                    </TableCell>
                                    <TableCell class="text-right tabular-nums">{{ formatDuration(item.seconds) }}</TableCell>
                                </TableRow>
                            </TableBody>
                        </Table>
                    </CardContent>
                </Card>

                <!-- Decision 13-11: the person's own, and the Admin's. Off and none kept: no section. -->
                <ScreenshotCard
                    v-if="screenshots && (screenshots.enabled || screenshots.items.length > 0)"
                    :screenshots="screenshots"
                    :name="activity.employee.name"
                />

                <!-- December 2026 issue list, phase 4: shown only when the Windows timer app sent programs. -->
                <ProgramTable
                    v-if="activity.programs.length > 0 || activity.programs_hidden.count > 0 || activity.deleted.programs.count > 0"
                    :programs="activity.programs"
                    :hidden="activity.programs_hidden"
                    :min-minutes="activity.sites_hidden.min_minutes"
                    :deleted="activity.deleted.programs"
                    :date="activity.date.value"
                    :can-delete="canDelete"
                />
                <SiteTable
                    :sites="activity.sites"
                    :hidden="activity.sites_hidden"
                    :programs-shown="activity.programs.length > 0"
                    :deleted="activity.deleted.sites"
                    :date="activity.date.value"
                    :can-delete="canDelete"
                />
            </div>

            <ActivityMonthCalendar
                :month="activity.month"
                :selected="activity.date.value"
                :today="activity.date.today"
                :path="path"
            />
        </div>
    </div>
</template>
