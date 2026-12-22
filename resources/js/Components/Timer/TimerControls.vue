<script setup lang="ts">
import { ArrowRightLeft, CircleStop, CloudOff, Coffee, Flag, Play, Square } from '@lucide/vue';
import { computed, ref, useId, watch } from 'vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import type { StatusKey } from '@/Components/StatusBadge.vue';
import BreakReasonDialog from '@/Components/Timer/BreakReasonDialog.vue';
import EarlyFinishDialog from '@/Components/Timer/EarlyFinishDialog.vue';
import type { BreakChoice } from '@/Components/Timer/mainTimer';
import { breakLine, entryTaskName } from '@/Components/Timer/mainTimer';
import type { TimeableTask } from '@/Components/Timer/timer';
import { formatClock, formatDuration, OFFLINE_STOP_TEXT, spokenDuration, useTimer } from '@/Components/Timer/timer';
import { Button } from '@/Components/ui/button';
import { Label } from '@/Components/ui/label';
import { NativeSelect, NativeSelectOption } from '@/Components/ui/native-select';
import { cn } from '@/lib/utils';

/**
 * The main timer (decision 13-03, docs/extension-api.md §4a): *Start work*, a task to switch the
 * time to, *Stop task*, *Break* (with why), *Back to work* and *End day* — plus the live counter
 * and today's total against the target.
 *
 * The day is ONE timer. Nothing running: *Start work* opens general work (asking first for the
 * reason a short last day ended early, when one is owed). Running: the time goes to the task
 * picked, or back to general work with *Stop task*; hours keep counting through a switch.
 *
 * One control cluster, mounted in three places — the persistent bar, the task-detail widget and
 * the Time page — because three copies of "which button is showing right now" is two copies
 * that will one day disagree with the server.
 *
 * ## Nothing here is carried by colour
 *
 * Running, paused, offline and flagged each print a word. The dot beside the state is
 * decoration: with it removed the line still says "Paused". DESIGN.md §5.6 is the rule, and
 * §2.2's measurement is the reason — four of the eight status dots fail 3:1 in light mode with
 * their label taken away.
 *
 * ## The counter does not shout
 *
 * The ticking figure is `aria-hidden`. A live region that announced a new second every second
 * would make the page unusable with a screen reader on, and nobody needs to hear the seconds.
 * What IS announced, politely and only when it changes, is the state: "Timer running", "Timer
 * paused", "Timer stopped, 4 hours 13 minutes recorded".
 */

const props = withDefaults(
    defineProps<{
        /** The switch picker's options. Without them the control still starts general work. */
        tasks?: TimeableTask[];
        /** Start on (or switch to) this task and offer no picker — the task-detail mount. */
        taskId?: number | null;
        /** `bar` is the compact one-line form; `panel` stacks. */
        variant?: 'bar' | 'panel';
    }>(),
    { tasks: () => [], taskId: null, variant: 'panel' },
);

const timer = useTimer();
const owner = Symbol('timer-controls');
const pickerId = useId();

const running = computed(() => timer.running.value);
const isThisTask = computed(() => props.taskId !== null && running.value?.task?.id === props.taskId);
/** What the time is going to right now: the task's name, or "General work". */
const workingOn = computed(() => (running.value ? entryTaskName(running.value.task) : ''));

/** The tasks the time could switch to — every one but the task already running. */
const switchable = computed(() => props.tasks.filter((task) => task.id !== running.value?.task?.id));

/** The switch picker's selection. Defaults to the first other task so Switch is one click. */
const chosen = ref<number | null>(null);

watch(
    switchable,
    (tasks) => {
        if (chosen.value === null || !tasks.some((task) => task.id === chosen.value)) {
            chosen.value = tasks[0]?.id ?? null;
        }
    },
    { immediate: true },
);

const clock = computed(() => formatClock(timer.elapsedSeconds.value));

const target = computed(() => timer.targetSeconds.value);

const todayLine = computed(() => {
    const today = formatDuration(timer.todaySeconds.value);

    return target.value === null ? today : `${today} / ${formatDuration(target.value)}`;
});

/** 0–100 for the bar. Never above 100: the day is not a competition to overshoot. */
const progress = computed<number | null>(() => {
    if (target.value === null || target.value <= 0) {
        return null;
    }

    return Math.min(100, Math.round((timer.todaySeconds.value / target.value) * 100));
});

/**
 * The state in words, which is what both the screen and the announcement use. `offline` wins
 * over `running` because it is the more urgent fact: the session is still going here and the
 * server may already have ended it.
 */
const stateLabel = computed(() => {
    switch (timer.status.value) {
        case 'offline':
            return 'Offline';
        case 'running':
            return 'Running';
        case 'paused':
            return 'On a break';
        default:
            return 'Not working';
    }
});

/**
 * The badge's tone. `StatusBadge` is the app's one status pill (DESIGN.md §5.8), so the timer
 * borrows a tone rather than growing a ninth colour — and it always passes its own `label`,
 * because the words are the timer's and not the task machine's.
 */
const stateTone = computed<StatusKey>(() => {
    switch (timer.status.value) {
        case 'offline':
            return 'waiting';
        case 'running':
            return 'progress';
        case 'paused':
            return 'changes';
        default:
            return 'backlog';
    }
});

/* ------------------------------------------------------------- the announcement */

const announcement = ref('');

// Only on a CHANGE of state, and never on a tick. The elapsed figure rides along on the stop
// because that is the one moment somebody wants to hear a number.
watch(
    () => timer.status.value,
    (now, before) => {
        if (now === before) {
            return;
        }

        if (now === 'idle' && (before === 'running' || before === 'paused')) {
            announcement.value = `Day ended. ${spokenDuration(timer.state.value?.today.counted_seconds ?? 0)} recorded today.`;

            return;
        }

        announcement.value = now === 'paused' ? 'On a break.' : `Timer ${stateLabel.value.toLowerCase()}.`;
    },
);

/* ------------------------------------------------------------- the early finish */

/** The start waiting on the early-finish reason: which task (null = general work). */
const earlyAsk = ref<{ taskId: number | null } | null>(null);

// The server refused a start from THIS control for a missing reason: ask it here.
watch(
    () => timer.earlyReasonPrompt.value,
    (prompt) => {
        if (prompt !== null && prompt.owner === owner) {
            earlyAsk.value = { taskId: prompt.taskId };
            timer.dismissEarlyReason();
        }
    },
);

/**
 * Start (or switch). From nothing with a reason owed, the question comes first; the state says
 * so before the server has to refuse. While working the time just switches — no question.
 */
function requestStart(taskId: number | null): void {
    if (running.value === null && timer.state.value?.early_finish) {
        earlyAsk.value = { taskId };

        return;
    }

    timer.start(taskId, { owner });
}

function onEarlyReason(reason: string): void {
    const ask = earlyAsk.value;

    earlyAsk.value = null;

    if (ask !== null) {
        timer.start(ask.taskId, { earlyReason: reason, owner });
    }
}

function onEarlyOpen(open: boolean): void {
    if (!open) {
        earlyAsk.value = null;
    }
}

/* ------------------------------------------------------------------- the break */

const breakOpen = ref(false);

function onBreak(choice: BreakChoice): void {
    breakOpen.value = false;
    timer.pause(choice);
}

function switchToChosen(): void {
    if (chosen.value !== null) {
        requestStart(chosen.value);
    }
}
</script>

<template>
    <!--
        The bar form wraps rather than scrolls, and keeps its rows tight: at 360 px it is the
        only thing between the page and the bottom of the screen, and a bar that eats a third of
        a phone is a bar people hide. The panel form stacks and can afford the room.
    -->
    <div
        :class="
            cn(
                'flex min-w-0',
                variant === 'bar' ? 'flex-wrap items-center gap-x-4 gap-y-2' : 'flex-col gap-4',
            )
        "
    >
        <!--
            The state, always as a word — the badge prints its own label, so with the tint
            removed the line still says "On a break".
        -->
        <p class="flex min-w-0 shrink-0 items-center gap-2 text-sm">
            <StatusBadge :status="stateTone" :label="stateLabel" size="sm" />
            <CloudOff v-if="timer.status.value === 'offline'" class="size-4 shrink-0" aria-hidden="true" />
        </p>

        <!--
            The live counter. `aria-hidden`, because a figure that changes every second must
            never reach a live region — the accessible name of the region below carries the
            state instead, and the total is read from the line after it.
        -->
        <p
            v-if="running"
            :class="
                cn(
                    'shrink-0 font-mono font-semibold tabular-nums',
                    variant === 'bar' ? 'text-lg' : 'text-2xl',
                )
            "
            aria-hidden="true"
        >
            {{ clock }}
        </p>

        <!--
            In the bar the title is the ONE flexible item: it takes what the clock and the buttons
            leave and truncates on the right, so the row never grows past its container at any
            width. The full name stays in the tooltip and in the text itself (the accessible name).
        -->
        <div
            v-if="running"
            data-timer-title
            :title="running.project ? `${workingOn} — ${running.project.name}` : workingOn"
            :class="cn('min-w-0', variant === 'bar' && 'flex-1 basis-24')"
        >
            <p class="truncate text-sm font-medium">{{ workingOn }}</p>
            <p v-if="running.project" class="truncate text-xs text-muted-foreground">
                {{ running.project.name }}
            </p>
            <!-- On a break: the reason in words, and the note when there is one. -->
            <p v-if="running.state === 'paused'" class="truncate text-xs text-muted-foreground" data-timer-break>
                {{ breakLine(timer.state.value?.break) }}<template v-if="timer.state.value?.break?.note"> · {{ timer.state.value.break.note }}</template>
            </p>
        </div>

        <!-- Working: the task to switch the time to. Hours keep counting through a switch. -->
        <div
            v-if="running && running.state === 'running' && taskId === null && switchable.length > 0"
            :class="cn('flex min-w-0 items-center gap-2', variant === 'bar' ? 'w-72 max-w-full' : 'w-full')"
        >
            <Label class="sr-only" :for="pickerId">Switch to task</Label>
            <NativeSelect :id="pickerId" v-model="chosen" class="min-w-0 flex-1" data-timer-switch>
                <NativeSelectOption v-for="task in switchable" :key="task.id" :value="task.id">
                    {{ task.title }}{{ task.project ? ` — ${task.project}` : '' }}
                </NativeSelectOption>
            </NativeSelect>
            <Button
                type="button"
                size="sm"
                variant="outline"
                class="shrink-0"
                :disabled="timer.busy.value || chosen === null"
                @click="switchToChosen"
            >
                <ArrowRightLeft aria-hidden="true" />
                Switch
            </Button>
        </div>

        <div class="flex shrink-0 flex-wrap items-center gap-2">
            <!-- Nothing running: the day starts on general work — or, on a task's page, on that task. -->
            <Button
                v-if="!running"
                type="button"
                size="sm"
                :disabled="timer.busy.value || timer.stopPending.value"
                data-timer-start
                @click="requestStart(taskId)"
            >
                <Play aria-hidden="true" />
                {{ taskId === null ? 'Start work' : 'Start' }}
            </Button>

            <template v-if="running && running.state === 'running'">
                <Button
                    v-if="taskId !== null && !isThisTask"
                    type="button"
                    size="sm"
                    :disabled="timer.busy.value"
                    @click="requestStart(taskId)"
                >
                    <ArrowRightLeft aria-hidden="true" />
                    Switch to this task
                </Button>

                <Button
                    v-if="running.task !== null && (taskId === null || isThisTask)"
                    type="button"
                    size="sm"
                    variant="outline"
                    :disabled="timer.busy.value"
                    data-timer-stop-task
                    @click="requestStart(null)"
                >
                    <CircleStop aria-hidden="true" />
                    Stop task
                </Button>

                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    :disabled="timer.busy.value"
                    data-timer-break-button
                    @click="breakOpen = true"
                >
                    <Coffee aria-hidden="true" />
                    Break
                </Button>
            </template>

            <Button
                v-if="running && running.state === 'paused'"
                type="button"
                size="sm"
                :disabled="timer.busy.value"
                data-timer-resume
                @click="timer.resume"
            >
                <Play aria-hidden="true" />
                Back to work
            </Button>

            <Button
                v-if="running"
                type="button"
                size="sm"
                variant="outline"
                :disabled="timer.busy.value"
                data-timer-end-day
                @click="timer.stop"
            >
                <Square aria-hidden="true" />
                End day
            </Button>

            <slot name="actions" />
        </div>

        <!-- Today, against the schedule's hours. A total and a target — never a rating. -->
        <div :class="cn('min-w-0', variant === 'bar' ? 'shrink-0' : 'w-full')">
            <p class="truncate text-sm tabular-nums">
                <span class="text-muted-foreground">Today </span>{{ todayLine }}
            </p>
            <div
                v-if="progress !== null && variant === 'panel'"
                class="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-muted"
                role="progressbar"
                :aria-valuenow="progress"
                aria-valuemin="0"
                aria-valuemax="100"
                :aria-label="`Today: ${todayLine}`"
            >
                <div class="h-full rounded-full bg-primary transition-[width]" :style="{ width: `${progress}%` }" />
            </div>
            <p
                v-if="timer.pendingSeconds.value > 0 && variant === 'panel'"
                class="mt-1 flex items-center gap-1 text-xs text-muted-foreground"
            >
                <Flag class="size-3 shrink-0" aria-hidden="true" />
                {{ formatDuration(timer.pendingSeconds.value) }} waiting for approval
            </p>
        </div>

        <!--
            Reliability slice 4: a Stop pressed while goodERP could not be reached. It is kept in
            this browser and replayed; the line says so, so nobody presses Stop again or thinks
            the session is lost. Start waits until it has been delivered.
        -->
        <p v-if="timer.stopPending.value" role="alert" class="flex w-full items-start gap-2 text-xs text-muted-foreground">
            <CloudOff class="mt-0.5 size-3 shrink-0" aria-hidden="true" />
            {{ OFFLINE_STOP_TEXT }}
        </p>

        <p v-else-if="timer.status.value === 'offline'" class="w-full text-xs text-muted-foreground">
            The connection has gone. This session is being kept here and sent when it comes back
            — and if it stays away for more than
            {{ timer.state.value?.heartbeat_timeout_minutes ?? 5 }} minutes the server ends this
            entry at the last check-in it heard, so nothing is counted for a closed laptop.
        </p>

        <p v-if="running && taskId !== null && !isThisTask" class="w-full text-xs text-muted-foreground">
            Your time is going to {{ running.task === null ? 'general work' : 'another task' }}.
            Switch to this task to put the time here — the day keeps counting.
        </p>

        <!--
            The one live region. It is announced only when the state changes, and it carries a
            sentence rather than a number, so a screen reader is told what happened and is not
            read a clock.
        -->
        <p class="sr-only" role="status" aria-live="polite">{{ announcement }}</p>

        <EarlyFinishDialog
            :open="earlyAsk !== null"
            :early-finish="timer.state.value?.early_finish ?? null"
            :busy="timer.busy.value"
            @update:open="onEarlyOpen"
            @submit="onEarlyReason"
        />

        <BreakReasonDialog
            v-model:open="breakOpen"
            :reasons="timer.state.value?.break_reasons ?? null"
            :busy="timer.busy.value"
            @submit="onBreak"
        />
    </div>
</template>
