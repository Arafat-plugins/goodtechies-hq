<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, ImageOff, Trash2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import type { ActivityScreenshot, ActivityScreenshots } from '@/Components/Activity/activity';
import { formatDuration } from '@/Components/Timer/timer';
import { Button } from '@/Components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/Components/ui/dialog';

/**
 * The day's screenshots from the Windows timer (decision 13-11): seen by the person and an Admin.
 * The person may delete one, and is told first that its work time goes with it. A deleted one
 * keeps its place, so an Admin sees that it was deleted and how much time went.
 */
const props = defineProps<{
    screenshots: ActivityScreenshots;
    /** Whose day it is, for the Admin's sentences. */
    name: string;
}>();

const kept = computed(() => props.screenshots.items.filter((shot) => shot.deleted_at === null));
const openId = ref<number | null>(null);
const current = computed(() => kept.value.find((shot) => shot.id === openId.value) ?? null);
const index = computed(() => kept.value.findIndex((shot) => shot.id === openId.value));
const confirming = ref(false);
const deleting = ref(false);

function clock(iso: string): string {
    return new Date(iso).toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit', hour12: true });
}

function picture(shot: ActivityScreenshot): string {
    return `/time/screenshots/${shot.id}`;
}

function show(shot: ActivityScreenshot | undefined): void {
    confirming.value = false;
    openId.value = shot?.id ?? null;
}

function remove(shot: ActivityScreenshot): void {
    router.delete(`/employee/time/screenshots/${shot.id}`, {
        preserveScroll: true,
        onStart: () => (deleting.value = true),
        onFinish: () => (deleting.value = false),
        onSuccess: () => show(undefined),
    });
}
</script>

<template>
    <Card class="min-w-0 gap-4" data-activity-screenshots>
        <CardHeader class="min-w-0">
            <CardTitle class="text-sm font-medium">Screenshots</CardTitle>
        </CardHeader>
        <CardContent class="flex min-w-0 flex-col gap-3">
            <ul v-if="screenshots.items.length > 0" class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4">
                <li v-for="shot in screenshots.items" :key="shot.id" class="min-w-0">
                    <button
                        v-if="shot.deleted_at === null"
                        type="button"
                        class="block w-full overflow-hidden rounded-md border outline-none focus-visible:ring-3 focus-visible:ring-ring"
                        @click="show(shot)"
                    >
                        <img
                            :src="picture(shot)"
                            :alt="`Screenshot at ${clock(shot.taken_at)}`"
                            loading="lazy"
                            class="aspect-video w-full bg-muted object-contain"
                        />
                    </button>
                    <div
                        v-else
                        class="flex aspect-video w-full flex-col items-center justify-center gap-1 rounded-md border border-dashed bg-muted px-2 text-center text-xs text-muted-foreground"
                        data-screenshot-deleted
                    >
                        <ImageOff class="size-4 shrink-0" aria-hidden="true" />
                        <span>Deleted, {{ formatDuration(shot.removed_seconds) }} removed</span>
                    </div>
                    <p class="mt-1 text-xs text-muted-foreground tabular-nums">{{ clock(shot.taken_at) }}</p>
                </li>
            </ul>
            <p v-else class="py-4 text-center text-sm text-muted-foreground">No screenshots on this day.</p>

            <p v-if="screenshots.enabled && !screenshots.notice_seen" class="text-xs text-muted-foreground">
                {{ screenshots.can_delete ? 'You have' : `${name} has` }} not confirmed the screenshot notice in the Windows timer yet, so none are taken.
            </p>
            <p class="text-xs text-muted-foreground">Blurred, and deleted after {{ screenshots.keep_days }} days.</p>
        </CardContent>

        <Dialog :open="current !== null" @update:open="(open: boolean) => !open && show(undefined)">
            <DialogContent v-if="current" class="sm:max-w-3xl">
                <DialogHeader>
                    <DialogTitle class="tabular-nums">{{ clock(current.taken_at) }}</DialogTitle>
                    <DialogDescription>
                        <template v-if="confirming">
                            The work time from {{ clock(current.from) }} to {{ clock(current.to) }} is removed with it. Your administrator sees that it was deleted. This cannot be undone.
                        </template>
                        <template v-else>Screenshot {{ index + 1 }} of {{ kept.length }}</template>
                    </DialogDescription>
                </DialogHeader>

                <img :src="picture(current)" :alt="`Screenshot at ${clock(current.taken_at)}`" class="max-h-[65vh] w-full rounded-md border bg-muted object-contain" />

                <DialogFooter class="sm:justify-between">
                    <div class="flex gap-2">
                        <Button type="button" variant="outline" size="icon" aria-label="Previous screenshot" :disabled="index <= 0" @click="show(kept[index - 1])">
                            <ChevronLeft aria-hidden="true" />
                        </Button>
                        <Button type="button" variant="outline" size="icon" aria-label="Next screenshot" :disabled="index >= kept.length - 1" @click="show(kept[index + 1])">
                            <ChevronRight aria-hidden="true" />
                        </Button>
                    </div>
                    <div v-if="screenshots.can_delete" class="flex gap-2">
                        <template v-if="confirming">
                            <Button type="button" variant="outline" @click="confirming = false">Keep it</Button>
                            <Button type="button" variant="destructive" :disabled="deleting" @click="remove(current)">Delete with its time</Button>
                        </template>
                        <Button v-else type="button" variant="outline" @click="confirming = true">
                            <Trash2 aria-hidden="true" />
                            Delete
                        </Button>
                    </div>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </Card>
</template>
