<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import type { BreakChoice, BreakReasonChoice } from '@/Components/Timer/mainTimer';
import { BREAK_NOTE_MAX, breakChoice, DEFAULT_BREAK_REASONS } from '@/Components/Timer/mainTimer';
import { Button } from '@/Components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/Components/ui/dialog';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/Components/ui/radio-group';

/**
 * Break — and why (decision 13-03). Lists `state.break_reasons` (Lunch, Prayer, Tea or rest,
 * Personal, Other); Other asks for a note of up to 200 characters, which the server requires.
 *
 * One dialog for the main timer's *Break* and a task card's ⏸, so the two ask the same question
 * with the same words. It hands back `{reason, note}`; the caller sends the pause.
 */

const props = withDefaults(
    defineProps<{
        open: boolean;
        /** `state.break_reasons`; empty or missing falls back to the server's list. */
        reasons?: BreakReasonChoice[] | null;
        busy?: boolean;
    }>(),
    { reasons: null, busy: false },
);

const emit = defineEmits<{
    'update:open': [open: boolean];
    submit: [choice: BreakChoice];
}>();

const list = computed<readonly BreakReasonChoice[]>(() =>
    props.reasons && props.reasons.length > 0 ? props.reasons : DEFAULT_BREAK_REASONS,
);

const code = ref<string | null>(null);
const note = ref('');
const idPrefix = useId();
const noteId = `${idPrefix}-note`;

watch(
    () => props.open,
    (open) => {
        if (open) {
            code.value = list.value[0]?.code ?? null;
            note.value = '';
        }
    },
    { immediate: true },
);

const needsNote = computed(() => list.value.find((reason) => reason.code === code.value)?.needs_note === true);
const answer = computed(() => breakChoice(list.value, code.value, note.value));

function pick(value: unknown): void {
    code.value = typeof value === 'string' ? value : null;
}

function submit(): void {
    if (answer.value === null || props.busy) {
        return;
    }

    emit('submit', answer.value);
}
</script>

<template>
    <Dialog :open="open" @update:open="emit('update:open', $event)">
        <DialogContent class="sm:max-w-sm">
            <DialogHeader>
                <DialogTitle>Take a break</DialogTitle>
                <DialogDescription>The timer stops counting until you are back. What is the break for?</DialogDescription>
            </DialogHeader>

            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <RadioGroup :model-value="code ?? undefined" class="gap-2" aria-label="Break reason" @update:model-value="pick">
                    <div v-for="reason in list" :key="reason.code" class="flex items-center gap-2">
                        <RadioGroupItem :id="`${idPrefix}-${reason.code}`" :value="reason.code" :disabled="busy" />
                        <Label :for="`${idPrefix}-${reason.code}`" class="font-normal">{{ reason.label }}</Label>
                    </div>
                </RadioGroup>

                <div v-if="needsNote" class="flex flex-col gap-2">
                    <Label :for="noteId">Note</Label>
                    <Input :id="noteId" v-model="note" :maxlength="BREAK_NOTE_MAX" required data-break-note />
                    <p class="text-xs text-muted-foreground tabular-nums">
                        Required · {{ BREAK_NOTE_MAX - note.length }} characters left
                    </p>
                </div>

                <DialogFooter>
                    <Button type="button" variant="outline" @click="emit('update:open', false)">Cancel</Button>
                    <Button type="submit" :disabled="answer === null || busy" data-break-start>Start break</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
