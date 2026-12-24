<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Wallet } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import BankController from '@/actions/Modules/Bank/Http/BankController';
import CashController from '@/actions/Modules/Bank/Http/CashController';
import EmptyState from '@/components/EmptyState.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDay, formatMoney, formatMonth } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatMinor } from '@/lib/money';
import BankTabs from '../components/BankTabs.vue';

interface Entry {
    id: string;
    number: string;
    day: string;
    amount_minor: number;
    balance_minor: number;
    description: string;
    reference: string | null;
    reverses: string | null;
    reason: string | null;
    reversed: boolean;
    correctable: boolean;
}

const props = defineProps<{
    report: {
        month: string;
        currency: string;
        opening_minor: number;
        closing_minor: number;
        entries: Entry[];
        sealed: boolean;
        hash: string | null;
    };
    /** The balance of the whole book. */
    balance: number;
    months: string[];
    today: string;
    can: { write: boolean; seal: boolean };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('bank:title'), href: BankController.index() },
            { title: t('bank:cash.title'), href: CashController.index() },
        ],
    }),
});

const month = ref(props.report.month);
watch(
    () => props.report.month,
    (shown) => (month.value = shown),
);
watch(month, (chosen) => {
    if (chosen !== props.report.month) {
        router.get(CashController.index.url({ query: { month: chosen } }));
    }
});
const monthOptions = computed(() =>
    [...new Set([...props.months, props.report.month])]
        .sort()
        .reverse()
        .map((value) => ({ value, text: formatMonth(value) })),
);
const exportUrl = (format: 'csv' | 'pdf') =>
    CashController.export.url({
        query: { month: props.report.month, format },
    });
const money = (minor: number) => formatMoney(minor, props.report.currency);

function blank() {
    return {
        day: props.today,
        flow: 'in',
        amount: '',
        description: '',
        document_no: '',
    };
}
const flows = computed(() => [
    { value: 'in', text: t('bank:cash.flow.in') },
    { value: 'out', text: t('bank:cash.flow.out') },
]);

const adding = ref(false);
const entry = useForm(blank());
const entryErrors = computed(
    () => entry.errors as Record<string, string | undefined>,
);

function add(): void {
    entry.defaults(blank());
    entry.reset();
    entry.clearErrors();
    adding.value = true;
}

function save(): void {
    entry.post(CashController.store.url(), {
        preserveScroll: true,
        onSuccess: () => (adding.value = false),
    });
}

const correcting = ref<Entry | null>(null);
const correction = useForm({ ...blank(), reason: '', with_new: true });
const correctionErrors = computed(
    () => correction.errors as Record<string, string | undefined>,
);
const correctionOpen = computed({
    get: () => correcting.value !== null,
    set: (open) => {
        if (!open) {
            correcting.value = null;
        }
    },
});

function correct(e: Entry): void {
    correction.defaults({
        // Nothing is dated into a sealed month: the right entry is then of today.
        day: props.report.sealed ? props.today : e.day,
        flow: e.amount_minor < 0 ? 'out' : 'in',
        amount: formatMinor(Math.abs(e.amount_minor), props.report.currency),
        description: e.description,
        document_no: e.reference ?? '',
        reason: '',
        with_new: true,
    });
    correction.reset();
    correction.clearErrors();
    correcting.value = e;
}

function saveCorrection(): void {
    if (!correcting.value) {
        return;
    }
    correction.post(CashController.correct.url(correcting.value.id), {
        preserveScroll: true,
        onSuccess: () => (correcting.value = null),
    });
}

const sealing = ref(false);
const seal = useForm({ month: '' });
const sealErrors = computed(
    () => seal.errors as Record<string, string | undefined>,
);

function askSeal(): void {
    seal.clearErrors();
    sealing.value = true;
}

function sealMonth(): void {
    seal.month = props.report.month;
    seal.post(CashController.seal.url(), {
        preserveScroll: true,
        onSuccess: () => (sealing.value = false),
    });
}
</script>

<template>
    <Head :title="$t('bank:cash.title')" />

    <div class="space-y-6 px-4 py-6">
        <div
            class="flex flex-wrap items-start justify-between gap-4 [&>header]:mb-0"
        >
            <Heading
                :title="$t('bank:cash.title')"
                :description="$t('bank:cash.description')"
            />
            <Button v-if="can.write" data-test="new-entry" @click="add">{{
                $t('bank:cash.new')
            }}</Button>
        </div>

        <BankTabs current="cash" />

        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ $t('bank:cash.balance') }}
                </p>
                <p class="text-2xl tabular-nums" data-test="cash-balance">
                    <bdi>{{ money(balance) }}</bdi>
                </p>
            </div>
            <div class="flex flex-wrap items-end gap-2">
                <SelectField
                    v-model="month"
                    name="month"
                    class="min-w-40"
                    :label="$t('bank:cash.month')"
                    :errors="{}"
                    :options="monthOptions"
                />
                <Button variant="outline" as-child>
                    <a :href="exportUrl('csv')" data-test="export-csv">{{
                        $t('bank:cash.export_csv')
                    }}</a>
                </Button>
                <Button variant="outline" as-child>
                    <a :href="exportUrl('pdf')" data-test="export-pdf">{{
                        $t('bank:cash.export_pdf')
                    }}</a>
                </Button>
                <Button
                    v-if="can.seal"
                    variant="secondary"
                    data-test="seal"
                    @click="askSeal"
                    >{{ $t('bank:cash.seal') }}</Button
                >
            </div>
        </div>

        <p class="text-sm">
            <Badge
                :variant="report.sealed ? 'secondary' : 'outline'"
                data-test="seal-state"
                >{{
                    report.sealed
                        ? $t('bank:cash.sealed')
                        : $t('bank:cash.not_sealed')
                }}</Badge
            >
            <span v-if="report.hash" class="ms-2 text-muted-foreground"
                >{{ $t('bank:cash.hash') }}:
                <bdi class="font-mono text-xs break-all">{{
                    report.hash
                }}</bdi></span
            >
        </p>

        <EmptyState
            v-if="report.entries.length === 0"
            :icon="Wallet"
            :title="$t('bank:cash.empty')"
        />

        <div class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm" data-test="cash-entries">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="c in ['number', 'day', 'description']"
                            :key="c"
                            scope="col"
                            class="px-3 py-2 text-start font-medium"
                        >
                            {{ $t(`bank:cash.col.${c}`) }}
                        </th>
                        <th
                            v-for="c in ['in', 'out', 'balance']"
                            :key="c"
                            scope="col"
                            class="px-3 py-2 text-end font-medium"
                        >
                            {{ $t(`bank:cash.col.${c}`) }}
                        </th>
                        <th v-if="can.write" scope="col" class="w-0">
                            <span class="sr-only">{{
                                $t('bank:cash.col.actions')
                            }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="border-t" data-test="opening">
                        <td colspan="5" class="px-3 py-2 font-medium">
                            {{ $t('bank:cash.opening') }}
                        </td>
                        <td class="px-3 py-2 text-end tabular-nums">
                            <bdi>{{ money(report.opening_minor) }}</bdi>
                        </td>
                        <td v-if="can.write"></td>
                    </tr>
                    <tr
                        v-for="e in report.entries"
                        :key="e.id"
                        class="border-t"
                        :data-test="`entry-${e.number}`"
                    >
                        <td class="px-3 py-2 whitespace-nowrap">
                            <bdi>{{ e.number }}</bdi>
                        </td>
                        <td class="px-3 py-2 whitespace-nowrap">
                            <bdi>{{ formatDay(e.day) }}</bdi>
                        </td>
                        <td class="px-3 py-2">
                            <bdi class="block">{{ e.description }}</bdi>
                            <span
                                v-if="e.reference"
                                class="block text-xs text-muted-foreground"
                                >{{ $t('bank:cash.col.document_no') }}:
                                <bdi>{{ e.reference }}</bdi></span
                            >
                            <span
                                v-if="e.reverses"
                                class="block text-xs text-muted-foreground"
                                >{{
                                    $t('bank:cash.reversal_of', {
                                        number: e.reverses,
                                    })
                                }}: <bdi>{{ e.reason }}</bdi></span
                            >
                            <Badge v-if="e.reversed" variant="outline">{{
                                $t('bank:cash.reversed')
                            }}</Badge>
                        </td>
                        <td class="px-3 py-2 text-end tabular-nums">
                            <bdi v-if="e.amount_minor > 0">{{
                                money(e.amount_minor)
                            }}</bdi>
                        </td>
                        <td class="px-3 py-2 text-end tabular-nums">
                            <bdi v-if="e.amount_minor < 0">{{
                                money(-e.amount_minor)
                            }}</bdi>
                        </td>
                        <td class="px-3 py-2 text-end tabular-nums">
                            <bdi>{{ money(e.balance_minor) }}</bdi>
                        </td>
                        <td v-if="can.write" class="px-3 py-2 text-end">
                            <Button
                                v-if="e.correctable"
                                variant="ghost"
                                size="sm"
                                :data-test="`correct-${e.number}`"
                                @click="correct(e)"
                                >{{ $t('bank:cash.correct') }}</Button
                            >
                        </td>
                    </tr>
                    <tr class="border-t" data-test="closing">
                        <td colspan="5" class="px-3 py-2 font-medium">
                            {{ $t('bank:cash.closing') }}
                        </td>
                        <td class="px-3 py-2 text-end font-medium tabular-nums">
                            <bdi>{{ money(report.closing_minor) }}</bdi>
                        </td>
                        <td v-if="can.write"></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <FormDialog
        v-model:open="adding"
        :title="$t('bank:cash.new')"
        :save="$t('bank:cash.save')"
        :processing="entry.processing"
        @submit="save"
    >
        <TextField
            v-model="entry.day"
            name="day"
            type="date"
            :label="$t('bank:cash.col.day')"
            :errors="entryErrors"
            required
        />
        <SelectField
            v-model="entry.flow"
            name="flow"
            :label="$t('bank:cash.flow')"
            :errors="entryErrors"
            :options="flows"
        />
        <TextField
            v-model="entry.amount"
            name="amount"
            inputmode="decimal"
            :label="$t('bank:cash.amount', { currency: report.currency })"
            :errors="entryErrors"
            required
        />
        <TextField
            v-model="entry.document_no"
            name="document_no"
            :maxlength="64"
            :label="$t('bank:cash.col.document_no')"
            :errors="entryErrors"
        />
        <TextField
            v-model="entry.description"
            name="description"
            class="sm:col-span-2"
            :maxlength="200"
            :label="$t('bank:cash.col.description')"
            :errors="entryErrors"
            required
        />
    </FormDialog>

    <FormDialog
        v-model:open="correctionOpen"
        :title="
            $t('bank:cash.correct_title', { number: correcting?.number ?? '' })
        "
        :description="$t('bank:cash.correct_help')"
        :save="$t('bank:cash.correct_save')"
        :processing="correction.processing"
        @submit="saveCorrection"
    >
        <div class="space-y-2 sm:col-span-2">
            <InputError :message="correctionErrors.entry" />
            <!-- Also a refused balance when only the reversal is made. -->
            <InputError
                v-if="!correction.with_new"
                :message="correctionErrors.amount ?? correctionErrors.day"
            />
        </div>
        <TextField
            v-model="correction.reason"
            name="reason"
            class="sm:col-span-2"
            :maxlength="200"
            :label="$t('bank:cash.reason')"
            :errors="correctionErrors"
            required
        />
        <label class="flex min-h-10 items-center gap-2 text-sm sm:col-span-2">
            <input
                v-model="correction.with_new"
                type="checkbox"
                class="size-4 pointer-coarse:size-6"
                data-test="with-new"
            />
            {{ $t('bank:cash.with_new') }}
        </label>
        <template v-if="correction.with_new">
            <TextField
                v-model="correction.day"
                name="day"
                type="date"
                :label="$t('bank:cash.col.day')"
                :errors="correctionErrors"
                required
            />
            <SelectField
                v-model="correction.flow"
                name="flow"
                :label="$t('bank:cash.flow')"
                :errors="correctionErrors"
                :options="flows"
            />
            <TextField
                v-model="correction.amount"
                name="amount"
                inputmode="decimal"
                :label="$t('bank:cash.amount', { currency: report.currency })"
                :errors="correctionErrors"
                required
            />
            <TextField
                v-model="correction.document_no"
                name="document_no"
                :maxlength="64"
                :label="$t('bank:cash.col.document_no')"
                :errors="correctionErrors"
            />
            <TextField
                v-model="correction.description"
                name="description"
                class="sm:col-span-2"
                :maxlength="200"
                :label="$t('bank:cash.col.description')"
                :errors="correctionErrors"
                required
            />
        </template>
    </FormDialog>

    <FormDialog
        v-model:open="sealing"
        :title="
            $t('bank:cash.seal_title', { month: formatMonth(report.month) })
        "
        :description="$t('bank:cash.seal_help')"
        :save="$t('bank:cash.seal')"
        :processing="seal.processing"
        @submit="sealMonth"
    >
        <InputError class="sm:col-span-2" :message="sealErrors.month" />
    </FormDialog>
</template>
