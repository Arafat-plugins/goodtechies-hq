<script setup lang="ts">
import { computed, ref, useId } from 'vue';
import type { MessageFolder, MessageSendResult } from '@/Components/Messages/messages';
import { folderChoices, messageRequest } from '@/Components/Messages/messages';
import { FOLDER_ICONS, FOLDER_MAX_DEPTH, reloadFolders } from '@/Components/Messages/folders';
import { Button } from '@/Components/ui/button';
import { DialogFooter } from '@/Components/ui/dialog';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { NativeSelect, NativeSelectOption } from '@/Components/ui/native-select';
import { toast } from '@/lib/toast';

/**
 * A folder's name and icon, and — for a new one — the folder it goes inside (decision 13-19).
 * The body and footer of a dialog: *New group or folder* and a folder's own `⋯` both show it.
 */
const props = withDefaults(
    defineProps<{
        /** The folder being edited; none for a new one. */
        folder?: MessageFolder | null;
        /** Where a new folder starts out. */
        parentId?: number | null;
        folders: MessageFolder[];
    }>(),
    { folder: null, parentId: null },
);

const emit = defineEmits<{ close: [] }>();

const uid = useId();
const name = ref(props.folder?.name ?? '');
const icon = ref(props.folder?.icon ?? 'folder');
const parent = ref(props.parentId === null ? '' : String(props.parentId));
const busy = ref(false);
const errors = ref<{ name: string | null; general: string | null }>({ name: null, general: null });

const places = computed(() => folderChoices(props.folders).filter((choice) => choice.level < FOLDER_MAX_DEPTH));

function readErrors(answer: MessageSendResult): void {
    const json = (answer.json ?? {}) as { message?: unknown; errors?: Record<string, string[]> };
    const first = json.errors?.name?.[0] ?? null;

    errors.value = {
        name: first,
        general:
            first !== null
                ? null
                : answer.status === 403
                  ? 'You are not allowed to manage folders.'
                  : answer.status === 404
                    ? 'This folder is gone. Somebody may have deleted it.'
                    : typeof json.message === 'string' && json.message !== ''
                      ? json.message
                      : 'That did not work. Try again.',
    };
}

async function save(): Promise<void> {
    if (busy.value) {
        return;
    }

    if (name.value.trim() === '') {
        errors.value = { name: 'Give the folder a name.', general: null };

        return;
    }

    busy.value = true;
    errors.value = { name: null, general: null };

    try {
        const fields = { name: name.value.trim(), icon: icon.value };
        const answer =
            props.folder === null
                ? await messageRequest('POST', '/messages/folders', {
                      ...fields,
                      parent_id: parent.value === '' ? null : Number(parent.value),
                  })
                : await messageRequest('PATCH', `/messages/folders/${props.folder.id}`, fields);

        if (answer.status >= 200 && answer.status < 300) {
            toast.success(props.folder === null ? 'Folder created' : 'Folder saved');
            reloadFolders();
            emit('close');
        } else {
            readErrors(answer);
        }
    } catch {
        errors.value.general = 'No connection. Nothing was saved.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <form class="flex min-h-0 min-w-0 flex-1 flex-col" novalidate @submit.prevent="save">
        <div class="flex min-h-0 min-w-0 flex-1 flex-col gap-4 overflow-y-auto p-4">
            <slot />

            <p v-if="errors.general" class="text-sm text-destructive" role="alert">{{ errors.general }}</p>

            <div class="flex min-w-0 flex-col gap-1.5">
                <Label :for="`${uid}-name`">Folder name</Label>
                <Input
                    :id="`${uid}-name`"
                    v-model="name"
                    type="text"
                    autocomplete="off"
                    required
                    :maxlength="80"
                    :aria-invalid="errors.name !== null ? 'true' : undefined"
                    :aria-describedby="errors.name !== null ? `${uid}-name-error` : undefined"
                    @input="errors.name = null"
                />
                <p v-if="errors.name" :id="`${uid}-name-error`" class="text-xs text-destructive">{{ errors.name }}</p>
            </div>

            <div v-if="folder === null && places.length > 0" class="flex min-w-0 flex-col gap-1.5">
                <Label :for="`${uid}-parent`">Inside folder (optional)</Label>
                <NativeSelect :id="`${uid}-parent`" v-model="parent">
                    <NativeSelectOption value="">Top of the list</NativeSelectOption>
                    <NativeSelectOption v-for="place in places" :key="place.id" :value="String(place.id)">
                        {{ place.label }}
                    </NativeSelectOption>
                </NativeSelect>
            </div>

            <div class="flex min-w-0 flex-col gap-1.5" role="group" :aria-labelledby="`${uid}-icon`">
                <span :id="`${uid}-icon`" class="text-sm font-medium">Icon</span>
                <div class="flex min-w-0 flex-wrap gap-1">
                    <Button
                        v-for="option in FOLDER_ICONS"
                        :key="option.key"
                        type="button"
                        :variant="icon === option.key ? 'default' : 'ghost'"
                        size="icon"
                        :aria-label="option.label"
                        :title="option.label"
                        :aria-pressed="icon === option.key"
                        @click="icon = option.key"
                    >
                        <component :is="option.icon" aria-hidden="true" />
                    </Button>
                </div>
            </div>
        </div>

        <DialogFooter class="border-t p-4">
            <Button type="button" variant="outline" @click="emit('close')">Cancel</Button>
            <Button type="submit" :disabled="busy">{{ folder === null ? 'Create folder' : 'Save' }}</Button>
        </DialogFooter>
    </form>
</template>
