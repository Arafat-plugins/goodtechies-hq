<script setup lang="ts">
import { AppWindow } from '@lucide/vue';
import type { ActivityDeleted, ActivityProgram } from '@/Components/Activity/activity';
import ActivityDelete from '@/Components/Activity/ActivityDelete.vue';
import EmptyState from '@/Components/EmptyState.vue';
import { formatDuration } from '@/Components/Timer/timer';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';

/**
 * The day's time per program in front, from the Windows timer app (December 2026 issue list,
 * phase 4): the program's name only — never a window title or a file. The same five-minute floor
 * and the same shares as the Websites table beside it.
 */
defineProps<{
    programs: ActivityProgram[];
    hidden: { count: number; seconds: number };
    minMinutes: number;
    /** Decision 13-13: deleted by the person. The time stays, the name does not. */
    deleted: ActivityDeleted;
    /** The day shown, `Y-m-d`. */
    date: string;
    canDelete?: boolean;
}>();

const headClass = 'text-xs uppercase text-muted-foreground';
</script>

<template>
    <Card class="min-w-0 gap-4">
        <CardHeader>
            <CardTitle class="text-sm font-medium">Programs</CardTitle>
        </CardHeader>
        <CardContent class="min-w-0">
            <Table v-if="programs.length > 0 || deleted.count > 0">
                <TableHeader>
                    <TableRow>
                        <TableHead :class="headClass">Program</TableHead>
                        <TableHead :class="[headClass, 'text-right']">Time</TableHead>
                        <TableHead :class="[headClass, 'text-right']">Share</TableHead>
                        <TableHead v-if="canDelete" class="w-10"><span class="sr-only">Delete</span></TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    <TableRow v-for="row in programs" :key="row.program">
                        <TableCell class="max-w-0 truncate font-medium" :title="row.program">{{ row.program }}</TableCell>
                        <TableCell class="text-right tabular-nums">{{ formatDuration(row.seconds) }}</TableCell>
                        <TableCell class="text-right tabular-nums">{{ row.share }} %</TableCell>
                        <TableCell v-if="canDelete" class="py-1 text-right">
                            <ActivityDelete kind="program" :name="row.program" :date="date" />
                        </TableCell>
                    </TableRow>
                    <TableRow v-if="deleted.count > 0" class="text-muted-foreground" data-activity-deleted>
                        <TableCell>Deleted{{ deleted.count > 1 ? ` (${deleted.count})` : '' }}</TableCell>
                        <TableCell class="text-right tabular-nums">{{ formatDuration(deleted.seconds) }}</TableCell>
                        <TableCell class="text-right tabular-nums">{{ deleted.share }} %</TableCell>
                        <TableCell v-if="canDelete" />
                    </TableRow>
                </TableBody>
            </Table>
            <EmptyState v-else :icon="AppWindow" title="No program used for five minutes or more this day" />

            <div class="mt-3 flex flex-col gap-1 text-xs text-muted-foreground">
                <p v-if="hidden.count > 0">
                    {{ hidden.count }} {{ hidden.count === 1 ? 'program' : 'programs' }} under {{ minMinutes }} minutes not shown
                    ({{ formatDuration(hidden.seconds) }} in all).
                </p>
                <p>Recorded by the goodERP Timer app for Windows while the timer runs: the program's name only.</p>
            </div>
        </CardContent>
    </Card>
</template>
