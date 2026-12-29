<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { X } from '@lucide/vue';
import { computed, onMounted, ref, watch } from 'vue';
import BankController from '@/actions/Modules/Bank/Http/BankController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay, formatMoney } from '@/i18n/formats';
import { formatDecimal } from '@/lib/decimal';
import { t } from '@/i18n/strings';
import { formatMinor, parseMinor } from '@/lib/money';

interface OpenInvoice {
    id: string;
    number: string;
    customer: string;
    open_minor: number;
    /** Only for an invoice of the other currency (BAM and EUR): what pays it in full, and the rate. */
    currency?: string;
    due_minor?: number;
    rate?: string;
}

/** Splits one payment received over invoices, by the choice of the person (S-1728). */
const props = defineProps<{
    currency: string;
    transaction: {
        id: string;
        amount_minor: number;
        matches: { amount_minor: number }[];
        counterparty: string | null;
        reference: string | null;
        booked_on?: string;
    };
    /** Undefined until the server has sent them. */
    invoices?: OpenInvoice[];
}>();
const emit = defineEmits<{ close: [] }>();

// The list is not part of the page: it is read when the dialog opens, and again after a refusal.
const load = () => router.reload({ only: ['openInvoices'] });
onMounted(load);

/** The most the server takes in one confirmation, and the most found invoices shown. */
const MOST = 50;
const SHOWN = 8;
/** The most open invoices the server sends, the oldest first. */
const LISTED = 1000;

const chosen = ref<(OpenInvoice & { text: string })[]>([]);
const search = ref('');
const tried = ref(false);
const form = useForm<{
    allocations: { invoice_id: string; amount_minor: number }[];
}>({ allocations: [] });

// The list read again, after a refusal: the chosen rows follow it, and what is paid in full leaves.
watch(
    () => props.invoices,
    (invoices) => {
        if (!invoices) {
            return;
        }

        const now = new Map(invoices.map((i) => [i.id, i]));
        chosen.value = chosen.value.flatMap((row) => {
            const fresh = now.get(row.id);

            return fresh ? [{ ...fresh, text: row.text }] : [];
        });
    },
);

const amounts = computed(() =>
    chosen.value.map((i) => parseMinor(i.text, props.currency)),
);
const left = computed(
    () =>
        props.transaction.amount_minor -
        props.transaction.matches.reduce((sum, m) => sum + m.amount_minor, 0) -
        amounts.value.reduce<number>((sum, a, i) => {
            // Of an invoice of the other currency the server takes no more than pays it.
            const most = chosen.value[i].due_minor ?? Infinity;

            return sum + Math.min(a ?? 0, most);
        }, 0),
);

const found = computed(() => {
    const text = search.value.trim().toLocaleLowerCase();

    return (props.invoices ?? []).filter(
        (i) =>
            !chosen.value.some((c) => c.id === i.id) &&
            `${i.number}\n${i.customer}`.toLocaleLowerCase().includes(text),
    );
});

function add(invoice: OpenInvoice): void {
    const amount = Math.min(
        invoice.due_minor ?? invoice.open_minor,
        left.value,
    );
    chosen.value.push({
        ...invoice,
        text: amount > 0 ? formatMinor(amount, props.currency) : '',
    });
}

function problem(index: number): string | undefined {
    const amount = amounts.value[index];

    if (amount === null || amount <= 0) {
        // Nothing is said about a field the person has not filled yet.
        return tried.value || chosen.value[index].text !== ''
            ? t('bank:split.invalid')
            : undefined;
    }

    return !chosen.value[index].rate && amount > chosen.value[index].open_minor
        ? t('bank:split.above_open')
        : undefined;
}

// What the server would refuse is not sent; the server checks it all again.
function submit(): void {
    tried.value = true;

    if (
        chosen.value.length === 0 ||
        left.value < 0 ||
        chosen.value.some((_, i) => problem(i) !== undefined)
    ) {
        return;
    }

    form.allocations = chosen.value.map((invoice, i) => ({
        invoice_id: invoice.id,
        // As counted above: an invoice of the other currency takes no more than pays it.
        amount_minor: Math.min(
            amounts.value[i] as number,
            invoice.due_minor ?? Infinity,
        ),
    }));
    form.post(BankController.match.url(props.transaction.id), {
        preserveScroll: true,
        onSuccess: () => emit('close'),
        onError: load,
    });
}
</script>

<template>
    <FormDialog
        :open="true"
        :title="$t('bank:split.title')"
        :description="$t('bank:split.help')"
        :save="$t('bank:matching.confirm')"
        :processing="form.processing"
        @update:open="(open: boolean) => open || emit('close')"
        @submit="submit"
    >
        <div class="text-sm sm:col-span-2">
            <p class="font-medium">
                {{
                    $t('bank:split.payment', {
                        amount: formatMoney(transaction.amount_minor, currency),
                    })
                }}
            </p>
            <p class="text-muted-foreground">
                <bdi>{{ transaction.counterparty }}</bdi>
                <bdi class="ms-2">{{ transaction.reference }}</bdi>
            </p>
        </div>

        <ul v-if="chosen.length" class="divide-y sm:col-span-2">
            <li
                v-for="(invoice, i) in chosen"
                :key="invoice.id"
                class="flex flex-wrap items-start gap-3 py-2"
                data-test="split-row"
            >
                <span class="min-w-0 flex-1 text-sm">
                    <bdi class="block font-medium">{{ invoice.number }}</bdi>
                    <bdi class="block">{{ invoice.customer }}</bdi>
                    <span class="block text-xs text-muted-foreground">{{
                        $t('bank:matching.of', {
                            open: formatMoney(
                                invoice.open_minor,
                                invoice.currency ?? currency,
                            ),
                        })
                    }}</span>
                    <span
                        v-if="invoice.rate"
                        class="block text-xs font-medium"
                        >{{
                            $t('bank:split.converted', {
                                due: formatMoney(
                                    invoice.due_minor ?? 0,
                                    currency,
                                ),
                                rate: formatDecimal(invoice.rate),
                                day: formatDay(transaction.booked_on ?? ''),
                            })
                        }}</span
                    >
                </span>
                <TextField
                    v-model="invoice.text"
                    class="w-40"
                    :name="invoice.id"
                    :label="$t('bank:split.amount', { number: invoice.number })"
                    :errors="{ [invoice.id]: problem(i) }"
                    inputmode="decimal"
                    autocomplete="off"
                />
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    class="pointer-coarse:size-10"
                    :aria-label="
                        $t('bank:split.remove', { number: invoice.number })
                    "
                    data-test="split-remove"
                    @click="chosen.splice(i, 1)"
                    ><X aria-hidden="true"
                /></Button>
            </li>
        </ul>

        <p
            v-if="(invoices?.length ?? 0) >= LISTED"
            class="text-sm text-muted-foreground sm:col-span-2"
            data-test="split-incomplete"
        >
            {{ $t('bank:split.incomplete', { count: LISTED }) }}
        </p>

        <div class="sm:col-span-2" aria-live="polite">
            <p
                class="text-sm font-semibold"
                :class="left < 0 ? 'text-destructive' : ''"
                data-test="split-left"
            >
                {{
                    left < 0
                        ? $t('bank:split.too_much', {
                              amount: formatMoney(-left, currency),
                          })
                        : $t('bank:split.left', {
                              amount: formatMoney(left, currency),
                          })
                }}
            </p>
            <InputError
                :message="
                    tried && !chosen.length
                        ? $t('bank:split.choose')
                        : Object.values(
                              form.errors as Record<string, string>,
                          )[0]
                "
            />
        </div>

        <div v-if="chosen.length < MOST" class="space-y-2 sm:col-span-2">
            <!-- Enter in the search field must not book. -->
            <TextField
                v-model="search"
                name="search"
                :label="$t('bank:split.search')"
                :errors="{}"
                autocomplete="off"
                @keydown.enter.prevent
            />
            <p v-if="!invoices" class="text-sm text-muted-foreground">
                {{ $t('bank:split.loading') }}
            </p>
            <p v-else-if="!found.length" class="text-sm text-muted-foreground">
                {{ $t('bank:split.none') }}
            </p>
            <ul v-else class="divide-y rounded-md border">
                <li v-for="invoice in found.slice(0, SHOWN)" :key="invoice.id">
                    <button
                        type="button"
                        class="flex min-h-10 w-full flex-wrap items-center justify-between gap-2 px-3 py-2 text-start text-sm hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring"
                        data-test="split-add"
                        @click="add(invoice)"
                    >
                        <span>
                            <bdi class="font-medium">{{ invoice.number }}</bdi>
                            <bdi class="ms-2">{{ invoice.customer }}</bdi>
                        </span>
                        <bdi class="tabular-nums">{{
                            formatMoney(
                                invoice.open_minor,
                                invoice.currency ?? currency,
                            )
                        }}</bdi>
                    </button>
                </li>
            </ul>
            <p
                v-if="found.length > SHOWN"
                class="text-xs text-muted-foreground"
            >
                {{ $t('bank:split.more') }}
            </p>
        </div>
    </FormDialog>
</template>
