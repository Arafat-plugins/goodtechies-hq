<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { Hash, Megaphone, MessageSquare, Users, UsersRound } from '@lucide/vue';
import ConversationAvatar from '@/Components/Messages/ConversationAvatar.vue';
import { conversationPreview, unreadLabel, unreadShown } from '@/Components/Messages/listRow';
import {
    type ConversationSummary,
    type ConversationTypeKey,
    formatListTime,
    messagesHref,
} from '@/Components/Messages/messages';
import { OPEN_PROPS, cachedThread, finishOpening, startOpening } from '@/Components/Messages/opening';
import { personTone } from '@/Components/Messages/people';
import { isOnline } from '@/Components/Messages/presence';
import { cn } from '@/lib/utils';

/**
 * One conversation in the chat list: a round avatar, name + time, the last message + unread
 * badge. A `Link` to `/messages?conversation=<id>` that fetches only the thread and the lists
 * (`OPEN_PROPS`, a partial visit), never the page. `nested` is the smaller one inside a folder.
 */
withDefaults(defineProps<{ row: ConversationSummary; active: boolean; nested?: boolean }>(), { nested: false });

const ICONS: Record<ConversationTypeKey, typeof Hash> = {
    team: Users,
    announcement: Megaphone,
    project: Hash,
    group: UsersRound,
    dm: MessageSquare,
    task: MessageSquare,
};

function iconFor(row: ConversationSummary) {
    return row.type === null ? MessageSquare : ICONS[row.type];
}

/** People get a face; a group gets its picture when it has one; everything else an icon circle. */
function hasFace(row: ConversationSummary): boolean {
    return row.type === 'dm' || (row.type === 'group' && Boolean(row.avatar_url));
}

function tone(row: ConversationSummary) {
    return personTone(row.type === 'dm' ? (row.peer_id ?? row.id) : row.id);
}

/**
 * Polish 014 — open a chat the way Telegram does. A chat this tab has shown before is drawn
 * from memory the moment it is tapped (no preview, no shimmer for pictures already loaded),
 * and the server's answer to the same tap quietly brings it up to date. A chat never shown
 * yet keeps the opening preview until its thread arrives.
 */
const page = usePage();

function openChat(id: number): void {
    const cached = cachedThread(id);

    const current = (page.props as { active?: { conversation_id?: number } | null }).active;

    if (cached !== null && current?.conversation_id !== id) {
        (page.props as Record<string, unknown>).active = cached;
    }

    startOpening(id);
}
</script>

<template>
    <Link
        :href="messagesHref(row.id)"
        preserve-scroll
        preserve-state
        :only="OPEN_PROPS"
        :aria-current="active ? 'page' : undefined"
        :class="
            cn(
                'flex min-w-0 items-center gap-3 rounded-lg px-2 py-2',
                'focus-visible:ring-3 focus-visible:ring-ring focus-visible:outline-none',
                active ? 'bg-brand-tint hover:bg-brand-tint-strong' : 'hover:bg-accent',
            )
        "
        @start="openChat(row.id)"
        @finish="finishOpening(row.id)"
    >
        <ConversationAvatar
            v-if="hasFace(row)"
            :label="row.label"
            :avatar-url="row.avatar_url ?? null"
            :online="row.type === 'dm' ? isOnline(row.peer_id, row.peer_last_seen_at) : null"
            :class="nested ? 'size-10 text-sm' : 'size-12 text-sm'"
        />
        <span
            v-else
            :class="cn('flex shrink-0 items-center justify-center rounded-full', nested ? 'size-10' : 'size-12', tone(row).avatar)"
            aria-hidden="true"
        >
            <component :is="iconFor(row)" :class="nested ? 'size-4' : 'size-5'" />
        </span>

        <span class="flex min-w-0 flex-1 flex-col gap-0.5">
            <span class="flex min-w-0 items-baseline gap-2">
                <span class="min-w-0 flex-1 truncate text-sm font-medium">{{ row.label }}</span>
                <span
                    :class="
                        cn(
                            'shrink-0 text-xs tabular-nums',
                            unreadShown(row) > 0 ? 'font-medium text-primary' : 'text-muted-foreground',
                        )
                    "
                >{{ formatListTime(row.last_message?.created_at) }}</span>
            </span>
            <span class="flex min-w-0 items-center gap-2">
                <span class="min-w-0 flex-1 truncate text-sm text-muted-foreground">{{ conversationPreview(row) }}</span>
                <span
                    v-if="unreadShown(row) > 0"
                    class="flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-primary px-1.5 text-xs font-medium tabular-nums text-primary-foreground"
                >
                    {{ row.unread_count }}<span class="sr-only">{{ unreadLabel(row.unread_count) }}</span>
                </span>
            </span>
        </span>
    </Link>
</template>
