<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router, useForm, usePage, useRemember } from '@inertiajs/vue3';
import { ArrowRight, ReceiptText } from '@lucide/vue';
import { computed, reactive, ref, useTemplateRef, watch } from 'vue';
import type { Ref } from 'vue';
import BankController from '@/actions/Modules/Bank/Http/BankController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import SelectField from '@/components/SelectField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDay, formatMoney } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import SplitDialog from '../components/SplitDialog.vue';

interface Payable {
    user_id: string;
    name: string;
    amount: string;
    amount_minor: number;
    count: number;
    changed: boolean;
    /** The day of an earlier transfer file that held an open expense of the person. */
    filed_on?: string | null;
}

const props = defineProps<{
    account: {
        id: string;
        name: string;
        currency: string;
        iban: string | null;
    };
    statements: {
        id: string;
        from_on: string;
        to_on: string;
        opening: string | null;
        closing: string | null;
    }[];
    transactions: {
        id: string;
        booked_on: string;
        amount: string;
        amount_minor: number;
        negative: boolean;
        /** The bank books this as taking a payment back. */
        reversal?: boolean;
        currency: string;
        counterparty: string | null;
        reference: string | null;
        status: string;
        matches: { id: string; amount: string; amount_minor: number }[];
        /** The expenses this payment paid back. */
        payout?: { amount_minor: number; count: number } | null;
        /** The supplier invoice this payment paid. */
        supplier?: { amount_minor: number } | null;
        returned: boolean;
        unverified: boolean;
        /** The account of the payer is remembered as a customer. */
        remembered?: boolean;
        receipts?: { id: string; name: string }[];
    }[];
    proposals: {
        transaction_id: string;
        invoice_id: string;
        number: string;
        customer: string;
        counterparty: string;
        rank: string;
        amount: string;
        amount_minor: number;
        open: string;
        open_minor: number;
        /** The currency of the invoice and what confirming books on it. */
        currency?: string;
        invoice_amount_minor?: number;
        /** BAM for one EUR, only when the payment is in the other currency. */
        rate?: string | null;
        /** The bank named the payer's account and it is not remembered for this customer. */
        can_remember?: boolean;
        /** Clear, and may be confirmed with others at once. */
        together?: boolean;
        booked_on?: string;
        reference?: string | null;
        unverified?: boolean;
    }[];
    /** Outgoing payments proposed for expenses to pay back. */
    payouts?: {
        transaction_id: string;
        name: string;
        rank: string;
        amount_minor: number;
        count: number;
        expense_ids: string[];
    }[];
    /** Outgoing payments proposed for the supplier invoice they name. */
    supplierPayouts?: {
        transaction_id: string;
        invoice_id: string;
        number: string;
        supplier: string;
        amount_minor: number;
    }[];
    /** Sent only while a payment is split by hand. */
    openInvoices?: {
        id: string;
        number: string;
        customer: string;
        open_minor: number;
        /** Only for an invoice of the other currency. */
        currency?: string;
        due_minor?: number;
        rate?: string;
    }[];
    /** Only payments without a receipt are listed. */
    missing?: boolean;
    csvMapping: Record<string, string | number | boolean | null> | null;
    transfer: {
        ready: Payable[];
        missing: Payable[];
        sepa: boolean;
    } | null;
    can: {
        import: boolean;
        match: boolean;
        payout?: boolean;
        supplier?: boolean;
        receipts?: boolean;
    };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [{ title: t('bank:title'), href: BankController.index() }],
    }),
});

const input = useTemplateRef('input');
// Payments without a receipt: money that left the account and nothing explains it yet (S-1732).
// The server chooses them, so also the ones older than the latest page of transactions are found.
const onlyMissing = ref(props.missing === true);
watch(onlyMissing, (on) =>
    router.get(
        BankController.show.url(props.account.id),
        on ? { missing: 1 } : {},
        { preserveScroll: true, preserveState: true },
    ),
);
const receiptForm = useForm<{ receipt: File | null }>({ receipt: null });

function addReceipt(id: string, event: Event): void {
    const field = event.target as HTMLInputElement;
    receiptForm.receipt = field.files?.[0] ?? null;
    field.value = '';

    if (receiptForm.receipt) {
        receiptForm.post(BankController.addReceipt.url(id), {
            preserveScroll: true,
        });
    }
}

const paying = ref<string[]>([]);
// The day of the person's own calendar, not of UTC: just after midnight that is still yesterday.
const payDay = ref(new Date().toLocaleDateString('en-CA'));
// The download leaves the page as it is: what was just asked for is remembered here (S-1730),
// with the history entry, so that the way back does not forget it.
const asked = useRemember<Record<string, string>>(
    {},
    `transfer-asked:${props.account.id}`,
) as unknown as Ref<Record<string, string>>;
const filedOn = (p: Payable): string | null =>
    asked.value[p.user_id] ?? p.filed_on ?? null;
const askedAgain = computed(() =>
    (props.transfer?.ready ?? []).some(
        (p) => paying.value.includes(p.user_id) && filedOn(p),
    ),
);
function rememberAsked(): void {
    const today = new Date().toLocaleDateString('en-CA');
    asked.value = {
        ...asked.value,
        ...Object.fromEntries(paying.value.map((id) => [id, today])),
    };
}
const transferUrl = computed(() =>
    BankController.transfer.url(props.account.id, {
        query: {
            user_ids: paying.value,
            execution_date: payDay.value,
            // Said only with the warning on the screen.
            again: askedAgain.value ? 1 : undefined,
        },
    }),
);
const acting = useForm<{ invoice_id: string; remember: boolean }>({
    invoice_id: '',
    remember: false,
});
const remember = reactive<Record<string, boolean>>({});

function confirm(transaction: string, invoice: string): void {
    acting.invoice_id = invoice;
    acting.remember = remember[transaction] ?? false;
    acting.post(BankController.match.url(transaction), {
        preserveScroll: true,
    });
}

// Several clear proposals at once: the person sees the list and the total first. The server takes at most 50.
const together = computed(() =>
    props.proposals.filter((p) => p.together).slice(0, 50),
);
const togetherTotal = computed(() =>
    together.value.reduce((sum, p) => sum + p.amount_minor, 0),
);
const reviewing = ref(false);
const booking = useForm<{
    items: {
        transaction_id: string;
        invoice_id: string;
        amount_minor: number;
    }[];
}>({ items: [] });

function bookClear(): void {
    booking.items = together.value.map((p) => ({
        transaction_id: p.transaction_id,
        invoice_id: p.invoice_id,
        amount_minor: p.amount_minor,
    }));
    booking.post(BankController.matchClear.url(props.account.id), {
        preserveScroll: true,
        onSuccess: () => {
            reviewing.value = false;
        },
    });
}

// A payment received that the server would still take a confirmation for can be split by hand (S-1728).
const splitting = ref<string | null>(null);
const splitOf = computed(() =>
    props.transactions.find((tx) => tx.id === splitting.value),
);

function splittable(tx: (typeof props.transactions)[number]): boolean {
    return (
        props.can.match &&
        !tx.negative &&
        !tx.reversal &&
        !tx.returned &&
        (tx.status === 'open' || tx.status === 'partial')
    );
}

function forget(transaction: string): void {
    acting.post(BankController.forget.url(transaction), {
        preserveScroll: true,
    });
}

function ignore(transaction: string): void {
    acting.post(BankController.ignore.url(transaction), {
        preserveScroll: true,
    });
}

const payingOut = useForm<{ expense_ids: string[] }>({ expense_ids: [] });

function payoutOf(transaction: string) {
    return props.payouts?.find((p) => p.transaction_id === transaction);
}

function payOut(transaction: string): void {
    payingOut.expense_ids = payoutOf(transaction)?.expense_ids ?? [];
    payingOut.post(BankController.payout.url(transaction), {
        preserveScroll: true,
    });
}

function undoPayout(transaction: string): void {
    payingOut.post(BankController.undoPayout.url(transaction), {
        preserveScroll: true,
    });
}

const payingBill = useForm<{ invoice_id: string }>({ invoice_id: '' });

function billsOf(transaction: string) {
    return (props.supplierPayouts ?? []).filter(
        (p) => p.transaction_id === transaction,
    );
}

function payBill(transaction: string, invoice: string): void {
    payingBill.invoice_id = invoice;
    payingBill.post(BankController.paySupplier.url(transaction), {
        preserveScroll: true,
    });
}

function undoBill(transaction: string): void {
    payingBill.post(BankController.undoSupplier.url(transaction), {
        preserveScroll: true,
    });
}

// A refused transfer file comes back as an error of the page, not of a form: its link is a plain download.
const page = usePage();
const actionError = computed(() => {
    const e = acting.errors as Record<string, string | undefined>;
    const refused = (page.props?.errors ?? {}) as Record<
        string,
        string | undefined
    >;

    return (
        Object.values(e)[0] ??
        Object.values(booking.errors as Record<string, string>)[0] ??
        Object.values(payingOut.errors as Record<string, string>)[0] ??
        Object.values(payingBill.errors as Record<string, string>)[0] ??
        refused.execution_date ??
        refused.user_ids ??
        refused.transfer
    );
});

function undo(match: string): void {
    acting.post(BankController.undo.url(match), { preserveScroll: true });
}

function proposalOf(transaction: string) {
    return props.proposals.find((p) => p.transaction_id === transaction);
}
const form = useForm<{ file: File | null }>({ file: null });
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function upload(file: File): void {
    form.file = file;
    form.post(BankController.import.url(props.account.id), {
        forceFormData: true,
        preserveScroll: true,
        onFinish: () => {
            form.reset();
            if (input.value) {
                input.value.value = '';
            }
        },
    });
}

// The first lines of a CSV file are read here, in the browser, to offer its columns; nothing is sent before the person confirms.
const csv = ref<{ file: File; columns: string[]; rows: string[][] } | null>(
    null,
);
const saved = props.csvMapping;
const mapping = reactive({
    date: String(saved?.date ?? '0'),
    amount: saved ? String(saved.amount ?? '') : '1',
    debit: String(saved?.debit ?? ''),
    credit: String(saved?.credit ?? ''),
    reference: String(saved?.reference ?? ''),
    counterparty: String(saved?.counterparty ?? ''),
    date_format: String(saved?.date_format ?? 'd.m.Y'),
    decimal: String(saved?.decimal ?? ','),
    header: saved?.header !== false,
});
const csvForm = useForm<{ file: File | null }>({ file: null });
const csvErrors = computed(() => {
    const out: Record<string, string | undefined> = {};
    for (const [key, value] of Object.entries(csvForm.errors)) {
        out[key.replace(/^mapping\./, '')] = value as string;
    }
    return out;
});

function cells(line: string, delimiter: string): string[] {
    const out: string[] = [];
    let cell = '';
    let quoted = false;
    for (const char of line) {
        if (char === '"') {
            quoted = !quoted;
        } else if (char === delimiter && !quoted) {
            out.push(cell);
            cell = '';
        } else {
            cell += char;
        }
    }
    out.push(cell);

    return out.map((c) => c.trim());
}

async function pick(event: Event): Promise<void> {
    const file = (event.target as HTMLInputElement).files?.[0] ?? null;
    if (!file) {
        return;
    }
    if (!/\.csv$/i.test(file.name)) {
        upload(file);

        return;
    }
    const lines = (await file.slice(0, 8192).text())
        .replace(/^﻿/, '')
        .split(/\r?\n/)
        .filter((l) => l.trim() !== '')
        .slice(0, 4);
    const delimiter = [';', ',', '\t'].reduce((best, d) =>
        (lines[0] ?? '').split(d).length > (lines[0] ?? '').split(best).length
            ? d
            : best,
    );
    const rows = lines.map((l) => cells(l, delimiter));
    csv.value = {
        file,
        columns: (rows[0] ?? []).map((c, i) => `${i + 1}: ${c}`),
        rows: rows.slice(1),
    };
}

const columnOptions = computed(() => [
    { value: '', text: t('bank:import.col.none') },
    ...(csv.value?.columns ?? []).map((text, i) => ({
        value: String(i),
        text,
    })),
]);

function importCsv(): void {
    if (!csv.value) {
        return;
    }
    csvForm
        .transform(() => ({ file: csv.value?.file, mapping: { ...mapping } }))
        .post(BankController.import.url(props.account.id), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                csv.value = null;
            },
            onFinish: () => {
                if (input.value) {
                    input.value.value = '';
                }
            },
        });
}
</script>

<template>
    <Head :title="account.name" />

    <div class="space-y-6 px-4 py-6">
        <div
            class="flex flex-wrap items-start justify-between gap-4 [&>header]:mb-0"
        >
            <Heading
                :title="account.name"
                :description="`${account.iban ?? ''} · ${account.currency}`"
            />
            <div v-if="can.import" class="grid gap-1">
                <!-- The browser's own file field speaks its own language: a labelled button does the choosing. -->
                <input
                    id="statement"
                    ref="input"
                    type="file"
                    accept=".xml,.sta,.mt940,.940,.txt,.csv,text/xml,application/xml,text/plain,text/csv"
                    class="sr-only"
                    tabindex="-1"
                    aria-hidden="true"
                    data-test="statement-input"
                    @change="pick"
                />
                <!-- A real button: the style of form labels would make a label unreadable as one. -->
                <Button
                    type="button"
                    class="justify-self-start"
                    aria-describedby="statement-help"
                    @click="input?.click()"
                    >{{ $t('bank:import.choose') }}</Button
                >
                <p id="statement-help" class="text-sm text-muted-foreground">
                    {{ $t('bank:import.help') }}
                </p>
                <InputError :message="errors.file" />
            </div>
        </div>

        <section
            v-if="csv"
            class="space-y-4 rounded-lg border p-4"
            data-test="csv-panel"
        >
            <div>
                <h2 class="text-base font-semibold">
                    {{ $t('bank:import.csv_title') }}
                </h2>
                <p class="text-sm text-muted-foreground">
                    {{ $t('bank:import.csv_help') }}
                </p>
            </div>
            <div class="overflow-x-auto rounded-md border">
                <table class="w-full text-xs">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th
                                v-for="c in csv.columns"
                                :key="c"
                                scope="col"
                                class="px-2 py-1 text-start font-medium"
                            >
                                <bdi>{{ c }}</bdi>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="(row, i) in csv.rows"
                            :key="i"
                            class="border-t"
                        >
                            <td
                                v-for="(c, j) in row"
                                :key="j"
                                class="px-2 py-1"
                            >
                                <bdi>{{ c }}</bdi>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <SelectField
                    v-model="mapping.date"
                    name="date"
                    :label="$t('bank:import.col.date')"
                    :errors="csvErrors"
                    :options="columnOptions.slice(1)"
                />
                <SelectField
                    v-model="mapping.amount"
                    name="amount"
                    :label="$t('bank:import.col.amount')"
                    :errors="csvErrors"
                    :options="columnOptions"
                />
                <SelectField
                    v-model="mapping.debit"
                    name="debit"
                    :label="$t('bank:import.col.debit')"
                    :errors="csvErrors"
                    :options="columnOptions"
                />
                <SelectField
                    v-model="mapping.credit"
                    name="credit"
                    :label="$t('bank:import.col.credit')"
                    :errors="csvErrors"
                    :options="columnOptions"
                />
                <SelectField
                    v-model="mapping.reference"
                    name="reference"
                    :label="$t('bank:import.col.reference')"
                    :errors="csvErrors"
                    :options="columnOptions"
                />
                <SelectField
                    v-model="mapping.counterparty"
                    name="counterparty"
                    :label="$t('bank:import.col.counterparty')"
                    :errors="csvErrors"
                    :options="columnOptions"
                />
                <SelectField
                    v-model="mapping.date_format"
                    name="date_format"
                    :label="$t('bank:import.date_format')"
                    :errors="csvErrors"
                    :options="[
                        { value: 'd.m.Y', text: '31.12.2026' },
                        { value: 'Y-m-d', text: '2026-12-31' },
                        { value: 'd/m/Y', text: '31/12/2026' },
                        { value: 'm/d/Y', text: '12/31/2026' },
                    ]"
                />
                <SelectField
                    v-model="mapping.decimal"
                    name="decimal"
                    :label="$t('bank:import.decimal')"
                    :errors="csvErrors"
                    :options="[
                        { value: ',', text: $t('bank:import.decimal.comma') },
                        { value: '.', text: $t('bank:import.decimal.point') },
                    ]"
                />
            </div>
            <label class="flex items-center gap-2 text-sm">
                <input
                    v-model="mapping.header"
                    type="checkbox"
                    class="size-4"
                />
                {{ $t('bank:import.header') }}
            </label>
            <InputError :message="csvErrors.file" />
            <div class="flex gap-2">
                <Button
                    :disabled="csvForm.processing"
                    data-test="csv-go"
                    @click="importCsv"
                    >{{ $t('bank:import.csv_go') }}</Button
                >
                <Button variant="ghost" @click="csv = null">{{
                    $t('bank:import.csv_cancel')
                }}</Button>
            </div>
        </section>

        <section
            v-if="
                transfer && (transfer.ready.length || transfer.missing.length)
            "
            class="space-y-3 rounded-lg border p-4"
            data-test="transfer-panel"
        >
            <h2 class="text-base font-semibold">
                {{ $t('bank:transfer.title') }}
            </h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('bank:transfer.help') }}
            </p>
            <ul v-if="transfer.ready.length" class="space-y-1 text-sm">
                <li v-for="p in transfer.ready" :key="p.user_id">
                    <label class="flex min-h-10 items-center gap-2">
                        <input
                            v-model="paying"
                            type="checkbox"
                            :value="p.user_id"
                            :data-test="`pay-${p.user_id}`"
                        />
                        <span>{{ p.name }}</span>
                        <Badge
                            v-if="p.changed"
                            variant="outline"
                            :data-test="`changed-${p.user_id}`"
                            >{{ $t('bank:transfer.changed') }}</Badge
                        >
                        <Badge
                            v-if="filedOn(p)"
                            variant="outline"
                            :data-test="`filed-${p.user_id}`"
                            >{{
                                $t('bank:transfer.filed', {
                                    day: formatDay(filedOn(p)!),
                                })
                            }}</Badge
                        >
                        <bdi class="ms-auto tabular-nums">{{
                            formatMoney(p.amount_minor, account.currency)
                        }}</bdi>
                        <span class="text-muted-foreground">{{
                            $t('bank:transfer.count', { count: p.count })
                        }}</span>
                    </label>
                </li>
            </ul>
            <div v-if="transfer.missing.length" class="text-sm">
                <p class="font-medium">{{ $t('bank:transfer.missing') }}</p>
                <ul class="text-muted-foreground">
                    <li v-for="p in transfer.missing" :key="p.user_id">
                        {{ p.name }}
                        <bdi class="tabular-nums">{{
                            formatMoney(p.amount_minor, account.currency)
                        }}</bdi>
                    </li>
                </ul>
            </div>
            <p
                v-if="askedAgain"
                role="alert"
                class="text-sm font-medium"
                data-test="filed-warning"
            >
                {{ $t('bank:transfer.again') }}
            </p>
            <div
                v-if="transfer.ready.length"
                class="flex flex-wrap items-end gap-3"
            >
                <label class="grid gap-1 text-sm">
                    {{ $t('bank:transfer.date') }}
                    <Input
                        v-model="payDay"
                        type="date"
                        class="w-44"
                        data-test="pay-day"
                    />
                </label>
                <!-- A link can not be disabled: with nobody ticked or no day there is none. -->
                <Button v-if="paying.length && payDay" as-child>
                    <a
                        :href="transferUrl"
                        data-test="transfer-go"
                        @click="rememberAsked"
                        >{{ $t('bank:transfer.make') }}</a
                    >
                </Button>
                <Button v-else disabled data-test="transfer-none">{{
                    $t('bank:transfer.make')
                }}</Button>
                <span class="text-xs text-muted-foreground">{{
                    transfer.sepa
                        ? $t('bank:transfer.sepa')
                        : $t('bank:transfer.list')
                }}</span>
            </div>
        </section>

        <InputError :message="actionError" />

        <section
            v-if="can.match && together.length > 1"
            class="space-y-3 rounded-lg border p-4"
            data-test="clear-all"
        >
            <Button
                v-if="!reviewing"
                type="button"
                variant="outline"
                class="pointer-coarse:min-h-10"
                data-test="clear-open"
                @click="reviewing = true"
                >{{
                    $t('bank:matching.clear_all', { count: together.length })
                }}</Button
            >
            <template v-else>
                <h2 class="text-base font-semibold">
                    {{ $t('bank:matching.clear_title') }}
                </h2>
                <p class="text-sm text-muted-foreground">
                    {{ $t('bank:matching.clear_help') }}
                </p>
                <ul class="divide-y text-sm">
                    <li
                        v-for="p in together"
                        :key="p.transaction_id"
                        class="flex flex-wrap items-center justify-between gap-2 py-2"
                        data-test="clear-row"
                    >
                        <span>
                            <bdi class="font-medium">{{ p.number }}</bdi>
                            <bdi class="ms-2">{{ p.customer }}</bdi>
                            <span class="block text-xs text-muted-foreground"
                                >{{ $t('bank:matching.payer') }}:
                                <bdi>{{ p.counterparty }}</bdi></span
                            >
                            <span class="block text-xs text-muted-foreground"
                                ><bdi v-if="p.booked_on">{{
                                    formatDay(p.booked_on)
                                }}</bdi>
                                <bdi class="ms-2">{{ p.reference }}</bdi>
                                <Badge
                                    v-if="p.unverified"
                                    variant="outline"
                                    class="ms-2"
                                    >{{
                                        $t('bank:transactions.unverified')
                                    }}</Badge
                                ></span
                            >
                        </span>
                        <bdi class="tabular-nums">{{
                            formatMoney(p.amount_minor, account.currency)
                        }}</bdi>
                    </li>
                </ul>
                <p
                    class="flex justify-between gap-2 border-t pt-2 font-semibold"
                    data-test="clear-total"
                >
                    <span>{{ $t('bank:matching.clear_total') }}</span>
                    <bdi class="tabular-nums">{{
                        formatMoney(togetherTotal, account.currency)
                    }}</bdi>
                </p>
                <div class="flex flex-wrap gap-2">
                    <Button
                        type="button"
                        class="pointer-coarse:min-h-10"
                        :disabled="booking.processing"
                        data-test="clear-go"
                        @click="bookClear"
                        >{{
                            $t('bank:matching.clear_go', {
                                count: together.length,
                            })
                        }}</Button
                    >
                    <Button
                        type="button"
                        variant="ghost"
                        class="pointer-coarse:min-h-10"
                        @click="reviewing = false"
                        >{{ $t('bank:matching.clear_cancel') }}</Button
                    >
                </div>
            </template>
        </section>

        <EmptyState
            v-if="transactions.length === 0"
            :icon="ReceiptText"
            :title="$t('bank:transactions.empty')"
            :description="$t('bank:transactions.empty_help')"
        />
        <label
            v-if="transactions.length || onlyMissing"
            class="flex min-h-10 items-center gap-2 text-sm"
            ><input
                v-model="onlyMissing"
                type="checkbox"
                data-test="only-missing"
            />{{ $t('bank:receipts.only_missing') }}</label
        >
        <InputError :message="receiptForm.errors.receipt" />
        <div
            v-if="transactions.length"
            class="relative overflow-x-auto rounded-lg border"
        >
            <table class="w-full text-sm" data-test="transactions">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            scope="col"
                            class="px-3 py-2 text-start font-medium"
                        >
                            {{ $t('bank:transactions.day') }}
                        </th>
                        <th
                            scope="col"
                            class="px-3 py-2 text-start font-medium"
                        >
                            {{ $t('bank:transactions.counterparty') }}
                        </th>
                        <th
                            scope="col"
                            class="px-3 py-2 text-start font-medium"
                        >
                            {{ $t('bank:transactions.reference') }}
                        </th>
                        <th scope="col" class="px-3 py-2 text-end font-medium">
                            {{ $t('bank:transactions.amount') }}
                        </th>
                        <th
                            scope="col"
                            class="px-3 py-2 text-start font-medium"
                        >
                            {{ $t('bank:transactions.status') }}
                        </th>
                        <th
                            scope="col"
                            class="px-3 py-2 text-start font-medium"
                        >
                            {{ $t('bank:receipts.column') }}
                        </th>
                        <td
                            v-if="can.match || can.payout || can.supplier"
                            class="w-0"
                        ></td>
                    </tr>
                </thead>
                <tbody v-for="tx in transactions" :key="tx.id">
                    <tr class="border-t">
                        <td class="px-3 py-2">
                            <bdi>{{ formatDay(tx.booked_on) }}</bdi>
                        </td>
                        <td class="px-3 py-2">
                            <bdi>{{ tx.counterparty }}</bdi>
                        </td>
                        <td class="px-3 py-2">
                            <bdi>{{ tx.reference }}</bdi>
                        </td>
                        <td
                            class="px-3 py-2 text-end tabular-nums"
                            :class="tx.negative ? 'text-destructive' : ''"
                        >
                            <bdi>{{
                                formatMoney(tx.amount_minor, tx.currency)
                            }}</bdi>
                        </td>
                        <td class="px-3 py-2">
                            <Badge variant="secondary">{{
                                $t(`bank:status.${tx.status}`)
                            }}</Badge>
                            <Badge
                                v-if="tx.unverified"
                                variant="outline"
                                class="ms-1"
                                data-test="unverified"
                                >{{ $t('bank:transactions.unverified') }}</Badge
                            >
                        </td>
                        <td class="px-3 py-2" :data-test="`receipts-${tx.id}`">
                            <a
                                v-for="r in tx.receipts ?? []"
                                :key="r.id"
                                :href="BankController.receipt.url(r.id)"
                                class="flex min-h-6 items-center underline underline-offset-4 pointer-coarse:min-h-10"
                                ><bdi>{{ r.name }}</bdi></a
                            >
                            <span
                                v-if="tx.negative && !tx.receipts?.length"
                                class="block text-destructive"
                                >{{ $t('bank:receipts.missing') }}</span
                            >
                            <label
                                v-if="can.receipts"
                                class="inline-flex min-h-6 cursor-pointer items-center text-link underline underline-offset-4 focus-within:ring-2 pointer-coarse:min-h-10"
                            >
                                {{ $t('bank:receipts.add') }}
                                <input
                                    type="file"
                                    class="sr-only"
                                    accept="application/pdf,image/png,image/jpeg,image/webp"
                                    :data-test="`add-receipt-${tx.id}`"
                                    @change="addReceipt(tx.id, $event)"
                                />
                            </label>
                        </td>
                        <td
                            v-if="can.match || can.payout || can.supplier"
                            class="px-3 py-2 text-end"
                        >
                            <Button
                                v-if="splittable(tx)"
                                variant="outline"
                                size="sm"
                                class="pointer-coarse:min-h-10"
                                data-test="split-open"
                                @click="splitting = tx.id"
                                >{{ $t('bank:matching.split') }}</Button
                            >
                            <Button
                                v-if="can.payout && tx.payout"
                                variant="ghost"
                                size="sm"
                                class="pointer-coarse:min-h-10"
                                :disabled="payingOut.processing"
                                data-test="undo-payout"
                                @click="undoPayout(tx.id)"
                                >{{ $t('bank:matching.undo') }}
                                <bdi>{{
                                    formatMoney(
                                        tx.payout.amount_minor,
                                        account.currency,
                                    )
                                }}</bdi></Button
                            >
                            <Button
                                v-if="can.supplier && tx.supplier"
                                variant="ghost"
                                size="sm"
                                class="pointer-coarse:min-h-10"
                                :disabled="payingBill.processing"
                                data-test="undo-bill"
                                @click="undoBill(tx.id)"
                                >{{ $t('bank:matching.undo') }}
                                <bdi>{{
                                    formatMoney(
                                        tx.supplier.amount_minor,
                                        account.currency,
                                    )
                                }}</bdi></Button
                            >
                            <p
                                v-if="tx.returned"
                                class="text-xs font-medium text-destructive"
                                data-test="returned"
                            >
                                {{
                                    tx.supplier
                                        ? $t('bank:supplier.returned_warning')
                                        : tx.negative
                                          ? $t('bank:payout.returned_warning')
                                          : $t('bank:matching.returned_warning')
                                }}
                            </p>
                            <Button
                                v-if="
                                    can.match &&
                                    tx.status === 'open' &&
                                    !tx.negative
                                "
                                variant="ghost"
                                size="sm"
                                :disabled="acting.processing"
                                data-test="ignore-transaction"
                                @click="ignore(tx.id)"
                                >{{ $t('bank:matching.ignore') }}</Button
                            >
                            <Button
                                v-if="can.match && tx.remembered"
                                variant="ghost"
                                size="sm"
                                class="pointer-coarse:min-h-10"
                                :disabled="acting.processing"
                                data-test="forget-payer"
                                @click="forget(tx.id)"
                                >{{ $t('bank:matching.forget') }}</Button
                            >
                            <Button
                                v-for="m in tx.matches"
                                :key="m.id"
                                variant="ghost"
                                size="sm"
                                :disabled="acting.processing"
                                data-test="undo-match"
                                @click="undo(m.id)"
                                >{{ $t('bank:matching.undo') }}
                                <bdi>{{
                                    formatMoney(
                                        m.amount_minor,
                                        account.currency,
                                    )
                                }}</bdi></Button
                            >
                        </td>
                    </tr>
                    <!-- Below its payment, so a tablet held upright does not cut it off (BL-170). -->
                    <tr
                        v-if="
                            proposalOf(tx.id) ||
                            payoutOf(tx.id) ||
                            billsOf(tx.id).length
                        "
                    >
                        <td colspan="7" class="px-3 pb-3">
                            <div
                                v-if="proposalOf(tx.id)"
                                class="flex flex-wrap items-center justify-end gap-2"
                                data-test="proposal"
                            >
                                <span class="text-start">
                                    <bdi class="font-medium">{{
                                        proposalOf(tx.id)?.number
                                    }}</bdi>
                                    <bdi
                                        v-if="proposalOf(tx.id)?.customer"
                                        class="block text-xs"
                                        >{{ $t('bank:matching.customer') }}:
                                        {{ proposalOf(tx.id)?.customer }}</bdi
                                    >
                                    <bdi class="block text-xs"
                                        >{{
                                            formatMoney(
                                                proposalOf(tx.id)
                                                    ?.invoice_amount_minor ??
                                                    proposalOf(tx.id)
                                                        ?.amount_minor ??
                                                    0,
                                                proposalOf(tx.id)?.currency ??
                                                    account.currency,
                                            )
                                        }}
                                        {{
                                            $t('bank:matching.of', {
                                                open: formatMoney(
                                                    proposalOf(tx.id)
                                                        ?.open_minor ?? 0,
                                                    proposalOf(tx.id)
                                                        ?.currency ??
                                                        account.currency,
                                                ),
                                            })
                                        }}</bdi
                                    >
                                    <span
                                        v-if="proposalOf(tx.id)?.rate"
                                        class="block text-xs font-medium"
                                        >{{
                                            $t('bank:matching.converted', {
                                                amount: formatMoney(
                                                    proposalOf(tx.id)
                                                        ?.amount_minor ?? 0,
                                                    account.currency,
                                                ),
                                                rate:
                                                    proposalOf(tx.id)?.rate ??
                                                    '',
                                                day: formatDay(tx.booked_on),
                                            })
                                        }}</span
                                    >
                                    <span
                                        class="block text-xs"
                                        :class="
                                            proposalOf(tx.id)?.rank === 'clear'
                                                ? 'text-muted-foreground'
                                                : 'font-medium text-destructive'
                                        "
                                        >{{
                                            $t(
                                                `bank:matching.rank.${proposalOf(tx.id)?.rank}`,
                                            )
                                        }}<template
                                            v-if="
                                                proposalOf(tx.id)?.rank !==
                                                'clear'
                                            "
                                            >.
                                            {{
                                                $t('bank:matching.check')
                                            }}</template
                                        ></span
                                    >
                                    <label
                                        v-if="proposalOf(tx.id)?.can_remember"
                                        class="flex min-h-6 items-center gap-2 text-xs pointer-coarse:min-h-10"
                                    >
                                        <input
                                            v-model="remember[tx.id]"
                                            type="checkbox"
                                            class="size-4"
                                            data-test="remember"
                                        />
                                        {{ $t('bank:matching.remember') }}
                                    </label>
                                </span>
                                <Button
                                    size="sm"
                                    :disabled="acting.processing"
                                    data-test="confirm-match"
                                    @click="
                                        confirm(
                                            tx.id,
                                            proposalOf(tx.id)?.invoice_id ?? '',
                                        )
                                    "
                                    >{{ $t('bank:matching.confirm') }}</Button
                                >
                            </div>
                            <div
                                v-if="payoutOf(tx.id)"
                                class="flex flex-wrap items-center justify-end gap-2"
                                data-test="payout"
                            >
                                <span class="text-start">
                                    <bdi class="block font-medium">{{
                                        payoutOf(tx.id)?.name
                                    }}</bdi>
                                    <span class="block text-xs"
                                        >{{
                                            $t('bank:transfer.count', {
                                                count:
                                                    payoutOf(tx.id)?.count ?? 0,
                                            })
                                        }}
                                        <bdi class="tabular-nums">{{
                                            formatMoney(
                                                payoutOf(tx.id)?.amount_minor ??
                                                    0,
                                                account.currency,
                                            )
                                        }}</bdi></span
                                    >
                                    <span
                                        class="block text-xs"
                                        :class="
                                            payoutOf(tx.id)?.rank === 'clear'
                                                ? 'text-muted-foreground'
                                                : 'font-medium text-destructive'
                                        "
                                        >{{
                                            $t(
                                                `bank:payout.rank.${payoutOf(tx.id)?.rank}`,
                                            )
                                        }}<template
                                            v-if="
                                                payoutOf(tx.id)?.rank !==
                                                'clear'
                                            "
                                            >.
                                            {{
                                                $t('bank:matching.check')
                                            }}</template
                                        ></span
                                    >
                                </span>
                                <Button
                                    size="sm"
                                    class="pointer-coarse:min-h-10"
                                    :disabled="payingOut.processing"
                                    data-test="confirm-payout"
                                    @click="payOut(tx.id)"
                                    >{{ $t('bank:payout.confirm') }}</Button
                                >
                            </div>
                            <div
                                v-for="bill in billsOf(tx.id)"
                                :key="bill.invoice_id"
                                class="flex flex-wrap items-center justify-end gap-2"
                                data-test="bill"
                            >
                                <span class="text-start">
                                    <bdi class="block font-medium">{{
                                        bill.number
                                    }}</bdi>
                                    <bdi class="block text-xs">{{
                                        bill.supplier
                                    }}</bdi>
                                    <bdi class="block text-xs tabular-nums">{{
                                        formatMoney(
                                            bill.amount_minor,
                                            account.currency,
                                        )
                                    }}</bdi>
                                    <span
                                        class="block text-xs text-muted-foreground"
                                        >{{
                                            $t('bank:matching.rank.clear')
                                        }}</span
                                    >
                                </span>
                                <Button
                                    size="sm"
                                    class="pointer-coarse:min-h-10"
                                    :disabled="payingBill.processing"
                                    data-test="confirm-bill"
                                    @click="payBill(tx.id, bill.invoice_id)"
                                    >{{ $t('bank:supplier.confirm') }}</Button
                                >
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <section v-if="statements.length > 0" class="space-y-2">
            <h2 class="text-base font-semibold">
                {{ $t('bank:statements.title') }}
            </h2>
            <ul
                class="divide-y rounded-lg border text-sm"
                data-test="statements"
            >
                <li
                    v-for="s in statements"
                    :key="s.id"
                    class="flex flex-wrap items-center justify-between gap-2 px-4 py-2"
                >
                    <span
                        ><bdi>{{ formatDay(s.from_on) }}</bdi>
                        <ArrowRight class="inline size-3" aria-hidden="true" />
                        <bdi>{{ formatDay(s.to_on) }}</bdi></span
                    >
                    <span class="text-muted-foreground tabular-nums">
                        <bdi>{{ s.opening ?? '·' }}</bdi>
                        <ArrowRight class="inline size-3" aria-hidden="true" />
                        <bdi>{{ s.closing ?? '·' }}</bdi>
                    </span>
                    <a
                        :href="BankController.file.url(s.id)"
                        class="text-sm underline"
                        :data-test="`file-${s.id}`"
                        >{{ $t('bank:statements.file') }}</a
                    >
                </li>
            </ul>
        </section>

        <SplitDialog
            v-if="splitOf"
            :key="splitOf.id"
            :transaction="splitOf"
            :currency="account.currency"
            :invoices="openInvoices"
            @close="splitting = null"
        />
    </div>
</template>
