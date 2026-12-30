<script setup lang="ts">
import { ChevronDown } from '@lucide/vue';
import { type Component, computed } from 'vue';
import { conversationPreview, unreadLabel, unreadShown } from '@/Components/Messages/listRow';
import { type ConversationSummary, formatListTime } from '@/Components/Messages/messages';
import { cn } from '@/lib/utils';

/**
 * A folder in the chat list — Projects, or one made for groups (13-19): its icon, name, newest
 * message and unread total. The row opens or closes it. The default slot is its `⋯`.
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
    <div class="flex min-w-0 items-center">
        <button
            type="button"
            :aria-expanded="open"
            :aria-controls="controls"
            class="flex min-w-0 flex-1 items-center gap-3 rounded-lg px-2 py-2 text-left hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring focus-visible:outline-none"
            @click="emit('toggle')"
        >
            <span
                :class="cn('flex shrink-0 items-center justify-center rounded-full bg-muted text-muted-foreground', nested ? 'size-10' : 'size-12')"
                aria-hidden="true"
            >
                <component :is="icon" :class="nested ? 'size-4' : 'size-5'" />
            </span>

            <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                <span class="flex min-w-0 items-baseline gap-2">
                    <span class="min-w-0 flex-1 truncate text-sm font-medium">{{ name }}</span>
                    <span
                        :class="cn('shrink-0 text-xs tabular-nums', unread > 0 ? 'font-medium text-primary' : 'text-muted-foreground')"
                    >{{ formatListTime(latestAt) }}</span>
                </span>
                <span class="flex min-w-0 items-center gap-2">
                    <span class="min-w-0 flex-1 truncate text-sm text-muted-foreground">{{ preview }}</span>
                    <span
                        v-if="unread > 0"
                        class="flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-primary px-1.5 text-xs font-medium tabular-nums text-primary-foreground"
                    >
                        {{ unread }}<span class="sr-only">{{ unreadLabel(unread) }} in {{ name }}</span>
                    </span>
                </span>
            </span>

            <ChevronDown
                :class="cn('size-4 shrink-0 text-muted-foreground transition-transform motion-reduce:transition-none', open && 'rotate-180')"
                aria-hidden="true"
            />
        </button>
        <slot />
    </div>
</template>
