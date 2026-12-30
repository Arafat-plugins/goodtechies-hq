<script setup lang="ts">
import { computed, provide, watch } from 'vue';
import ChatListItems from '@/Components/Messages/ChatListItems.vue';
import { OPEN_FOLDERS, useOpenFolders } from '@/Components/Messages/folders';
import {
    type ConversationSummary,
    type MessageFolder,
    chatListEntries,
    foldersAround,
} from '@/Components/Messages/messages';

/**
 * The Messages page's chat list, Telegram-style (2026-10-04, client reference): one list,
 * newest activity on top.
 *
 * ## The Projects folder
 *
 * Project channels never sit in the main list. They collapse into ONE "Projects" row that opens
 * like a dropdown, and only projects that actually have a message appear inside it. The folder
 * carries the projects' unread total and moves to wherever its newest project message puts it.
 * It opens by itself when the conversation in front of the reader is one of its projects.
 *
 * ## Folders for groups (13-19)
 *
 * Made by whoever manages groups, shared by everybody with a group in them, and drawn the same
 * way as Projects. Opening a chat opens the folders around it, once: closing one then keeps it
 * closed.
 */
const props = defineProps<{
    conversations: ConversationSummary[];
    folders: MessageFolder[];
    activeId: number | null;
    canManage: boolean;
}>();

const entries = computed(() => chatListEntries(props.conversations, props.folders));

const openFolders = useOpenFolders();
provide(OPEN_FOLDERS, openFolders);

const around = computed(() =>
    foldersAround(
        props.conversations.find((row) => row.id === props.activeId),
        props.folders,
    ),
);

// Compared as text: every read of the list hands over new arrays, and that is not a new chat.
watch(
    () => `${props.activeId}:${around.value.join()}`,
    () => openFolders.reveal(around.value),
    { immediate: true },
);
</script>

<template>
    <nav aria-label="Conversations" class="flex min-w-0 flex-col">
        <ChatListItems :entries="entries" :active-id="activeId" :folders="folders" :can-manage="canManage" />
    </nav>
</template>
