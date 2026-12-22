<script setup lang="ts">
import { AppWindow } from '@lucide/vue';
import type { ActivityProgram } from '@/Components/Activity/activity';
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
}>();

const headClass = 'text-xs uppercase text-muted-foreground';
</script>

<template>
    <Card class="min-w-0 gap-4">
        <CardHeader>
            <CardTitle class="text-sm font-medium">Programs</CardTitle>
        </CardHeader>
        <CardContent class="min-w-0">
            <Table v-if="programs.length > 0">
                <TableHeader>
                    <TableRow>
                        <TableHead :class="headClass">Program</TableHead>
                        <TableHead :class="[headClass, 'text-right']">Time</TableHead>
                        <TableHead :class="[headClass, 'text-right']">Share</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    <TableRow v-for="row in programs" :key="row.program">
                        <TableCell class="max-w-0 truncate font-medium" :title="row.program">{{ row.program }}</TableCell>
                        <TableCell class="text-right tabular-nums">{{ formatDuration(row.seconds) }}</TableCell>
                        <TableCell class="text-right tabular-nums">{{ row.share }} %</TableCell>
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
