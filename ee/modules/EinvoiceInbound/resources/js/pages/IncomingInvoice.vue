<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import MarkPaid from '../components/MarkPaid.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import IncomingInvoiceController from '@/actions/Modules/EinvoiceInbound/Http/IncomingInvoiceController';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime, formatDay, formatMoney } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatDecimal } from '@/lib/decimal';
import { formatMinor, parseMinor } from '@/lib/money';

type Party = {
    name: string;
    vat_id: string;
    tax_number: string;
    address: string;
    email: string;
    iban: string;
};
type Share = {
    work_package_id: string;
    cost_category: string;
    amount_minor: number;
};

const props = defineProps<{
    invoice: {
        id: string;
        number: string;
        kind: string;
        /** "manual": typed in by a person. */
        syntax: string;
        has_file: boolean;
        payment: 'open' | 'paid' | null;
        paid_on: string | null;
        payment_note: string | null;
        paid_by_hand: boolean;
        status: string;
        reason: string | null;
        issue_date: string;
        due_date: string | null;
        service_from: string | null;
        service_to: string | null;
        currency: string;
        seller: Party;
        buyer: Party;
        references: {
            buyer: string;
            order: string;
            contract: string;
            project: string;
        };
        notes: string[];
        terms: string;
        lines: {
            position: string;
            description: string;
            quantity: string;
            unit: string;
            unit_price: string;
            net_minor: number;
            rate: string;
        }[];
        taxes: {
            category: string;
            rate: string;
            net_minor: number;
            tax_minor: number;
            reason: string;
        }[];
        net_minor: number;
        tax_minor: number;
        gross_minor: number;
        paid_minor: number;
        due_minor: number;
        cost_minor: number;
        supplier_company_id: string | null;
        sha256: string | null;
        received_at: string;
        received_by: string;
        sender: string | null;
        problems: string[];
        twin: string | null;
        /** Another copy of this bill that is paid. */
        twin_paid: { id: string; number: string } | null;
        allocations: (Share & { project: string; package: string })[];
        /** Expenses that may be the same cost; "same" is null while nobody answered. */
        same_costs: {
            id: string;
            spent_on: string;
            person: string;
            description: string;
            amount_minor: number;
            currency: string;
            same: boolean | null;
        }[];
    };
    can: boolean;
    /** The right and a license to mark it paid. */
    canPay: boolean;
    today: string;
    proposal: Share[];
    suppliers: { value: string; text: string }[];
    packages: { value: string; text: string }[];
    categories: string[];
}>();

defineOptions({
    layout: (page: { invoice: { id: string; number: string } }) => ({
        breadcrumbs: [
            {
                title: t('einvoice_inbound:title'),
                href: IncomingInvoiceController.index(),
            },
            {
                title: page.invoice.number,
                href: IncomingInvoiceController.show(page.invoice.id),
            },
        ],
    }),
});

const money = (minor: number) => formatMoney(minor, props.invoice.currency);
const facts = computed(() => {
    const i = props.invoice;

    return [
        ['issue_date', formatDay(i.issue_date)],
        ['due_date', i.due_date ? formatDay(i.due_date) : ''],
        [
            'period',
            [i.service_from, i.service_to]
                .filter((d): d is string => d !== null)
                .map((d) => formatDay(d))
                .join(' - '),
        ],
        ['reference', i.references.buyer],
        ['order', i.references.order],
        ['contract', i.references.contract],
        ['project', i.references.project],
    ].filter(([, value]) => value !== '');
});
const parties = computed(() =>
    (['seller', 'buyer'] as const)
        .map((role) => ({
            role,
            title: role === 'seller' ? 'supplier' : 'field.buyer',
            party: props.invoice[role],
        }))
        // Typed in, the buyer is the own company.
        .filter(({ party }) => party.name !== ''),
);

const row = (s: Share) => ({
    work_package_id: s.work_package_id,
    cost_category: s.cost_category,
    amount: formatMinor(s.amount_minor, props.invoice.currency),
});
const proposed = computed(
    () => props.invoice.allocations.length === 0 && props.proposal.length > 0,
);
const form = useForm({
    supplier_company_id: props.invoice.supplier_company_id ?? '',
    allocations: (props.invoice.allocations.length > 0
        ? props.invoice.allocations
        : props.proposal
    ).map(row),
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const shareError = computed(
    () =>
        Object.entries(errors.value).find(([key]) =>
            key.startsWith('allocations'),
        )?.[1],
);

function add(): void {
    form.allocations.push({
        work_package_id: '',
        cost_category: props.categories[0] ?? '',
        amount: '',
    });
}

// Amounts of a credit note have a minus.
function signed(text: string): number | null {
    const minor = parseMinor(
        text.trim().replace(/^-/, ''),
        props.invoice.currency,
    );

    return minor !== null && text.trim().startsWith('-') ? -minor : minor;
}

function assign(): void {
    const shares = form.allocations.map((s) => ({
        ...s,
        minor: signed(s.amount),
    }));
    form.clearErrors();

    // Text that cannot be read stays as an error and is never sent.
    if (shares.some((s) => s.minor === null)) {
        form.setError('allocations', t('einvoice_inbound:unreadable_amount'));

        return;
    }

    form.transform((data) => ({
        supplier_company_id: data.supplier_company_id || null,
        allocations: shares.map((s) => ({
            work_package_id: s.work_package_id,
            cost_category: s.cost_category,
            amount_minor: s.minor,
        })),
    })).put(IncomingInvoiceController.assign.url(props.invoice.id), {
        preserveScroll: true,
    });
}

// A package of a project closed since stays readable.
const choices = computed(() => [
    ...props.packages,
    ...props.invoice.allocations
        .filter(
            (a) => !props.packages.some((p) => p.value === a.work_package_id),
        )
        .map((a) => ({
            value: a.work_package_id,
            text: `${a.project}: ${a.package}`,
        })),
]);

const reopening = useForm({});
const comparing = useForm<{ expense_id: string; same: boolean | null }>({
    expense_id: '',
    same: null,
});

function answer(expense: string, same: boolean | null): void {
    comparing.expense_id = expense;
    comparing.same = same;
    comparing.put(IncomingInvoiceController.sameCost.url(props.invoice.id), {
        preserveScroll: true,
    });
}
const rejecting = ref(false);
const rejection = useForm({ reason: '' });
</script>

<template>
    <Head :title="invoice.number" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="space-y-2">
                <Heading
                    :title="`${$t(`einvoice_inbound:kind.${invoice.kind}`)} ${invoice.number}`"
                    :description="invoice.seller.name"
                />
                <Badge
                    :variant="
                        invoice.status === 'received' ? 'default' : 'secondary'
                    "
                    >{{
                        $t(`einvoice_inbound:status.${invoice.status}`)
                    }}</Badge
                >
                <Badge
                    v-if="invoice.syntax === 'manual'"
                    variant="outline"
                    class="ms-1"
                    data-test="by-hand"
                    >{{ $t('einvoice_inbound:manual.badge') }}</Badge
                >
                <Badge
                    v-if="invoice.payment"
                    :variant="
                        invoice.payment === 'paid' ? 'secondary' : 'outline'
                    "
                    class="ms-1"
                    data-test="payment"
                    >{{
                        $t(`einvoice_inbound:payment.${invoice.payment}`, {
                            date: invoice.paid_on
                                ? formatDay(invoice.paid_on)
                                : '',
                        })
                    }}</Badge
                >
                <p
                    v-if="invoice.payment_note"
                    class="text-sm"
                    data-test="payment-note"
                >
                    <bdi>{{ invoice.payment_note }}</bdi>
                </p>
                <p v-if="invoice.reason" class="text-sm">
                    <bdi>{{ invoice.reason }}</bdi>
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button v-if="invoice.has_file" as-child variant="secondary"
                    ><a
                        :href="
                            IncomingInvoiceController.original.url(invoice.id)
                        "
                        >{{ $t('einvoice_inbound:original') }}</a
                    ></Button
                >
                <MarkPaid
                    v-if="canPay && invoice.payment === 'open'"
                    :ids="[invoice.id]"
                    :today="today"
                />
                <Button
                    v-if="canPay && invoice.paid_by_hand"
                    variant="ghost"
                    class="min-h-10"
                    :disabled="reopening.processing"
                    data-test="undo-paid"
                    @click="
                        reopening.post(
                            IncomingInvoiceController.undoPaid.url(invoice.id),
                            { preserveScroll: true },
                        )
                    "
                    >{{ $t('einvoice_inbound:pay.undo') }}</Button
                >
                <Button
                    v-if="
                        can &&
                        invoice.status !== 'rejected' &&
                        invoice.payment !== 'paid'
                    "
                    variant="ghost"
                    data-test="reject-incoming"
                    @click="rejecting = true"
                    >{{ $t('einvoice_inbound:reject') }}</Button
                >
            </div>
        </div>

        <InputError
            :message="(reopening.errors as Record<string, string>).payment"
        />
        <p v-if="invoice.sender" class="text-sm">
            {{ $t('einvoice_inbound:by_mail', { sender: invoice.sender }) }}
        </p>

        <section
            v-if="invoice.problems.length"
            class="space-y-1 rounded-lg border p-4 text-sm"
            role="status"
            data-test="incoming-problems"
        >
            <h2 class="font-medium">{{ $t('einvoice_inbound:problems') }}</h2>
            <p v-for="p in invoice.problems" :key="p">
                <Link
                    v-if="p === 'twin' && invoice.twin"
                    class="text-link underline-offset-4 hover:underline"
                    :href="IncomingInvoiceController.show.url(invoice.twin)"
                    >{{ $t('einvoice_inbound:problem.twin') }}</Link
                >
                <Link
                    v-else-if="p === 'twin_paid' && invoice.twin_paid"
                    class="text-link underline-offset-4 hover:underline"
                    data-test="twin-paid"
                    :href="
                        IncomingInvoiceController.show.url(invoice.twin_paid.id)
                    "
                    >{{
                        $t('einvoice_inbound:problem.twin_paid', {
                            number: invoice.twin_paid.number,
                        })
                    }}</Link
                >
                <template v-else>{{
                    $t(`einvoice_inbound:problem.${p}`)
                }}</template>
            </p>
        </section>

        <section
            v-if="invoice.same_costs.length"
            class="space-y-3 rounded-lg border p-4 text-sm"
            data-test="same-costs"
        >
            <h2 class="font-medium">
                {{ $t('einvoice_inbound:same_cost.title') }}
            </h2>
            <div
                v-for="e in invoice.same_costs"
                :key="e.id"
                class="flex flex-wrap items-center gap-x-4 gap-y-2"
            >
                <p class="min-w-0 grow basis-80">
                    <bdi>{{
                        $t(
                            e.same === null
                                ? 'einvoice_inbound:same_cost.ask'
                                : e.same
                                  ? 'einvoice_inbound:same_cost.is'
                                  : 'einvoice_inbound:same_cost.is_not',
                            {
                                day: formatDay(e.spent_on),
                                person: e.person,
                                description: e.description,
                                amount: formatMoney(e.amount_minor, e.currency),
                            },
                        )
                    }}</bdi>
                </p>
                <template v-if="e.same === null">
                    <Button
                        type="button"
                        variant="outline"
                        class="min-h-10"
                        data-test="same-cost-yes"
                        :disabled="comparing.processing"
                        @click="answer(e.id, true)"
                        >{{ $t('einvoice_inbound:same_cost.yes') }}</Button
                    >
                    <Button
                        type="button"
                        variant="outline"
                        class="min-h-10"
                        data-test="same-cost-no"
                        :disabled="comparing.processing"
                        @click="answer(e.id, false)"
                        >{{ $t('einvoice_inbound:same_cost.no') }}</Button
                    >
                </template>
                <Button
                    v-else
                    type="button"
                    variant="ghost"
                    class="min-h-10"
                    data-test="same-cost-undo"
                    :disabled="comparing.processing"
                    @click="answer(e.id, null)"
                    >{{ $t('einvoice_inbound:same_cost.undo') }}</Button
                >
            </div>
            <p class="text-muted-foreground">
                {{ $t('einvoice_inbound:same_cost.help') }}
            </p>
            <InputError :message="comparing.errors.expense_id" />
        </section>

        <div class="grid gap-4 text-sm md:grid-cols-3">
            <dl class="grid grid-cols-[auto_1fr] content-start gap-x-4 gap-y-1">
                <template v-for="[key, value] in facts" :key="key">
                    <dt class="text-muted-foreground">
                        {{ $t(`einvoice_inbound:field.${key}`) }}
                    </dt>
                    <dd>
                        <bdi>{{ value }}</bdi>
                    </dd>
                </template>
            </dl>
            <section
                v-for="{ role, title, party } in parties"
                :key="role"
                class="space-y-1"
            >
                <h2 class="font-medium">
                    {{ $t(`einvoice_inbound:${title}`) }}
                </h2>
                <p>
                    <bdi>{{ party.name }}</bdi>
                </p>
                <p>
                    <bdi>{{ party.address }}</bdi>
                </p>
                <p v-if="party.vat_id || party.tax_number">
                    {{ $t('einvoice_inbound:field.vat_id') }}:
                    <bdi>{{ party.vat_id || party.tax_number }}</bdi>
                </p>
                <p v-if="party.iban">
                    {{ $t('einvoice_inbound:field.iban') }}:
                    <bdi>{{ party.iban }}</bdi>
                </p>
                <p v-if="party.email">
                    <bdi>{{ party.email }}</bdi>
                </p>
            </section>
        </div>

        <section class="space-y-2">
            <h2 v-if="invoice.lines.length" class="font-medium">
                {{ $t('einvoice_inbound:lines') }}
            </h2>
            <div
                v-if="invoice.lines.length"
                class="relative overflow-x-auto rounded-lg border"
            >
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th
                                v-for="c in [
                                    'position',
                                    'description',
                                    'quantity',
                                    'price',
                                    'rate',
                                    'amount',
                                ]"
                                :key="c"
                                scope="col"
                                class="px-3 py-2 text-start font-medium"
                            >
                                {{ $t(`einvoice_inbound:field.${c}`) }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="(l, i) in invoice.lines"
                            :key="i"
                            class="border-t align-top"
                        >
                            <td class="px-3 py-2">
                                <bdi>{{ l.position }}</bdi>
                            </td>
                            <td class="px-3 py-2 whitespace-pre-line">
                                <bdi>{{ l.description }}</bdi>
                            </td>
                            <td
                                class="px-3 py-2 whitespace-nowrap tabular-nums"
                            >
                                <bdi
                                    >{{ formatDecimal(l.quantity) }}
                                    {{ l.unit }}</bdi
                                >
                            </td>
                            <td
                                class="px-3 py-2 whitespace-nowrap tabular-nums"
                            >
                                <bdi>{{ formatDecimal(l.unit_price, 2) }}</bdi>
                            </td>
                            <td
                                class="px-3 py-2 whitespace-nowrap tabular-nums"
                            >
                                <bdi v-if="l.rate">{{
                                    `${formatDecimal(l.rate)} %`
                                }}</bdi>
                            </td>
                            <td
                                class="px-3 py-2 whitespace-nowrap tabular-nums"
                            >
                                <bdi>{{ money(l.net_minor) }}</bdi>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <dl
                class="grid grid-cols-[auto_auto] justify-end gap-x-6 gap-y-1 text-sm"
            >
                <dt>{{ $t('einvoice_inbound:field.net') }}</dt>
                <dd class="text-end tabular-nums">
                    <bdi>{{ money(invoice.net_minor) }}</bdi>
                </dd>
                <template v-for="(x, i) in invoice.taxes" :key="i">
                    <dt>
                        {{ $t('einvoice_inbound:field.tax') }}
                        <bdi>{{
                            `${formatDecimal(x.rate || '0')} % (${money(x.net_minor)})`
                        }}</bdi>
                        <bdi
                            v-if="x.reason"
                            class="block max-w-prose text-muted-foreground"
                            >{{ x.reason }}</bdi
                        >
                    </dt>
                    <dd class="text-end tabular-nums">
                        <bdi>{{ money(x.tax_minor) }}</bdi>
                    </dd>
                </template>
                <template
                    v-if="invoice.taxes.length === 0 && invoice.tax_minor"
                >
                    <dt>{{ $t('einvoice_inbound:field.tax') }}</dt>
                    <dd class="text-end tabular-nums">
                        <bdi>{{ money(invoice.tax_minor) }}</bdi>
                    </dd>
                </template>
                <dt class="font-medium">
                    {{ $t('einvoice_inbound:field.gross') }}
                </dt>
                <dd class="text-end font-medium tabular-nums">
                    <bdi>{{ money(invoice.gross_minor) }}</bdi>
                </dd>
                <template v-if="invoice.paid_minor">
                    <dt>{{ $t('einvoice_inbound:field.paid') }}</dt>
                    <dd class="text-end tabular-nums">
                        <bdi>{{ money(invoice.paid_minor) }}</bdi>
                    </dd>
                </template>
                <dt>{{ $t('einvoice_inbound:field.due') }}</dt>
                <dd class="text-end tabular-nums">
                    <bdi>{{ money(invoice.due_minor) }}</bdi>
                </dd>
            </dl>
        </section>

        <section
            v-if="invoice.terms || invoice.notes.length"
            class="space-y-1 text-sm"
        >
            <h2 class="font-medium">{{ $t('einvoice_inbound:notes') }}</h2>
            <p
                v-for="(note, i) in [invoice.terms, ...invoice.notes].filter(
                    (n) => n !== '',
                )"
                :key="i"
                class="whitespace-pre-line"
            >
                <bdi>{{ note }}</bdi>
            </p>
        </section>

        <form
            v-if="can"
            class="space-y-4 rounded-lg border p-4"
            @submit.prevent="assign"
        >
            <h2 class="font-medium">
                {{ $t('einvoice_inbound:allocations') }}
            </h2>
            <p v-if="proposed" class="text-sm" role="status">
                {{ $t('einvoice_inbound:proposed') }}
            </p>
            <p class="text-sm text-muted-foreground">
                {{
                    $t('einvoice_inbound:allocations_help', {
                        amount: money(invoice.cost_minor),
                    })
                }}
            </p>
            <SelectField
                v-model="form.supplier_company_id"
                class="max-w-md"
                name="supplier_company_id"
                :label="$t('einvoice_inbound:field.company')"
                :errors="errors"
                :options="[
                    { value: '', text: $t('einvoice_inbound:no_company') },
                    ...suppliers,
                ]"
            />
            <div
                v-for="(s, i) in form.allocations"
                :key="i"
                class="grid items-end gap-4 sm:grid-cols-[2fr_1fr_1fr_auto]"
            >
                <SelectField
                    v-model="s.work_package_id"
                    :name="`allocations.${i}.work_package_id`"
                    :label="$t('einvoice_inbound:field.package')"
                    :errors="{}"
                    :options="choices"
                />
                <SelectField
                    v-model="s.cost_category"
                    :name="`allocations.${i}.cost_category`"
                    :label="$t('einvoice_inbound:field.category')"
                    :errors="{}"
                    :options="
                        categories.map((c) => ({
                            value: c,
                            text: $t(`einvoice_inbound:category.${c}`),
                        }))
                    "
                />
                <TextField
                    v-model="s.amount"
                    :name="`allocations.${i}.amount`"
                    decimal
                    :label="$t('einvoice_inbound:field.amount')"
                    :errors="{}"
                />
                <Button
                    type="button"
                    variant="ghost"
                    @click="form.allocations.splice(i, 1)"
                    >{{ $t('einvoice_inbound:remove_share') }}</Button
                >
            </div>
            <InputError :message="shareError" />
            <InputError :message="errors.invoice" />
            <div class="flex flex-wrap gap-2">
                <Button type="button" variant="secondary" @click="add">{{
                    $t('einvoice_inbound:add_share')
                }}</Button>
                <Button
                    type="submit"
                    :disabled="form.processing"
                    data-test="assign-incoming"
                    >{{ $t('einvoice_inbound:assign') }}</Button
                >
            </div>
        </form>
        <section
            v-else-if="invoice.allocations.length"
            class="space-y-1 text-sm"
        >
            <h2 class="font-medium">
                {{ $t('einvoice_inbound:allocations') }}
            </h2>
            <p v-for="(s, i) in invoice.allocations" :key="i">
                <bdi>{{ s.project }}</bdi>, <bdi>{{ s.package }}</bdi>,
                {{ $t(`einvoice_inbound:category.${s.cost_category}`) }}:
                <bdi>{{ money(s.amount_minor) }}</bdi>
            </p>
        </section>

        <p class="text-sm break-all text-muted-foreground">
            {{
                $t(
                    invoice.syntax === 'manual'
                        ? 'einvoice_inbound:received_by_hand'
                        : 'einvoice_inbound:received',
                    {
                        date: formatDateTime(invoice.received_at),
                        name: invoice.received_by,
                    },
                )
            }}
            <template v-if="invoice.sha256">{{
                $t('einvoice_inbound:hash', { hash: invoice.sha256 })
            }}</template>
        </p>
    </div>

    <FormDialog
        v-model:open="rejecting"
        :title="$t('einvoice_inbound:reject')"
        :description="$t('einvoice_inbound:reject_description')"
        :save="$t('einvoice_inbound:reject')"
        :processing="rejection.processing"
        @submit="
            rejection.post(IncomingInvoiceController.reject.url(invoice.id))
        "
    >
        <TextField
            v-model="rejection.reason"
            class="sm:col-span-2"
            name="reason"
            :maxlength="500"
            :label="$t('einvoice_inbound:field.reason')"
            :errors="rejection.errors"
            required
        />
    </FormDialog>
</template>
