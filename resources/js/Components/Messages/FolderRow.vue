<script setup lang="ts">
import { ChevronDown } from '@lucide/vue';
import { type Component, computed } from 'vue';
import { conversationPreview, unreadLabel, unreadShown } from '@/Components/Messages/listRow';
import { type ConversationSummary, formatListTime } from '@/Components/Messages/messages';
import { cn } from '@/lib/utils';

/**
 * A folder in the chat list — Projects, or one made for groups (13-19): its icon, name, newest
 * message and unread total. The row opens or closes it. The default slot is its `⋯`.
 *
 * The name has a line of its own and wraps, so it is never cut: beside the time, the arrow and an
 * Admin's `⋯` it had room for five letters (the client, 30 Dec 2026).
 */
const props = withDefaults(
    defineProps<{
        name: string;
        icon: Component;
        /** Every conversation in it, newest first. */
        rows: ConversationSummary[];
        latestAt: string | null;
        open: boolean;
        /** The id of the list it opens. */
        controls: string;
        nested?: boolean;
        /** What the second line says when there is no conversation in it. */
        emptyText?: string;
    }>(),
    { nested: false, emptyText: '' },
);

const emit = defineEmits<{ toggle: [] }>();

const unread = computed(() => props.rows.reduce((sum, row) => sum + unreadShown(row), 0));

const preview = computed(() =>
    props.rows.length > 0 ? `${props.rows[0].label}: ${conversationPreview(props.rows[0])}` : props.emptyText,
);
</script>

<template>
    <div class="relative min-w-0">
        <button
            type="button"
            :aria-expanded="open"
            :aria-controls="controls"
            class="flex w-full min-w-0 items-center gap-3 rounded-lg py-2 pr-9 pl-2 text-left hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring focus-visible:outline-none"
            @click="emit('toggle')"
        >
            <span
                :class="cn('flex shrink-0 items-center justify-center rounded-full bg-muted text-muted-foreground', nested ? 'size-10' : 'size-12')"
                aria-hidden="true"
            >
                <component :is="icon" :class="nested ? 'size-4' : 'size-5'" />
            </span>

            <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                <span class="min-w-0 text-sm font-medium wrap-anywhere">{{ name }}</span>
                <span class="flex min-w-0 items-center gap-2">
                    <span class="min-w-0 flex-1 truncate text-sm text-muted-foreground">{{ preview }}</span>
                    <span
                        :class="cn('shrink-0 text-xs tabular-nums', unread > 0 ? 'font-medium text-primary' : 'text-muted-foreground')"
                    >{{ formatListTime(latestAt) }}</span>
                    <span
                        v-if="unread > 0"
                        class="flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-primary px-1.5 text-xs font-medium tabular-nums text-primary-foreground"
                    >
                        {{ unread }}<span class="sr-only">{{ unreadLabel(unread) }} in {{ name }}</span>
                    </span>
                </span>
            </span>

            <!-- Under the `⋯` where there is one, in the middle of the edge where there is not. -->
            <span :class="cn('absolute right-1 flex size-7 items-center justify-center', $slots.default ? 'bottom-1' : 'inset-y-0 my-auto')">
                <ChevronDown
                    :class="cn('size-4 text-muted-foreground transition-transform motion-reduce:transition-none', open && 'rotate-180')"
                    aria-hidden="true"
                />
            </span>
        </button>
        <div v-if="$slots.default" class="absolute top-1 right-1 flex">
            <slot />
        </div>
    </div>
</template>
