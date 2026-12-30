<script setup lang="ts">
import { FolderKanban } from '@lucide/vue';
import { computed, inject, ref, useId, watch } from 'vue';
import ConversationRow from '@/Components/Messages/ConversationRow.vue';
import FolderMenu from '@/Components/Messages/FolderMenu.vue';
import FolderRow from '@/Components/Messages/FolderRow.vue';
import { OPEN_FOLDERS, folderIcon } from '@/Components/Messages/folders';
import type { ChatListEntry, MessageFolder } from '@/Components/Messages/messages';

/**
 * The entries of the chat list, or of one folder in it: this component draws itself again for
 * what is inside a folder (decision 13-19), so a folder in a folder looks like any other.
 */
const props = withDefaults(
    defineProps<{
        entries: ChatListEntry[];
        activeId: number | null;
        folders: MessageFolder[];
        /** `messages.manage`: each folder gets its `⋯`. */
        canManage: boolean;
        /** 1 at the top of the list; a folder drawn here is this deep. */
        level?: number;
    }>(),
    { level: 1 },
);

const uid = useId();
const openFolders = inject(OPEN_FOLDERS, null);

/** Projects opens by itself when the conversation in front of the reader is one of them. */
const inProjects = computed(() =>
    props.entries.some((entry) => entry.kind === 'projects' && entry.rows.some((row) => row.id === props.activeId)),
);
const projectsOpen = ref(inProjects.value);

watch(inProjects, (value) => {
    if (value) {
        projectsOpen.value = true;
    }
});

function keyOf(entry: ChatListEntry): string {
    return entry.kind === 'chat' ? `c${entry.row.id}` : entry.kind === 'folder' ? `f${entry.folder.id}` : 'projects';
}
</script>

<template>
    <ul class="flex min-w-0 flex-col gap-0.5">
        <li v-for="entry in entries" :key="keyOf(entry)" class="min-w-0">
            <ConversationRow v-if="entry.kind === 'chat'" :row="entry.row" :active="entry.row.id === activeId" :nested="level > 1" />

            <template v-else-if="entry.kind === 'projects'">
                <FolderRow
                    name="Projects"
                    :icon="FolderKanban"
                    :rows="entry.rows"
                    :latest-at="entry.latestAt"
                    :open="projectsOpen"
                    :controls="`${uid}-projects`"
                    @toggle="projectsOpen = !projectsOpen"
                />
                <ul v-show="projectsOpen" :id="`${uid}-projects`" class="flex min-w-0 flex-col gap-0.5 pl-4">
                    <li v-for="row in entry.rows" :key="row.id" class="min-w-0">
                        <ConversationRow :row="row" :active="row.id === activeId" nested />
                    </li>
                </ul>
            </template>

            <template v-else>
                <FolderRow
                    :name="entry.folder.name"
                    :icon="folderIcon(entry.folder.icon)"
                    :rows="entry.rows"
                    :latest-at="entry.latestAt"
                    :open="openFolders?.isOpen(entry.folder.id) ?? false"
                    :controls="`${uid}-f${entry.folder.id}`"
                    :nested="level > 1"
                    empty-text="Nothing here"
                    @toggle="openFolders?.toggle(entry.folder.id)"
                >
                    <!-- `v-if` on the template, so a row without the `⋯` really has no slot. -->
                    <template v-if="canManage" #default>
                        <FolderMenu :folder="entry.folder" :folders="folders" :level="level" />
                    </template>
                </FolderRow>
                <div v-show="openFolders?.isOpen(entry.folder.id)" :id="`${uid}-f${entry.folder.id}`" class="min-w-0 pl-4">
                    <ChatListItems
                        v-if="entry.entries.length > 0"
                        :entries="entry.entries"
                        :active-id="activeId"
                        :folders="folders"
                        :can-manage="canManage"
                        :level="level + 1"
                    />
                    <p v-else class="px-2 py-2 text-sm text-muted-foreground">None of your groups are in this folder.</p>
                </div>
            </template>
        </li>
    </ul>
</template>
