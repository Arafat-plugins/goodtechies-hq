import { router, usePage } from '@inertiajs/vue3';
import {
    Briefcase,
    Building2,
    Calendar,
    Clipboard,
    DollarSign,
    Flag,
    Folder,
    FolderOpen,
    Hammer,
    Heart,
    House,
    Megaphone,
    Star,
    Tag,
    Truck,
    Users,
    Wrench,
    Zap,
} from '@lucide/vue';
import { type Component, type InjectionKey, type Ref, computed, ref } from 'vue';

/**
 * Folders for message groups (decision 13-19): their icons, and which ones this person has open.
 * The tree itself is built in `messages.ts` (`chatListEntries`), which stays free of imports so
 * Node can test it.
 */

/** `MessageFolderService::MAX_DEPTH` — how deep folders go inside folders. */
export const FOLDER_MAX_DEPTH = 5;

/** `MessageFolderService::ICONS`, in the picker's order. */
export const FOLDER_ICONS: { key: string; label: string; icon: Component }[] = [
    { key: 'folder', label: 'Folder', icon: Folder },
    { key: 'folder-open', label: 'Open folder', icon: FolderOpen },
    { key: 'briefcase', label: 'Briefcase', icon: Briefcase },
    { key: 'building', label: 'Building', icon: Building2 },
    { key: 'home', label: 'Home', icon: House },
    { key: 'hammer', label: 'Hammer', icon: Hammer },
    { key: 'wrench', label: 'Wrench', icon: Wrench },
    { key: 'truck', label: 'Truck', icon: Truck },
    { key: 'users', label: 'People', icon: Users },
    { key: 'star', label: 'Star', icon: Star },
    { key: 'heart', label: 'Heart', icon: Heart },
    { key: 'flag', label: 'Flag', icon: Flag },
    { key: 'calendar', label: 'Calendar', icon: Calendar },
    { key: 'clipboard', label: 'Clipboard', icon: Clipboard },
    { key: 'dollar', label: 'Money', icon: DollarSign },
    { key: 'megaphone', label: 'Megaphone', icon: Megaphone },
    { key: 'tag', label: 'Tag', icon: Tag },
    { key: 'zap', label: 'Lightning', icon: Zap },
];

/** A folder's icon by its key; a plain folder for none, or for one this build does not know. */
export function folderIcon(key: string | null): Component {
    return FOLDER_ICONS.find((option) => option.key === key)?.icon ?? Folder;
}

/** Read the list again after a folder changed. */
export function reloadFolders(): void {
    router.reload({ only: ['conversations', 'folders'] });
}

export interface OpenFolders {
    isOpen: (id: number) => boolean;
    /** The reader's own choice, kept on this device. */
    toggle: (id: number) => void;
    /** Open the folders around the chat on screen. Not a choice, so not kept. */
    reveal: (ids: number[]) => void;
}

export const OPEN_FOLDERS: InjectionKey<OpenFolders> = Symbol('open message folders');

function readOpen(key: string): number[] {
    try {
        const ids: unknown = JSON.parse(localStorage.getItem(key) ?? '[]');

        return Array.isArray(ids) ? ids.filter((id): id is number => typeof id === 'number') : [];
    } catch {
        return [];
    }
}

/** Which folders are open, per person, on this device. Closed until opened, like Projects. */
export function useOpenFolders(): OpenFolders {
    const page = usePage();
    const key = computed(() => `hq.messages.folders.${page.props.auth.user?.id ?? 0}`);
    const chosen: Ref<number[]> = ref(readOpen(key.value));
    const shown: Ref<number[]> = ref([...chosen.value]);

    return {
        isOpen: (id) => shown.value.includes(id),
        toggle(id) {
            const opening = !shown.value.includes(id);

            shown.value = opening ? [...shown.value, id] : shown.value.filter((item) => item !== id);
            chosen.value = opening ? [...new Set([...chosen.value, id])] : chosen.value.filter((item) => item !== id);

            try {
                localStorage.setItem(key.value, JSON.stringify(chosen.value));
            } catch {
                // No storage (a private window): the choice lasts for this visit.
            }
        },
        reveal(ids) {
            shown.value = [...new Set([...shown.value, ...ids])];
        },
    };
}
