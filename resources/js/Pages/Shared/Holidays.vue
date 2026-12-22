<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { PartyPopper } from '@lucide/vue';
import { computed, useId } from 'vue';
import DataTable from '@/Components/DataTable/DataTable.vue';
import type { ColumnDef } from '@/Components/DataTable/types';
import type { Holiday } from '@/Components/Holidays/holidays';
import { formatHolidayDate, holidayWhen } from '@/Components/Holidays/holidays';
import PageShell from '@/Components/PageShell.vue';
import { Label } from '@/Components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/Components/ui/select';
import AccountantLayout from '@/Layouts/AccountantLayout.vue';
import EmployeeLayout from '@/Layouts/EmployeeLayout.vue';
import type { SharedProps } from '@/types';

/**
 * The company holiday calendar, read-only (December 2026 issue list, phase 1).
 *
 * The Admin's copy at `/admin/holidays` is where holidays are added and corrected; an Admin who
 * opens `/holidays` is redirected there by the server, so this page only ever draws inside the
 * Employee or the Accountant shell. Same list, same columns, no actions.
 */
defineOptions({
    layout: (props: SharedProps) => (props.auth.user?.surface === 'accountant' ? AccountantLayout : EmployeeLayout),
});

const props = defineProps<{
    year: number;
    years: number[];
    currentYear: number;
    holidays: Holiday[];
}>();

const yearSelectId = useId();

const columns = computed<ColumnDef<Holiday>[]>(() => [
    { key: 'date', header: 'Date', nowrap: true, hideable: false },
    { key: 'weekday', header: 'Day', nowrap: true },
    { key: 'name', header: 'Holiday', hideable: false },
    { key: 'when', header: 'When', nowrap: true, value: (row) => holidayWhen(row) },
]);

const yearOptions = computed(() => props.years.map((year) => String(year)));

function changeYear(value: unknown): void {
    const year = Number(value);

    if (!Number.isFinite(year) || year === props.year) {
        return;
    }

    router.get(`/holidays?year=${year}`, {}, { preserveState: false, preserveScroll: true });
}

const stillToCome = computed(() => props.holidays.filter((holiday) => !holiday.is_past).length);

const summary = computed(() => {
    const total = props.holidays.length;

    if (total === 0) {
        return `No holidays are on the calendar for ${props.year}.`;
    }

    const noun = total === 1 ? 'holiday' : 'holidays';

    if (props.year < props.currentYear) {
        return `${total} ${noun} in ${props.year}.`;
    }

    return `${total} ${noun} in ${props.year}, ${stillToCome.value} still to come.`;
});
</script>

<template>
    <Head title="Holidays" />

    <PageShell
        title="Holidays"
        description="The company calendar. Nobody is expected in on a holiday, and nobody is marked absent on it."
        :breadcrumb="[{ label: 'Holidays' }]"
    >
        <div class="flex min-w-0 flex-col gap-4">
            <div class="flex min-w-0 flex-wrap items-center gap-3">
                <div class="flex min-w-0 items-center gap-2">
                    <Label :for="yearSelectId">Year</Label>
                    <Select :model-value="String(year)" @update:model-value="changeYear($event)">
                        <SelectTrigger :id="yearSelectId" class="w-full sm:w-40">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem v-for="option in yearOptions" :key="option" :value="option">
                                {{ option }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </div>

                <p class="text-sm text-muted-foreground">{{ summary }}</p>
            </div>

            <DataTable
                id="holidays"
                :columns="columns"
                :rows="holidays"
                :row-label="(row) => `${row.name} on ${formatHolidayDate(row.date)}`"
                noun="holiday"
                :empty-icon="PartyPopper"
                :empty-title="`No holidays for ${year} yet`"
                empty-description="The company adds each year's holidays once the list is announced. Check back later."
            >
                <template #cell-date="{ row }">
                    <span class="tabular-nums">{{ formatHolidayDate(row.date) }}</span>
                </template>

                <template #cell-when="{ row }">
                    <span :class="row.is_past ? 'text-muted-foreground' : ''">{{ holidayWhen(row) }}</span>
                </template>
            </DataTable>
        </div>
    </PageShell>
</template>
