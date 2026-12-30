<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import RevenueTabs from '../components/RevenueTabs.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import RevenueForecastController from '@/actions/Modules/Controlling/Http/RevenueForecastController';
import RecurringInvoiceController from '@/actions/Modules/Invoices/Http/RecurringInvoiceController';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import ApprovalController from '@/actions/Modules/Timesheets/Http/ApprovalController';
import Heading from '@/components/Heading.vue';
import ScrollCue from '@/components/ScrollCue.vue';
import { formatMoney, formatMonth } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';

/** S-2032: what will probably be invoiced in the next months, each part by itself. */
type Parts = {
    currency: string;
    approved_minor: number;
    repeated_minor: number;
    planned_minor: number;
    agreed_minor: number;
    late_minor: number;
    sum_minor: number;
};
type Money = { currency: string; count?: number; minor: number };

const props = defineProps<{
    forecast: {
        months: string[];
        rows: (Parts & { month: string })[];
        sums: Parts[];
        total: {
            currency: string;
            minor: number | null;
            months: { month: string; minor: number | null }[];
            converted: boolean;
            missing: string[];
        };
        beside: {
            without_rate_minutes: number;
            without_days_minutes: number;
            agreed: Money[];
            agreed_hidden: boolean;
        };
        quotes: { open: Money[]; accepted: Money[] } | null;
    };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('controlling:forecast.title'),
                href: RevenueForecastController.index(),
            },
        ],
    }),
});

const PARTS = ['approved', 'repeated', 'planned', 'agreed'] as const;
const sources = computed(() => [
    { key: 'approved', href: ApprovalController.index() },
    { key: 'repeated', href: RecurringInvoiceController.index() },
    { key: 'planned', href: ProjectController.index() },
    { key: 'agreed', href: ProjectController.index() },
]);

const lines = computed(() => [
    ...props.forecast.rows.map((r) => ({
        ...r,
        key: `${r.month}-${r.currency}`,
        title: formatMonth(r.month),
        sum: false,
    })),
    ...props.forecast.sums.map((s) => ({
        ...s,
        key: `sum-${s.currency}`,
        title: t('controlling:revenue.sum', { currency: s.currency }),
        sum: true,
    })),
]);

const several = computed(
    () => props.forecast.sums.length > 1 || props.forecast.total.converted,
);
const inTotal = (minor: number | null) =>
    minor === null ? '-' : formatMoney(minor, props.forecast.total.currency);

/** What is in no amount, and what to do about it. */
const beside = computed<string[]>(() => {
    const b = props.forecast.beside;

    return [
        ...(b.without_rate_minutes
            ? [
                  t('controlling:forecast.without_rate', {
                      hours: formatHours(b.without_rate_minutes),
                  }),
              ]
            : []),
        ...(b.without_days_minutes
            ? [
                  t('controlling:forecast.without_days', {
                      hours: formatHours(b.without_days_minutes),
                  }),
              ]
            : []),
        ...b.agreed.map((a) =>
            t('controlling:forecast.agreed_beside', {
                amount: formatMoney(a.minor, a.currency),
            }),
        ),
        ...(b.agreed_hidden ? [t('controlling:forecast.agreed_hidden')] : []),
    ];
});

const quotes = computed(() =>
    (['open', 'accepted'] as const).flatMap((state) =>
        (props.forecast.quotes?.[state] ?? []).map((q) => ({
            ...q,
            state,
            key: `${state}-${q.currency}`,
        })),
    ),
);
</script>

<template>
    <Head :title="$t('controlling:forecast.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('controlling:forecast.title')"
            :description="$t('controlling:forecast.description')"
            about="revenue"
        />
        <RevenueTabs current="forecast" />
        <p
            v-if="forecast.total.missing.length"
            class="rounded-input border border-warning px-3 py-2 text-sm text-warning"
            role="status"
            data-test="missing"
        >
            {{
                $t('controlling:revenue.missing', {
                    currencies: forecast.total.missing.join(', '),
                })
            }}
        </p>
        <div
            v-if="forecast.sums.length === 0"
            class="space-y-2 text-sm"
            data-test="empty"
        >
            <p class="text-muted-foreground">
                {{ $t('controlling:forecast.empty') }}
            </p>
            <ul class="list-disc space-y-1 ps-5">
                <li v-for="s in sources" :key="s.key">
                    <Link :href="s.href" class="underline underline-offset-4">{{
                        $t(`controlling:forecast.source.${s.key}`)
                    }}</Link>
                </li>
            </ul>
        </div>
        <ScrollCue v-else>
            <table class="w-full text-sm" data-test="forecast">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t('controlling:revenue.row.month') }}
                        </th>
                        <th
                            v-for="c in [...PARTS, 'sum']"
                            :key="c"
                            scope="col"
                            class="px-4 py-2 text-end font-medium"
                            :class="c === 'sum' && 'sticky end-0 z-10 bg-muted'"
                        >
                            {{ $t(`controlling:forecast.${c}`) }}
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
                            <bdi>{{ r.title }}</bdi>
                        </th>
                        <td
                            v-for="c in PARTS"
                            :key="c"
                            class="px-4 py-2 text-end tabular-nums"
                        >
                            <bdi>{{
                                formatMoney(r[`${c}_minor`], r.currency)
                            }}</bdi>
                        </td>
                        <td
                            class="sticky end-0 z-10 px-4 py-2 text-end font-medium tabular-nums"
                            :class="r.sum ? 'bg-muted' : 'bg-background'"
                        >
                            <bdi>{{
                                formatMoney(r.sum_minor, r.currency)
                            }}</bdi>
                            <span
                                v-if="r.late_minor"
                                class="block text-xs font-normal text-warning"
                                data-test="late"
                                >{{
                                    $t('controlling:forecast.late', {
                                        amount: formatMoney(
                                            r.late_minor,
                                            r.currency,
                                        ),
                                    })
                                }}</span
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </ScrollCue>
        <section v-if="several" class="space-y-2" data-test="total">
            <h2 class="font-medium">
                <bdi>{{
                    $t('controlling:revenue.total', {
                        currency: forecast.total.currency,
                    })
                }}</bdi>
            </h2>
            <dl class="max-w-sm space-y-1 text-sm">
                <div
                    v-for="m in forecast.total.months"
                    :key="m.month"
                    class="flex justify-between gap-3"
                >
                    <dt>
                        <bdi>{{ formatMonth(m.month) }}</bdi>
                    </dt>
                    <dd class="tabular-nums">
                        <bdi>{{ inTotal(m.minor) }}</bdi>
                    </dd>
                </div>
                <div
                    class="flex justify-between gap-3 border-t pt-1 font-medium"
                >
                    <dt>{{ $t('controlling:forecast.sum') }}</dt>
                    <dd class="tabular-nums">
                        <bdi>{{ inTotal(forecast.total.minor) }}</bdi>
                    </dd>
                </div>
            </dl>
        </section>
        <section
            v-if="beside.length || quotes.length"
            class="space-y-2 text-sm"
            data-test="beside"
        >
            <h2 class="text-base font-medium">
                {{ $t('controlling:forecast.beside') }}
            </h2>
            <ul class="list-disc space-y-1 ps-5">
                <li v-for="text in beside" :key="text">{{ text }}</li>
                <li v-for="q in quotes" :key="q.key">
                    {{ $t(`controlling:forecast.quotes_${q.state}`) }}
                    (<bdi>{{ q.count }}</bdi
                    >): <bdi>{{ formatMoney(q.minor, q.currency) }}</bdi>
                </li>
            </ul>
        </section>
        <p class="max-w-3xl text-sm text-muted-foreground">
            {{ $t('controlling:forecast.how') }}
        </p>
    </div>
</template>
