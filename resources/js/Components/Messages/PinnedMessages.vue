<script setup lang="ts">
import { Pin, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import { replyExcerpt, type ThreadReplyTo } from '@/Components/Messages/messages';
import { Button } from '@/Components/ui/button';

/**
 * A task's pinned comments (decision 13-14), above its discussion: the latest pin, and the others
 * behind "Show all". A line goes to its comment; the X takes the pin off, for whoever may pin.
 */
const props = defineProps<{ pinned: ThreadReplyTo[]; canUnpin: boolean }>();

const emit = defineEmits<{ jump: [id: number]; unpin: [id: number] }>();

const open = ref(false);
const shown = computed(() => (open.value ? props.pinned : props.pinned.slice(0, 1)));
</script>

<template>
    <section
        v-if="pinned.length > 0"
        aria-label="Pinned comments"
        class="flex min-w-0 shrink-0 flex-col rounded-md border bg-muted/40 py-1"
        data-testid="pinned-messages"
    >
        <ul class="flex max-h-48 min-w-0 list-none flex-col overflow-y-auto">
            <li v-for="message in shown" :key="message.id" class="flex min-w-0 items-center gap-1 pr-1 pl-2">
                <Pin class="size-3.5 shrink-0 text-muted-foreground" aria-hidden="true" />
                <button
                    type="button"
                    class="flex min-h-9 min-w-0 flex-1 flex-col justify-center rounded-md px-1.5 py-1 text-left hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring focus-visible:outline-none"
                    @click="emit('jump', message.id)"
                >
                    <span class="w-full truncate text-xs font-medium">{{ message.author?.name ?? 'Somebody who has since left' }}</span>
                    <span class="w-full truncate text-xs text-muted-foreground">{{ replyExcerpt(message) }}</span>
                </button>
                <Button
                    v-if="canUnpin"
                    type="button"
                    size="icon-sm"
                    variant="ghost"
                    class="shrink-0 text-muted-foreground"
                    :aria-label="`Unpin: ${replyExcerpt(message)}`"
                    @click="emit('unpin', message.id)"
                >
                    <X aria-hidden="true" />
                </Button>
            </li>
        </ul>
        <Button
            v-if="pinned.length > 1"
            type="button"
            size="sm"
            variant="ghost"
            class="mx-1 self-start text-xs text-muted-foreground"
            :aria-expanded="open"
            @click="open = !open"
        >
            {{ open ? 'Show less' : `Show all ${pinned.length} pinned` }}
        </Button>
    </section>
</template>
