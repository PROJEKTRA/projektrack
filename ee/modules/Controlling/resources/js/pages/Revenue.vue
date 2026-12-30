<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import RevenueTabs from '../components/RevenueTabs.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import RevenueController from '@/actions/Modules/Controlling/Http/RevenueController';
import InvoiceController from '@/actions/Modules/Invoices/Http/InvoiceController';
import Heading from '@/components/Heading.vue';
import ScrollCue from '@/components/ScrollCue.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay, formatMoney, formatMonth } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatDecimal } from '@/lib/decimal';
import { formatHours } from '@/lib/hours';

/** S-1920: what was invoiced, what can be, and what is open. */
type Work = {
    open_minor: number;
    open_minutes: number;
    draft_minutes: number;
    without_rate_minutes: number;
    agreed_minutes: number;
    submitted_minor: number;
    submitted_minutes: number;
    submitted_without_rate_minutes: number;
    submitted_agreed_minutes: number;
};
type Cell = Work & {
    currency: string;
    invoiced_minor: number;
    expenses_minor: number;
};
type By = 'customer' | 'project' | 'month';

const props = defineProps<{
    revenue: {
        from: string;
        to: string;
        by: By;
        whole: boolean;
        earlier_minutes: number;
        rows: (Cell & { id: string | null; name: string | null })[];
        sums: Cell[];
        total: {
            currency: string;
            invoiced_minor: number | null;
            expenses_minor: number | null;
            open_minor: number | null;
            submitted_minor: number | null;
            converted: boolean;
            missing: string[];
            rates: { currency: string; rate: string; date: string | null }[];
        };
        packages?: (Work & { id: string; name: string; currency: string })[];
    };
    only: {
        customer: { id: string; name: string } | null;
        project: { id: string; name: string } | null;
    };
    canInvoice: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('controlling:revenue.title'),
                href: RevenueController.index(),
            },
        ],
    }),
});

const page = usePage();
const errors = computed(
    () => page.props.errors as Record<string, string | undefined>,
);
const from = ref(props.revenue.from);
const to = ref(props.revenue.to);
const by = ref<string>(props.revenue.by);

type Query = Record<string, string | undefined>;

const query = computed<Query>(() => ({
    from: props.revenue.from,
    to: props.revenue.to,
    by: props.revenue.by,
    customer_id: props.only.customer?.id,
    project_id: props.only.project?.id,
}));
const link = (change: Query) =>
    RevenueController.index.url({ query: { ...query.value, ...change } });

/** A customer leads to its projects, a project to its hours. */
function deeper(id: string | null): string | null {
    if (id === null || props.only.project) {
        return null;
    }

    return {
        customer: link({ by: 'project', customer_id: id }),
        project: link({ project_id: id }),
        month: link({ by: 'customer', from: id, to: id }),
    }[props.revenue.by];
}

const several = computed(
    () => props.revenue.sums.length > 1 || props.revenue.total.converted,
);

/** What stands under the value of the approved hours, each only where there is something to say. */
const openNotes = (w: Work) =>
    [
        { key: 'hours', minutes: w.open_minutes },
        { key: 'draft', minutes: w.draft_minutes },
        { key: 'without_rate', minutes: w.without_rate_minutes },
        { key: 'agreed', minutes: w.agreed_minutes },
    ].filter((n) => n.minutes !== 0);
const submittedNotes = (w: Work) =>
    [
        { key: 'hours', minutes: w.submitted_minutes },
        { key: 'without_rate', minutes: w.submitted_without_rate_minutes },
        { key: 'agreed', minutes: w.submitted_agreed_minutes },
    ].filter((n) => n.minutes !== 0);

const lines = computed(() => [
    ...props.revenue.rows.map((r) => ({
        ...r,
        key: `${r.id}-${r.currency}`,
        title:
            props.revenue.by === 'month'
                ? formatMonth(r.id ?? props.revenue.from)
                : (r.name ?? t('controlling:revenue.no_project')),
        href: deeper(r.id),
        sum: false,
    })),
    ...props.revenue.sums.map((s) => ({
        ...s,
        key: `sum-${s.currency}`,
        title: t('controlling:revenue.sum', { currency: s.currency }),
        href: null,
        sum: true,
    })),
]);
const money = (minor: number | null) =>
    minor === null ? '-' : formatMoney(minor, props.revenue.total.currency);
</script>

<template>
    <Head :title="$t('controlling:revenue.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('controlling:revenue.title')"
            :description="$t('controlling:revenue.description')"
            about="revenue"
        />
        <RevenueTabs current="revenue" />
        <form
            class="flex flex-wrap items-end gap-3"
            @submit.prevent="router.get(link({ from, to, by }))"
        >
            <TextField
                v-model="from"
                name="from"
                type="month"
                :label="$t('controlling:revenue.from')"
                :errors="errors"
                required
            />
            <TextField
                v-model="to"
                name="to"
                type="month"
                :label="$t('controlling:revenue.to')"
                :errors="errors"
                required
            />
            <SelectField
                v-model="by"
                name="by"
                :label="$t('controlling:revenue.by')"
                :errors="errors"
                :options="
                    ['customer', 'project', 'month'].map((value) => ({
                        value,
                        text: $t(`controlling:revenue.by.${value}`),
                    }))
                "
            />
            <Button type="submit" variant="secondary">{{
                $t('controlling:revenue.show')
            }}</Button>
            <Button v-if="canInvoice" as-child
                ><Link
                    :href="InvoiceController.index({ query: { new: 1 } })"
                    data-test="write"
                    >{{ $t('controlling:revenue.write') }}</Link
                ></Button
            >
        </form>
        <p
            v-if="only.customer || only.project"
            class="flex flex-wrap items-center gap-3 text-sm"
            data-test="only"
        >
            <bdi>{{
                $t('controlling:revenue.only', {
                    name: (only.project ?? only.customer)?.name ?? '',
                })
            }}</bdi>
            <Link
                class="underline underline-offset-4"
                :href="
                    link({
                        by: 'customer',
                        customer_id: undefined,
                        project_id: undefined,
                    })
                "
                >{{ $t('controlling:revenue.everything') }}</Link
            >
        </p>
        <p
            v-if="revenue.total.missing.length"
            class="rounded-input border border-warning px-3 py-2 text-sm text-warning"
            role="status"
            data-test="missing"
        >
            {{
                $t('controlling:revenue.missing', {
                    currencies: revenue.total.missing.join(', '),
                })
            }}
        </p>
        <p
            v-if="revenue.sums.length === 0"
            class="text-muted-foreground"
            data-test="empty"
        >
            {{ $t('controlling:revenue.empty') }}
        </p>
        <ScrollCue v-else>
            <table class="w-full text-sm" data-test="revenue">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t(`controlling:revenue.row.${revenue.by}`) }}
                        </th>
                        <th
                            v-for="c in ['invoiced', 'open', 'submitted']"
                            :key="c"
                            scope="col"
                            class="px-4 py-2 text-end font-medium"
                        >
                            {{ $t(`controlling:revenue.${c}`) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="r in lines"
                        :key="r.key"
                        class="border-t align-top"
                        :class="r.sum && 'bg-muted/50 font-medium'"
                        :data-test="r.sum ? 'sum' : 'row'"
                    >
                        <th
                            scope="row"
                            class="px-4 py-2 text-start"
                            :class="r.sum ? 'font-medium' : 'font-normal'"
                        >
                            <Link
                                v-if="r.href"
                                :href="r.href"
                                class="underline underline-offset-4"
                                ><bdi>{{ r.title }}</bdi></Link
                            >
                            <bdi v-else>{{ r.title }}</bdi>
                        </th>
                        <td class="px-4 py-2 text-end tabular-nums">
                            <bdi>{{
                                formatMoney(r.invoiced_minor, r.currency)
                            }}</bdi>
                            <span
                                v-if="r.expenses_minor"
                                class="block text-xs font-normal text-muted-foreground"
                                >{{
                                    $t('controlling:revenue.expenses', {
                                        amount: formatMoney(
                                            r.expenses_minor,
                                            r.currency,
                                        ),
                                    })
                                }}</span
                            >
                        </td>
                        <td class="px-4 py-2 text-end tabular-nums">
                            <bdi>{{
                                formatMoney(r.open_minor, r.currency)
                            }}</bdi>
                            <span
                                v-for="n in openNotes(r)"
                                :key="n.key"
                                class="block text-xs font-normal text-muted-foreground"
                                >{{
                                    $t(`controlling:revenue.${n.key}`, {
                                        hours: formatHours(n.minutes),
                                    })
                                }}</span
                            >
                        </td>
                        <td class="px-4 py-2 text-end tabular-nums">
                            <bdi>{{
                                formatMoney(r.submitted_minor, r.currency)
                            }}</bdi>
                            <span
                                v-for="n in submittedNotes(r)"
                                :key="n.key"
                                class="block text-xs font-normal text-muted-foreground"
                                >{{
                                    $t(`controlling:revenue.${n.key}`, {
                                        hours: formatHours(n.minutes),
                                    })
                                }}</span
                            >
                        </td>
                    </tr>
                    <tr
                        v-if="several"
                        class="border-t bg-muted/50 font-medium"
                        data-test="total"
                    >
                        <th scope="row" class="px-4 py-2 text-start">
                            <bdi>{{
                                $t('controlling:revenue.total', {
                                    currency: revenue.total.currency,
                                })
                            }}</bdi>
                        </th>
                        <td
                            v-for="c in [
                                'invoiced_minor',
                                'open_minor',
                                'submitted_minor',
                            ] as const"
                            :key="c"
                            class="px-4 py-2 text-end tabular-nums"
                        >
                            <bdi>{{ money(revenue.total[c]) }}</bdi>
                            <span
                                v-if="
                                    c === 'invoiced_minor' &&
                                    revenue.total.expenses_minor
                                "
                                class="block text-xs font-normal text-muted-foreground"
                                >{{
                                    $t('controlling:revenue.expenses', {
                                        amount: money(
                                            revenue.total.expenses_minor,
                                        ),
                                    })
                                }}</span
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </ScrollCue>
        <p v-if="several" class="text-sm text-muted-foreground">
            {{ $t('controlling:revenue.converted') }}
            <bdi
                v-for="r in revenue.total.rates"
                :key="r.currency"
                class="block"
                data-test="rate"
                >{{
                    $t(`controlling:revenue.rate${r.date ? '' : '_fixed'}`, {
                        from: r.currency,
                        rate: formatDecimal(r.rate, 2),
                        to: revenue.total.currency,
                        date: r.date ? formatDay(r.date) : '',
                    })
                }}</bdi
            >
        </p>
        <p v-if="revenue.earlier_minutes" class="text-sm" data-test="earlier">
            {{
                $t('controlling:revenue.earlier', {
                    hours: formatHours(revenue.earlier_minutes),
                })
            }}
        </p>
        <p v-if="!revenue.whole" class="text-sm" data-test="partial">
            {{ $t('controlling:revenue.partial') }}
        </p>
        <section
            v-if="revenue.packages?.length && only.project"
            class="space-y-2"
            data-test="packages"
        >
            <h2 class="font-medium">{{ $t('controlling:revenue.behind') }}</h2>
            <ScrollCue>
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th
                                scope="col"
                                class="px-4 py-2 text-start font-medium"
                            >
                                {{ $t('controlling:revenue.package') }}
                            </th>
                            <th
                                v-for="c in ['open', 'submitted']"
                                :key="c"
                                scope="col"
                                class="px-4 py-2 text-end font-medium"
                            >
                                {{ $t(`controlling:revenue.${c}`) }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="p in revenue.packages"
                            :key="p.id"
                            class="border-t align-top"
                        >
                            <th
                                scope="row"
                                class="px-4 py-2 text-start font-normal"
                            >
                                <bdi>{{ p.name }}</bdi>
                            </th>
                            <td class="px-4 py-2 text-end tabular-nums">
                                <bdi>{{
                                    formatMoney(p.open_minor, p.currency)
                                }}</bdi>
                                <span
                                    v-for="n in openNotes(p)"
                                    :key="n.key"
                                    class="block text-xs text-muted-foreground"
                                    >{{
                                        $t(`controlling:revenue.${n.key}`, {
                                            hours: formatHours(n.minutes),
                                        })
                                    }}</span
                                >
                            </td>
                            <td class="px-4 py-2 text-end tabular-nums">
                                <bdi>{{
                                    formatMoney(p.submitted_minor, p.currency)
                                }}</bdi>
                                <span
                                    v-for="n in submittedNotes(p)"
                                    :key="n.key"
                                    class="block text-xs text-muted-foreground"
                                    >{{
                                        $t(`controlling:revenue.${n.key}`, {
                                            hours: formatHours(n.minutes),
                                        })
                                    }}</span
                                >
                            </td>
                        </tr>
                    </tbody>
                </table>
            </ScrollCue>
        </section>
        <p class="max-w-3xl text-sm text-muted-foreground">
            {{ $t('controlling:revenue.how') }}
        </p>
    </div>
</template>
