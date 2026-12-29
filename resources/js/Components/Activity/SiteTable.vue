<script setup lang="ts">
import { Globe } from '@lucide/vue';
import type { ActivityDeleted, ActivitySite, ActivitySiteKind } from '@/Components/Activity/activity';
import ActivityDelete from '@/Components/Activity/ActivityDelete.vue';
import EmptyState from '@/Components/EmptyState.vue';
import { formatDuration } from '@/Components/Timer/timer';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';

/**
 * The day's time per website domain. Rows that are not a website carry a word instead of a host.
 */
defineProps<{
    sites: ActivitySite[];
    /** Polish 031: how many websites were left out for being under the minimum. */
    hidden?: { count: number; seconds: number; min_minutes: number };
    /** December 2026 issue list, phase 4: the Windows app's Programs table is on the page. */
    programsShown?: boolean;
    /** Decision 13-13: deleted by the person. The time stays, the name does not. */
    deleted: ActivityDeleted;
    /** The day shown, `Y-m-d`. */
    date: string;
    canDelete?: boolean;
}>();

const KIND_WORDS: Record<Exclude<ActivitySiteKind, 'site'>, string> = {
    // Polish 031: Chrome was not the window in front — the person was in another program
    // (Word, Photoshop, File Explorer…). Only the extension sends this; the Windows app names the program.
    other_app: 'Outside Chrome (other programs)',
    browser_internal: 'Browser pages',
    private: 'Private window',
};

function siteName(site: ActivitySite): string {
    return site.kind === 'site' ? site.host : KIND_WORDS[site.kind];
}

const headClass = 'text-xs uppercase text-muted-foreground';
</script>

<template>
    <Card class="min-w-0 gap-4">
        <CardHeader>
            <CardTitle class="text-sm font-medium">Websites</CardTitle>
        </CardHeader>
        <CardContent class="min-w-0">
            <Table v-if="sites.length > 0 || deleted.count > 0">
                <TableHeader>
                    <TableRow>
                        <TableHead :class="headClass">Website</TableHead>
                        <TableHead :class="[headClass, 'text-right']">Time</TableHead>
                        <TableHead :class="[headClass, 'text-right']">Share</TableHead>
                        <TableHead v-if="canDelete" class="w-10"><span class="sr-only">Delete</span></TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    <TableRow v-for="site in sites" :key="`${site.kind}-${site.host}`">
                        <TableCell class="max-w-0 truncate font-medium" :title="siteName(site)">
                            {{ siteName(site) }}
                        </TableCell>
                        <TableCell class="text-right tabular-nums">{{ formatDuration(site.seconds) }}</TableCell>
                        <TableCell class="text-right tabular-nums">{{ site.share }} %</TableCell>
                        <TableCell v-if="canDelete" class="py-1 text-right">
                            <ActivityDelete v-if="site.kind === 'site'" kind="site" :name="site.host" :date="date" />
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
            <EmptyState v-else :icon="Globe" title="No website time recorded for this day" />

            <div class="mt-3 flex flex-col gap-1 text-xs text-muted-foreground">
                <p v-if="hidden && hidden.count > 0">
                    {{ hidden.count }} {{ hidden.count === 1 ? 'website' : 'websites' }} under {{ hidden.min_minutes }} minutes not shown
                    ({{ formatDuration(hidden.seconds) }} in all).
                </p>
                <p v-if="programsShown && sites.some((site) => site.kind === 'other_app')">
                    “Outside Chrome” is time another program was in front — the Programs table above names them.
                </p>
                <p v-else-if="sites.some((site) => site.kind === 'other_app')">
                    “Outside Chrome” is time the computer was in use but Chrome was not the window in front — another
                    program was. The timer extension lives inside Chrome, so it cannot see which program that was.
                </p>
            </div>
        </CardContent>
    </Card>
</template>
