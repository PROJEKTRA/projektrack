<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ArrowRight, ReceiptText } from '@lucide/vue';
import { computed, useTemplateRef } from 'vue';
import BankController from '@/actions/Modules/Bank/Http/BankController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';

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
        negative: boolean;
        currency: string;
        counterparty: string | null;
        reference: string | null;
        status: string;
        matches: { id: string; amount: string }[];
        returned: boolean;
    }[];
    proposals: {
        transaction_id: string;
        invoice_id: string;
        number: string;
        customer: string;
        counterparty: string;
        rank: string;
        amount: string;
        open: string;
    }[];
    can: { import: boolean; match: boolean };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [{ title: t('bank:title'), href: BankController.index() }],
    }),
});

const input = useTemplateRef('input');
const acting = useForm<{ invoice_id: string }>({ invoice_id: '' });

function confirm(transaction: string, invoice: string): void {
    acting.invoice_id = invoice;
    acting.post(BankController.match.url(transaction), {
        preserveScroll: true,
    });
}

function ignore(transaction: string): void {
    acting.post(BankController.ignore.url(transaction), {
        preserveScroll: true,
    });
}

const actionError = computed(() => {
    const e = acting.errors as Record<string, string | undefined>;
    return Object.values(e)[0];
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

function pick(event: Event): void {
    form.file = (event.target as HTMLInputElement).files?.[0] ?? null;
    if (form.file) {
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
                    accept=".xml,.sta,.mt940,.940,.txt,text/xml,application/xml,text/plain"
                    class="peer sr-only"
                    aria-describedby="statement-help"
                    data-test="statement-input"
                    @change="pick"
                />
                <Button
                    as-child
                    class="cursor-pointer peer-focus-visible:ring-2 peer-focus-visible:ring-ring peer-focus-visible:ring-offset-2"
                    ><label for="statement">{{
                        $t('bank:import.choose')
                    }}</label></Button
                >
                <p id="statement-help" class="text-sm text-muted-foreground">
                    {{ $t('bank:import.help') }}
                </p>
                <InputError :message="errors.file" />
            </div>
        </div>

        <InputError :message="actionError" />

        <EmptyState
            v-if="transactions.length === 0"
            :icon="ReceiptText"
            :title="$t('bank:transactions.empty')"
            :description="$t('bank:transactions.empty_help')"
        />
        <div v-else class="relative overflow-x-auto rounded-lg border">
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
                        <td v-if="can.match" class="w-0"></td>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="tx in transactions"
                        :key="tx.id"
                        class="border-t"
                    >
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
                            <bdi>{{ tx.amount }} {{ tx.currency }}</bdi>
                        </td>
                        <td class="px-3 py-2">
                            <Badge variant="secondary">{{
                                $t(`bank:status.${tx.status}`)
                            }}</Badge>
                        </td>
                        <td v-if="can.match" class="px-3 py-2 text-end">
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
                                        >{{ proposalOf(tx.id)?.amount }}
                                        {{
                                            $t('bank:matching.of', {
                                                open:
                                                    proposalOf(tx.id)?.open ??
                                                    '',
                                            })
                                        }}</bdi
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
                            <p
                                v-if="tx.returned"
                                class="text-xs font-medium text-destructive"
                                data-test="returned"
                            >
                                {{ $t('bank:matching.returned_warning') }}
                            </p>
                            <Button
                                v-if="tx.status === 'open' && !tx.negative"
                                variant="ghost"
                                size="sm"
                                :disabled="acting.processing"
                                data-test="ignore-transaction"
                                @click="ignore(tx.id)"
                                >{{ $t('bank:matching.ignore') }}</Button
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
                                <bdi>{{ m.amount }}</bdi></Button
                            >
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
                        <ArrowRight
                            class="inline size-3 rtl:rotate-180"
                            aria-hidden="true"
                        />
                        <bdi>{{ formatDay(s.to_on) }}</bdi></span
                    >
                    <span class="text-muted-foreground tabular-nums">
                        <bdi>{{ s.opening ?? '·' }}</bdi>
                        <ArrowRight
                            class="inline size-3 rtl:rotate-180"
                            aria-hidden="true"
                        />
                        <bdi>{{ s.closing ?? '·' }}</bdi>
                    </span>
                </li>
            </ul>
        </section>
    </div>
</template>
