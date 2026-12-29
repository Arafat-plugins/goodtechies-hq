<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import StatusBadge, { statusToneClass } from '@/Components/StatusBadge.vue';
import type { CalendarTask } from '@/Components/Tasks/TaskCalendar.vue';
import { cn } from '@/lib/utils';

/**
 * The Tasks calendar on a phone (decision 13-18): the whole month, seven narrow days with a dot for
 * each task, and under it the chosen day's tasks with their whole names. The wide grid beside this
 * one scrolled sideways there, showed four days of seven and cut the names.
 *
 * It opens on today when today has tasks, else on the next day that has any, else the last one.
 */
const props = defineProps<{
    weekdays: string[];
    days: { iso: string; outside: boolean; number: number }[];
    tasks: CalendarTask[];
    today: string;
}>();

const emit = defineEmits<{ open: [task: CalendarTask] }>();

const DOTS = 3;
const LONG = new Intl.DateTimeFormat('en-GB', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' });

/** ISO dates sort as text, so a span covers a day by plain comparison. */
const byDay = computed(() => {
    const map = new Map<string, CalendarTask[]>();

    for (const day of props.days) {
        map.set(
            day.iso,
            props.tasks.filter((task) => task.span.visible_start <= day.iso && task.span.visible_end >= day.iso),
        );
    }

    return map;
});

function on(iso: string): CalendarTask[] {
    return byDay.value.get(iso) ?? [];
}

function firstChoice(): string {
    const busy = props.days.filter((day) => !day.outside && on(day.iso).length > 0).map((day) => day.iso);

    return (
        busy.find((iso) => iso >= props.today) ??
        busy.at(-1) ??
        props.days.find((day) => day.iso === props.today)?.iso ??
        props.days.find((day) => !day.outside)?.iso ??
        ''
    );
}

const chosen = ref(firstChoice());

watch(
    () => props.days[0]?.iso,
    () => {
        chosen.value = firstChoice();
    },
);

function longDate(iso: string): string {
    return iso === '' ? '' : LONG.format(new Date(`${iso}T00:00:00Z`));
}

function dayLabel(iso: string): string {
    const count = on(iso).length;

    return `${longDate(iso)}, ${count === 0 ? 'no tasks' : count === 1 ? '1 task' : `${count} tasks`}`;
}
</script>

<template>
    <div class="flex min-w-0 flex-col gap-3">
        <div class="overflow-hidden rounded-xl border bg-card shadow-raised">
            <div class="grid grid-cols-7 border-b bg-muted" aria-hidden="true">
                <div v-for="weekday in weekdays" :key="weekday" class="py-1.5 text-center text-xs font-medium text-muted-foreground">
                    {{ weekday }}
                </div>
            </div>
            <div class="grid grid-cols-7 p-1">
                <button
                    v-for="day in days"
                    :key="day.iso"
                    type="button"
                    :aria-label="dayLabel(day.iso)"
                    :aria-pressed="day.iso === chosen"
                    :class="
                        cn(
                            'flex h-12 min-w-0 flex-col items-center gap-1 rounded-md pt-1 outline-none focus-visible:ring-3 focus-visible:ring-ring',
                            day.iso === chosen && 'bg-accent',
                        )
                    "
                    @click="chosen = day.iso"
                >
                    <span
                        :class="
                            cn(
                                'inline-flex size-6 items-center justify-center rounded-full text-xs tabular-nums',
                                day.outside ? 'text-muted-foreground' : 'text-foreground',
                                day.iso === today && 'border border-ring font-medium',
                                day.iso === chosen && 'font-medium',
                            )
                        "
                    >
                        {{ day.number }}
                    </span>
                    <span class="flex h-1.5 items-center gap-0.5">
                        <span
                            v-for="task in on(day.iso).slice(0, DOTS)"
                            :key="task.id"
                            :class="cn('size-1.5 rounded-full border-0', statusToneClass(task.status_tone))"
                            :style="{ backgroundColor: 'currentColor' }"
                        />
                        <span v-if="on(day.iso).length > DOTS" class="text-xs leading-none text-muted-foreground">+</span>
                    </span>
                </button>
            </div>
        </div>

        <section v-if="chosen" class="flex min-w-0 flex-col gap-2" aria-live="polite">
            <h3 class="text-sm font-medium">{{ longDate(chosen) }}</h3>
            <p v-if="on(chosen).length === 0" class="text-sm text-muted-foreground">No tasks on this day.</p>
            <ul v-else class="flex min-w-0 list-none flex-col gap-2">
                <li v-for="task in on(chosen)" :key="task.id" class="min-w-0">
                    <button
                        type="button"
                        class="flex w-full min-w-0 flex-col items-start gap-1.5 rounded-lg border bg-card p-3 text-left shadow-raised outline-none focus-visible:ring-3 focus-visible:ring-ring"
                        :data-task-id="task.id"
                        @click="emit('open', task)"
                    >
                        <span class="max-w-full text-sm font-medium break-words">{{ task.title }}</span>
                        <StatusBadge :status="task.status_tone" :label="task.status_label" size="sm" />
                    </button>
                </li>
            </ul>
        </section>
    </div>
</template>
