<script setup lang="ts">
import { FolderPlus, MoreHorizontal, Pencil, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import FolderForm from '@/Components/Messages/FolderForm.vue';
import type { MessageFolder } from '@/Components/Messages/messages';
import { messageRequest } from '@/Components/Messages/messages';
import { FOLDER_MAX_DEPTH, reloadFolders } from '@/Components/Messages/folders';
import { Button } from '@/Components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/Components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/Components/ui/dropdown-menu';
import { useMenuDialog } from '@/lib/menuFocus';
import { toast } from '@/lib/toast';

/**
 * A folder's `⋯` (decision 13-19), for whoever manages groups: a folder inside it, its name and
 * icon, or delete it. Deleting asks first, and deletes the folder only.
 */
const props = defineProps<{
    folder: MessageFolder;
    folders: MessageFolder[];
    /** 1 for a folder at the top of the list. */
    level: number;
}>();

const showing = ref<'inside' | 'edit' | 'delete' | null>(null);
const triggerEl = ref<HTMLButtonElement | null>(null);
const busy = ref(false);
const error = ref<string | null>(null);

/** Decision 5-20: where the keyboard goes when an overlay opened from this menu closes. */
const menu = useMenuDialog(() => triggerEl.value);

const open = computed({
    get: () => showing.value !== null,
    set: (value) => {
        if (!value) {
            showing.value = null;
        }
    },
});

watch(open, (isOpen) => {
    if (!isOpen) {
        menu.returnFocus();
    }
});

function show(what: 'inside' | 'edit' | 'delete'): void {
    menu.openFromMenu(() => {
        error.value = null;
        showing.value = what;
    });
}

async function remove(): Promise<void> {
    if (busy.value) {
        return;
    }

    busy.value = true;
    error.value = null;

    try {
        const answer = await messageRequest('DELETE', `/messages/folders/${props.folder.id}`, null);

        // Already gone is what was asked for.
        if ((answer.status >= 200 && answer.status < 300) || answer.status === 404) {
            showing.value = null;
            toast.success('Folder deleted');
            reloadFolders();
        } else {
            error.value = 'The folder was not deleted. Try again.';
        }
    } catch {
        error.value = 'No connection. Nothing was deleted.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <button
                ref="triggerEl"
                type="button"
                :aria-label="`Options for the ${folder.name} folder`"
                class="flex size-7 shrink-0 items-center justify-center rounded-md text-muted-foreground hover:bg-accent hover:text-accent-foreground focus-visible:ring-3 focus-visible:ring-ring focus-visible:outline-none"
            >
                <MoreHorizontal class="size-4" aria-hidden="true" />
            </button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="w-52">
            <DropdownMenuItem v-if="level < FOLDER_MAX_DEPTH" @select="show('inside')">
                <FolderPlus aria-hidden="true" />
                New folder inside
            </DropdownMenuItem>
            <DropdownMenuItem @select="show('edit')">
                <Pencil aria-hidden="true" />
                Rename or change icon
            </DropdownMenuItem>
            <DropdownMenuItem variant="destructive" @select="show('delete')">
                <Trash2 aria-hidden="true" />
                Delete folder
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>

    <Dialog v-model:open="open">
        <DialogContent v-if="showing === 'delete'" class="sm:max-w-sm" @close-auto-focus.prevent>
            <DialogHeader>
                <DialogTitle>Delete the {{ folder.name }} folder?</DialogTitle>
                <DialogDescription>
                    What is inside moves {{ level > 1 ? 'up one folder' : 'back to the list' }}. No group or message is deleted.
                </DialogDescription>
            </DialogHeader>
            <p v-if="error" class="text-sm text-destructive" role="alert">{{ error }}</p>
            <DialogFooter>
                <Button type="button" variant="outline" @click="open = false">Keep</Button>
                <Button type="button" variant="destructive" :disabled="busy" @click="remove">Delete folder</Button>
            </DialogFooter>
        </DialogContent>

        <DialogContent v-else class="flex max-h-[85svh] flex-col gap-0 p-0" @close-auto-focus.prevent>
            <DialogHeader class="gap-1 border-b p-4 pr-12 text-left">
                <DialogTitle class="text-base">{{ showing === 'edit' ? 'Edit folder' : 'New folder' }}</DialogTitle>
                <DialogDescription>Folders keep message groups together.</DialogDescription>
            </DialogHeader>
            <FolderForm
                :folder="showing === 'edit' ? folder : null"
                :parent-id="showing === 'inside' ? folder.id : null"
                :folders="folders"
                @close="open = false"
            />
        </DialogContent>
    </Dialog>
</template>
