<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import type { EarlyFinishOwed } from '@/Components/Timer/mainTimer';
import { EARLY_REASON_MAX, EARLY_REASON_MIN, earlyFinishQuestion, earlyReasonValid } from '@/Components/Timer/mainTimer';
import { Button } from '@/Components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/Components/ui/dialog';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';

/**
 * "Your last working day (Mon 22 Dec) ended at 3:25 of 5:00. Why?" — asked before the first start
 * of the day when the last one finished below target (decision 13-03, docs/extension-api.md §4a).
 *
 * One dialog for every place a remote person can start: the main timer's *Start work*, the task
 * page's *Start*, and a task card's ▶. It collects the reason and hands it back; the caller sends
 * the start again with `early_reason`, so the server — which checks 3–500 characters itself —
 * stays the one that decides.
 */

const props = withDefaults(
    defineProps<{
        open: boolean;
        /** `state.early_finish`; null still asks, without the figures. */
        earlyFinish?: EarlyFinishOwed | null;
        busy?: boolean;
    }>(),
    { earlyFinish: null, busy: false },
);

const emit = defineEmits<{
    'update:open': [open: boolean];
    submit: [reason: string];
}>();

const reason = ref('');
const fieldId = useId();
const hintId = useId();

watch(
    () => props.open,
    (open) => {
        if (open) {
            reason.value = '';
        }
    },
);

const question = computed(() => earlyFinishQuestion(props.earlyFinish));
const valid = computed(() => earlyReasonValid(reason.value));
const left = computed(() => EARLY_REASON_MAX - reason.value.length);

function submit(): void {
    if (!valid.value || props.busy) {
        return;
    }

    emit('submit', reason.value.trim());
}
</script>

<template>
    <Dialog :open="open" @update:open="emit('update:open', $event)">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Before you start</DialogTitle>
                <DialogDescription>{{ question }}</DialogDescription>
            </DialogHeader>

            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <div class="flex flex-col gap-2">
                    <Label :for="fieldId">Reason</Label>
                    <Textarea
                        :id="fieldId"
                        v-model="reason"
                        rows="3"
                        :maxlength="EARLY_REASON_MAX"
                        :aria-describedby="hintId"
                        data-early-finish-reason
                    />
                    <p :id="hintId" class="text-xs text-muted-foreground tabular-nums">
                        At least {{ EARLY_REASON_MIN }} characters · {{ left }} left
                    </p>
                </div>

                <DialogFooter>
                    <Button type="button" variant="outline" @click="emit('update:open', false)">Cancel</Button>
                    <Button type="submit" :disabled="!valid || busy" data-early-finish-start>Start</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
