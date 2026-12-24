<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import { ref } from 'vue';
import { Button } from '@/Components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/Components/ui/dialog';

/**
 * Delete one program or website from the person's own day (decision 13-13). The name goes, the
 * work time stays, and an Admin sees that something was deleted.
 */
const props = defineProps<{
    kind: 'program' | 'site';
    name: string;
    date: string;
}>();

const open = ref(false);
const deleting = ref(false);

function remove(): void {
    router.delete('/employee/time/activity/item', {
        data: { kind: props.kind, name: props.name, date: props.date },
        preserveScroll: true,
        onStart: () => (deleting.value = true),
        onFinish: () => {
            deleting.value = false;
            open.value = false;
        },
    });
}
</script>

<template>
    <Button type="button" variant="ghost" size="icon-sm" :aria-label="`Delete ${name}`" @click="open = true">
        <Trash2 class="text-muted-foreground" aria-hidden="true" />
    </Button>

    <Dialog v-model:open="open">
        <DialogContent>
            <DialogHeader>
                <DialogTitle class="break-words">Delete {{ name }}?</DialogTitle>
                <DialogDescription>
                    Its name is removed from this day for good. Your work time stays the same. Your administrator sees that something was deleted, not what it was.
                </DialogDescription>
            </DialogHeader>
            <DialogFooter>
                <Button type="button" variant="outline" @click="open = false">Keep it</Button>
                <Button type="button" variant="destructive" :disabled="deleting" @click="remove">Delete</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
