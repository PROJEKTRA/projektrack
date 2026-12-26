<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed } from 'vue';
import ExpenseController from '@/actions/Modules/Expenses/Http/ExpenseController';
import { Badge } from '@/components/ui/badge';
import { formatDay, formatMoney } from '@/i18n/formats';
import { inMiles } from '@/lib/miles';
import { decimal, sums } from '../figures';
import type { Expense } from '../types';

/** Expenses with a choice per row; the last column is the slot. */
const props = defineProps<{
    rows: Expense[];
    /** Rows that can be chosen; all when left out. */
    choosable?: (row: Expense) => boolean;
    last: string;
}>();
const chosen = defineModel<string[]>({ required: true });
const people = computed(() => props.rows.some((r) => r.person !== undefined));
const free = computed(() =>
    props.rows.filter((r) => props.choosable?.(r) ?? true),
);
const all = computed({
    get: () =>
        free.value.length > 0 && chosen.value.length === free.value.length,
    set: (on: boolean) =>
        (chosen.value = on ? free.value.map((r) => r.id) : []),
});
</script>

<template>
    <div class="relative overflow-x-auto rounded-lg border">
        <table class="w-full text-sm">
            <thead class="bg-muted/50 text-muted-foreground">
                <tr>
                    <th scope="col" class="px-3 py-2">
                        <input
                            v-model="all"
                            type="checkbox"
                            :disabled="free.length === 0"
                            :aria-label="$t('expenses:select_all')"
                            data-test="select-all"
                        />
                    </th>
                    <th
                        v-for="c in [
                            'spent_on',
                            ...(people ? ['person'] : []),
                            'project',
                            'type',
                            'description',
                            'amount',
                            'receipt',
                            last,
                        ]"
                        :key="c"
                        scope="col"
                        class="px-3 py-2 text-start font-medium"
                    >
                        {{ $t(`expenses:field.${c}`) }}
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="r in rows" :key="r.id" class="border-t">
                    <td class="px-3 py-2 text-center">
                        <input
                            v-model="chosen"
                            type="checkbox"
                            :value="r.id"
                            :disabled="!(choosable?.(r) ?? true)"
                            :aria-label="`${$t('expenses:select')}: ${r.description}`"
                        />
                    </td>
                    <td class="px-3 py-2 whitespace-nowrap">
                        <bdi>{{ formatDay(r.spent_on) }}</bdi>
                    </td>
                    <td v-if="people" class="px-3 py-2">
                        <bdi>{{ r.person }}</bdi>
                        <span
                            v-if="r.for"
                            class="block text-xs text-muted-foreground"
                            data-test="expense-for"
                            >{{
                                $t('expenses:approvals.for', { name: r.for })
                            }}</span
                        >
                    </td>
                    <td class="px-3 py-2">
                        <bdi>{{ r.project }}</bdi>
                    </td>
                    <td class="px-3 py-2">
                        {{ $t(`expenses:type.${r.type}`) }}
                    </td>
                    <td class="px-3 py-2">
                        <bdi>{{ r.description }}</bdi>
                        <Badge
                            v-if="r.rebillable"
                            class="ms-2"
                            variant="outline"
                            >{{ $t('expenses:rebillable') }}</Badge
                        >
                        <bdi
                            v-if="r.quantity !== null && r.unit_rate !== null"
                            class="block text-muted-foreground"
                            >{{
                                $t(inMiles(`expenses:counted.${r.type}`), {
                                    quantity: decimal(r.quantity),
                                    rate: `${decimal(r.unit_rate, 2)} ${r.currency}`,
                                })
                            }}</bdi
                        >
                    </td>
                    <td class="px-3 py-2 whitespace-nowrap tabular-nums">
                        <bdi>{{ formatMoney(r.amount_minor, r.currency) }}</bdi>
                        <bdi
                            v-if="r.tax_minor"
                            class="block text-muted-foreground"
                            >{{
                                $t('expenses:tax_of', {
                                    amount: formatMoney(
                                        r.tax_minor,
                                        r.currency,
                                    ),
                                })
                            }}</bdi
                        >
                    </td>
                    <td class="px-3 py-2">
                        <a
                            v-if="r.receipt"
                            class="text-link underline-offset-4 hover:underline"
                            :href="ExpenseController.receipt.url(r.id)"
                            :aria-label="`${$t('expenses:open_receipt')}: ${r.description}`"
                            >{{ $t('expenses:open_receipt') }}</a
                        >
                        <span v-else class="text-muted-foreground">{{
                            r.quantity === null ? $t('expenses:no_receipt') : ''
                        }}</span>
                    </td>
                    <td class="px-3 py-2"><slot :row="r" /></td>
                </tr>
            </tbody>
            <tfoot class="border-t">
                <tr v-for="[currency, sum] in sums(rows)" :key="currency">
                    <td
                        :colspan="people ? 6 : 5"
                        class="px-3 py-2 text-end font-medium"
                    >
                        {{ $t('expenses:total') }}
                    </td>
                    <td colspan="3" class="px-3 py-2 font-medium tabular-nums">
                        <bdi>{{ formatMoney(sum, currency) }}</bdi>
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>
</template>
