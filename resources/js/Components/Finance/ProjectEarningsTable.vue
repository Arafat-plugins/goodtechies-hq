<script setup lang="ts">
import { computed } from 'vue';
import type { ProjectEarnings } from '@/Components/Finance/finance';
import { formatMoney } from '@/Components/Finance/finance';
import { moneyValue } from '@/Components/Finance/financeReport';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/ui/card';

/**
 * Each project's month: what it should bring in, what arrived, and what is still owed — in BDT
 * (D7), with a USD-priced project's original figure muted under the taka.
 *
 * Every figure — the rows and the totals — comes from `App\Support\ProjectEarnings::forMonth()`
 * as an exact decimal string. Nothing is added up here; `limit` only hides rows, and the totals
 * line still covers every project, which is why it says so when rows are hidden.
 */
const props = defineProps<{
    earnings: ProjectEarnings;
    /** Show only the first N rows (the dashboard); the report shows them all. */
    limit?: number;
}>();

const visibleRows = computed(() =>
    props.limit ? props.earnings.rows.slice(0, props.limit) : props.earnings.rows,
);

const hiddenCount = computed(() => props.earnings.rows.length - visibleRows.value.length);

const money = (amount: string): string => formatMoney(amount, 'BDT');

/** The original figure in the project's own currency, shown only when that is not BDT. */
const original = (amount: string | null, currency: string): string | null =>
    amount === null || currency === 'BDT' ? null : formatMoney(amount, currency);

/** Zero owed is a dash, so the column reads as "nothing to chase" at a glance. */
const outstandingText = (amount: string): string => (moneyValue(amount) === 0 ? '—' : money(amount));

/** A negative balance means the client paid more than the price: said in words, not a minus sign. */
const balanceText = (balance: string): string =>
    moneyValue(balance) < 0 ? `Overpaid ${money(balance.trim().replace(/^-/, ''))}` : money(balance);
</script>

<template>
    <Card class="min-w-0">
        <CardHeader>
            <CardTitle>Projects — expected vs received</CardTitle>
            <CardDescription>
                What each project should bring in this month, what arrived, and what is still owed.
            </CardDescription>
        </CardHeader>
        <CardContent class="flex min-w-0 flex-col gap-4">
            <p v-if="earnings.rows.length === 0" class="text-sm text-muted-foreground">
                No project has billing set or money linked this month.
            </p>

            <template v-else>
                <!-- On a phone, a card each: five columns hid what is owed past the edge (decision 13-18). -->
                <ul class="flex min-w-0 list-none flex-col divide-y divide-border/60 sm:hidden">
                    <li v-for="row in visibleRows" :key="row.project.id" class="flex min-w-0 flex-col gap-2 py-3 first:pt-0">
                        <div class="min-w-0 text-sm">
                            <p class="font-medium break-words">{{ row.project.name }}</p>
                            <p class="text-xs break-words text-muted-foreground">
                                {{ row.project.domain ?? 'No domain' }} · {{ row.type_label }}
                            </p>
                        </div>
                        <dl class="grid grid-cols-2 gap-x-3 gap-y-1 text-sm">
                            <dt class="text-muted-foreground">Expected</dt>
                            <dd class="text-right tabular-nums">
                                {{ row.expected_bdt === null ? '—' : money(row.expected_bdt) }}
                                <span v-if="original(row.expected, row.currency)" class="block text-xs text-muted-foreground">
                                    {{ original(row.expected, row.currency) }}
                                </span>
                            </dd>
                            <dt class="text-muted-foreground">Received</dt>
                            <dd class="text-right tabular-nums">{{ money(row.received_bdt) }}</dd>
                            <dt class="text-muted-foreground">Outstanding</dt>
                            <dd class="text-right tabular-nums">{{ outstandingText(row.outstanding_bdt) }}</dd>
                        </dl>
                    </li>
                    <li class="flex min-w-0 flex-col gap-2 pt-3 text-sm font-medium">
                        <p>{{ hiddenCount > 0 ? 'Total, all projects' : 'Total' }}</p>
                        <dl class="grid grid-cols-2 gap-x-3 gap-y-1">
                            <dt>Expected</dt>
                            <dd class="text-right tabular-nums">{{ money(earnings.totals.expected) }}</dd>
                            <dt>Received</dt>
                            <dd class="text-right tabular-nums">{{ money(earnings.totals.received) }}</dd>
                            <dt>Outstanding</dt>
                            <dd class="text-right tabular-nums">{{ outstandingText(earnings.totals.outstanding) }}</dd>
                        </dl>
                    </li>
                </ul>
                <div class="min-w-0 overflow-x-auto max-sm:hidden">
                    <table class="w-full text-sm">
                        <caption class="sr-only">
                            Projects, expected against received this month, and what is still owed.
                        </caption>
                        <thead>
                            <tr class="border-b border-border">
                                <th scope="col" class="py-2 pr-3 text-left font-medium text-muted-foreground">
                                    Project
                                </th>
                                <th scope="col" class="py-2 pr-3 text-left font-medium text-muted-foreground">
                                    Billing
                                </th>
                                <th scope="col" class="py-2 pr-3 text-right font-medium text-muted-foreground">
                                    Expected
                                </th>
                                <th scope="col" class="py-2 pr-3 text-right font-medium text-muted-foreground">
                                    Received
                                </th>
                                <th scope="col" class="py-2 text-right font-medium text-muted-foreground">
                                    Outstanding
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in visibleRows" :key="row.project.id" class="border-b border-border/60">
                                <th scope="row" class="py-2 pr-3 text-left font-normal">
                                    {{ row.project.name }}
                                    <span class="block text-xs text-muted-foreground">
                                        {{ row.project.domain ?? 'No domain' }}
                                    </span>
                                </th>
                                <td class="min-w-40 py-2 pr-3">
                                    {{ row.type_label }}
                                    <span class="block text-xs text-muted-foreground">{{ row.basis }}</span>
                                </td>
                                <td class="py-2 pr-3 text-right whitespace-nowrap tabular-nums">
                                    {{ row.expected_bdt === null ? '—' : money(row.expected_bdt) }}
                                    <span
                                        v-if="original(row.expected, row.currency)"
                                        class="block text-xs text-muted-foreground"
                                    >
                                        {{ original(row.expected, row.currency) }}
                                    </span>
                                </td>
                                <td class="py-2 pr-3 text-right whitespace-nowrap tabular-nums">
                                    {{ money(row.received_bdt) }}
                                    <span
                                        v-if="moneyValue(row.received) !== 0 && original(row.received, row.currency)"
                                        class="block text-xs text-muted-foreground"
                                    >
                                        {{ original(row.received, row.currency) }}
                                    </span>
                                </td>
                                <td class="py-2 text-right whitespace-nowrap tabular-nums">
                                    {{ outstandingText(row.outstanding_bdt) }}
                                </td>
                            </tr>
                        </tbody>
                        <tfoot>
                            <tr>
                                <th scope="row" class="py-2 pr-3 text-left font-medium">
                                    {{ hiddenCount > 0 ? 'Total, all projects' : 'Total' }}
                                </th>
                                <td />
                                <td class="py-2 pr-3 text-right font-medium whitespace-nowrap tabular-nums">
                                    {{ money(earnings.totals.expected) }}
                                </td>
                                <td class="py-2 pr-3 text-right font-medium whitespace-nowrap tabular-nums">
                                    {{ money(earnings.totals.received) }}
                                </td>
                                <td class="py-2 text-right font-medium whitespace-nowrap tabular-nums">
                                    {{ outstandingText(earnings.totals.outstanding) }}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <p v-if="hiddenCount > 0" class="text-sm text-muted-foreground">+{{ hiddenCount }} more on the report</p>
            </template>

            <div v-if="earnings.contracts.length" class="flex min-w-0 flex-col gap-2">
                <h3 class="text-sm font-medium">One-time contracts</h3>
                <ul class="flex min-w-0 list-none flex-col divide-y divide-border/60 sm:hidden">
                    <li v-for="contract in earnings.contracts" :key="contract.project.id" class="flex min-w-0 flex-col gap-2 py-3 first:pt-1">
                        <div class="min-w-0 text-sm">
                            <p class="font-medium break-words">{{ contract.project.name }}</p>
                            <p class="text-xs break-words text-muted-foreground">{{ contract.project.domain ?? 'No domain' }}</p>
                        </div>
                        <dl class="grid grid-cols-2 gap-x-3 gap-y-1 text-sm">
                            <dt class="text-muted-foreground">Price</dt>
                            <dd class="text-right tabular-nums">
                                {{ money(contract.price_bdt) }}
                                <span v-if="original(contract.price, contract.currency)" class="block text-xs text-muted-foreground">
                                    {{ original(contract.price, contract.currency) }}
                                </span>
                            </dd>
                            <dt class="text-muted-foreground">Received to date</dt>
                            <dd class="text-right tabular-nums">{{ money(contract.received_to_date_bdt) }}</dd>
                            <dt class="text-muted-foreground">Balance</dt>
                            <dd class="text-right tabular-nums">{{ balanceText(contract.balance_bdt) }}</dd>
                        </dl>
                    </li>
                </ul>
                <div class="min-w-0 overflow-x-auto max-sm:hidden">
                    <table class="w-full text-sm">
                        <caption class="sr-only">One-time contracts: price against everything received to date</caption>
                        <thead>
                            <tr class="border-b border-border">
                                <th scope="col" class="py-2 pr-3 text-left font-medium text-muted-foreground">
                                    Project
                                </th>
                                <th scope="col" class="py-2 pr-3 text-right font-medium text-muted-foreground">
                                    Price
                                </th>
                                <th scope="col" class="py-2 pr-3 text-right font-medium text-muted-foreground">
                                    Received to date
                                </th>
                                <th scope="col" class="py-2 text-right font-medium text-muted-foreground">Balance</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="contract in earnings.contracts"
                                :key="contract.project.id"
                                class="border-b border-border/60"
                            >
                                <th scope="row" class="py-2 pr-3 text-left font-normal">
                                    {{ contract.project.name }}
                                    <span class="block text-xs text-muted-foreground">
                                        {{ contract.project.domain ?? 'No domain' }}
                                    </span>
                                </th>
                                <td class="py-2 pr-3 text-right whitespace-nowrap tabular-nums">
                                    {{ money(contract.price_bdt) }}
                                    <span
                                        v-if="original(contract.price, contract.currency)"
                                        class="block text-xs text-muted-foreground"
                                    >
                                        {{ original(contract.price, contract.currency) }}
                                    </span>
                                </td>
                                <td class="py-2 pr-3 text-right whitespace-nowrap tabular-nums">
                                    {{ money(contract.received_to_date_bdt) }}
                                </td>
                                <td class="py-2 text-right whitespace-nowrap tabular-nums">
                                    {{ balanceText(contract.balance_bdt) }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </CardContent>
    </Card>
</template>
