<script setup lang="ts">
import { computed, ref } from 'vue';
import AttachmentCard from '@/Components/Messages/AttachmentCard.vue';
import type { ThreadAttachment } from '@/Components/Messages/messages';
import { Button } from '@/Components/ui/button';
import { cn } from '@/lib/utils';

/**
 * Several pictures sent in one message, side by side as equal tiles that wrap onto the next
 * line — the client's reference (2026-10-15), in a task's discussion and on the Messages page.
 * Each tile is a cropped preview; clicking one opens it full size in the lightbox, with the
 * conversation's other pictures a swipe away (AttachmentCard owns that). Files that are not
 * pictures are not drawn here: they keep their own cards under the tiles.
 *
 * On a phone the tiles are small squares, two or three to a row: one full tile per row made ten
 * photos five screens long. A message can hold a hundred, so past `FOLD` the rest wait behind a
 * button — the lightbox still slides through every one (13-14).
 */
const props = defineProps<{
    files: ThreadAttachment[];
}>();

const FOLD = 12;

const open = ref(false);
const shown = computed(() => (open.value ? props.files : props.files.slice(0, FOLD)));
const pair = computed(() => props.files.length === 2 || props.files.length === 4);
</script>

<template>
    <div class="flex min-w-0 flex-col gap-1.5">
        <ul
            :class="cn('grid w-60 max-w-full min-w-0 gap-1 sm:flex sm:w-auto sm:flex-wrap sm:gap-2', pair ? 'grid-cols-2' : 'grid-cols-3')"
            :aria-label="`${files.length} photos`"
        >
            <li
                v-for="file in shown"
                :key="file.id"
                class="aspect-square min-w-0 overflow-hidden rounded-lg border sm:aspect-auto sm:h-32 sm:w-44 sm:max-w-full"
            >
                <AttachmentCard :file="file" inline bare thumb />
            </li>
        </ul>
        <Button
            v-if="files.length > FOLD"
            type="button"
            size="sm"
            variant="outline"
            class="self-start"
            :aria-expanded="open"
            @click="open = !open"
        >
            {{ open ? 'Show fewer' : `Show all ${files.length} photos` }}
        </Button>
    </div>
</template>
