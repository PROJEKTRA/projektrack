<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import RateTabs from '../components/RateTabs.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import RateController from '@/actions/Modules/Rates/Http/RateController';
import CurrencyField from '@/components/CurrencyField.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import ScrollCue from '@/components/ScrollCue.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay, formatMoney } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatDecimal } from '@/lib/decimal';
import { formatHours } from '@/lib/hours';

type Open = {
    id: string;
    date: string;
    user: string;
    project: string;
    currency: string;
    minutes: number;
    status: string;
    rate: string | null;
    rate_currency: string | null;
    reason: string | null;
};

const props = defineProps<{
    from: string;
    to: string;
    can: boolean;
    rows: {
        id: string;
        number: string;
        name: string;
        currency: string;
        minutes: number;
        sales_minor: number;
        cost_minor: number;
        margin_minor: number | null;
        without_sales: number;
        without_cost: number;
    }[];
    entries?: {
        id: string;
        date: string;
        user: string;
        project: string;
        currency: string;
        minutes: number;
        sales_minor: number | null;
        cost_minor: number | null;
        margin_minor: number | null;
        source?: string | null;
    }[];
    canOverride?: boolean;
    open?: Open[];
}>();

// A missing value is said once in a banner; a cell shows only a dash.
const money = (minor: number | null, currency: string): string =>
    minor === null ? '-' : formatMoney(minor, currency);
const anyMissing = computed(
    () =>
        props.rows.some((r) => r.margin_minor === null) ||
        (props.entries ?? []).some(
            (e) =>
                e.sales_minor === null ||
                e.cost_minor === null ||
                e.margin_minor === null,
        ),
);

const rating = ref<Open | null>(null);
const rateOpen = ref(false);
const rateForm = useForm({ rate: '', currency: '', reason: '' });
const rateErrors = computed(
    () => rateForm.errors as Record<string, string | undefined>,
);

/** The rate of one entry before its approval (BL-038). */
function editRate(entry: Open): void {
    rating.value = entry;
    rateForm.clearErrors();
    rateForm.rate = entry.rate ?? '';
    rateForm.currency = entry.rate_currency ?? entry.currency;
    rateForm.reason = entry.reason ?? '';
    rateOpen.value = true;
}

function saveRate(): void {
    if (rating.value) {
        rateForm.post(RateController.entryRate.url(rating.value.id), {
            preserveScroll: true,
            onSuccess: () => (rateOpen.value = false),
        });
    }
}

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('rates:margin.title'), href: RateController.margin() },
        ],
    }),
});

const from = ref(props.from);
const to = ref(props.to);
</script>

<template>
    <Head :title="$t('rates:margin.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('rates:margin.title')"
            :description="$t('rates:margin.description')"
            about="margin"
        />
        <RateTabs current="margin" />
        <form
            class="flex flex-wrap items-end gap-3"
            @submit.prevent="
                router.get(RateController.margin.url(), { from, to })
            "
        >
            <TextField
                v-model="from"
                name="from"
                type="date"
                :label="$t('rates:field.valid_from')"
                :errors="{}"
                required
            />
            <TextField
                v-model="to"
                name="to"
                type="date"
                :label="$t('rates:field.valid_to')"
                :errors="{}"
                required
            />
            <Button type="submit" variant="secondary">{{
                $t('rates:margin.show')
            }}</Button>
            <Button
                v-if="
                    can && rows.some((r) => r.without_sales || r.without_cost)
                "
                type="button"
                variant="secondary"
                @click="
                    router.post(RateController.valueMissing.url(), { from, to })
                "
                >{{ $t('rates:margin.value') }}</Button
            >
        </form>
        <p
            v-if="anyMissing"
            class="rounded-input border border-warning px-3 py-2 text-sm text-warning"
            role="status"
            data-test="missing-value"
        >
            {{ $t('rates:margin.missing') }}
        </p>
        <p v-if="rows.length === 0" class="text-muted-foreground">
            {{ $t('rates:margin.empty') }}
        </p>
        <ScrollCue v-else>
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t('rates:scope.project') }}
                        </th>
                        <th
                            v-for="c in ['hours', 'sales', 'cost', 'margin']"
                            :key="c"
                            scope="col"
                            class="px-4 py-2 text-end font-medium"
                            :class="
                                c === 'margin' && 'sticky end-0 z-10 bg-muted'
                            "
                        >
                            {{ $t(`rates:margin.${c}`) }}
                        </th>
                        <th
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t('rates:margin.open') }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in rows" :key="r.id" class="border-t">
                        <td class="px-4 py-2">
                            <bdi>{{ r.number }}</bdi> <bdi>{{ r.name }}</bdi>
                        </td>
                        <td class="px-4 py-2 text-end tabular-nums">
                            {{ formatHours(r.minutes) }}
                        </td>
                        <td class="px-4 py-2 text-end tabular-nums">
                            <bdi>{{
                                formatMoney(r.sales_minor, r.currency)
                            }}</bdi>
                        </td>
                        <td class="px-4 py-2 text-end tabular-nums">
                            <bdi>{{
                                formatMoney(r.cost_minor, r.currency)
                            }}</bdi>
                        </td>
                        <td
                            class="sticky end-0 z-10 bg-background px-4 py-2 text-end font-medium tabular-nums"
                            :class="
                                r.margin_minor !== null && r.margin_minor < 0
                                    ? 'text-destructive'
                                    : ''
                            "
                        >
                            <bdi>{{ money(r.margin_minor, r.currency) }}</bdi>
                            <span
                                v-if="r.margin_minor === null"
                                class="sr-only"
                                >{{ $t('rates:margin.unknown') }}</span
                            >
                        </td>
                        <td class="px-4 py-2">
                            {{
                                r.without_sales || r.without_cost
                                    ? $t('rates:margin.without', {
                                          sales: r.without_sales,
                                          cost: r.without_cost,
                                      })
                                    : ''
                            }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </ScrollCue>
        <section v-if="entries?.length" class="space-y-2" data-test="entries">
            <h2 class="font-medium">{{ $t('rates:margin.entries') }}</h2>
            <ScrollCue>
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th
                                v-for="c in [
                                    'date',
                                    'person',
                                    'project',
                                    'source',
                                ]"
                                :key="c"
                                scope="col"
                                class="px-4 py-2 text-start font-medium"
                            >
                                {{ $t(`rates:margin.${c}`) }}
                            </th>
                            <th
                                v-for="c in [
                                    'hours',
                                    'sales',
                                    'cost',
                                    'margin',
                                ]"
                                :key="c"
                                scope="col"
                                class="px-4 py-2 text-end font-medium"
                                :class="
                                    c === 'margin' &&
                                    'sticky end-0 z-10 bg-muted'
                                "
                            >
                                {{ $t(`rates:margin.${c}`) }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="e in entries" :key="e.id" class="border-t">
                            <td class="px-4 py-2">
                                <bdi>{{ formatDay(e.date) }}</bdi>
                            </td>
                            <td class="px-4 py-2">
                                <bdi>{{ e.user }}</bdi>
                            </td>
                            <td class="px-4 py-2">
                                <bdi>{{ e.project }}</bdi>
                            </td>
                            <td class="px-4 py-2" data-test="source">
                                {{
                                    e.source
                                        ? $t(`rates:scope.${e.source}`)
                                        : ''
                                }}
                            </td>
                            <td class="px-4 py-2 text-end tabular-nums">
                                {{ formatHours(e.minutes) }}
                            </td>
                            <td class="px-4 py-2 text-end tabular-nums">
                                <bdi>{{
                                    money(e.sales_minor, e.currency)
                                }}</bdi>
                            </td>
                            <td class="px-4 py-2 text-end tabular-nums">
                                <bdi>{{ money(e.cost_minor, e.currency) }}</bdi>
                            </td>
                            <td
                                class="sticky end-0 z-10 bg-background px-4 py-2 text-end font-medium tabular-nums"
                                :class="
                                    e.margin_minor !== null &&
                                    e.margin_minor < 0
                                        ? 'text-destructive'
                                        : ''
                                "
                            >
                                <bdi>{{
                                    money(e.margin_minor, e.currency)
                                }}</bdi>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </ScrollCue>
        </section>
        <section v-if="canOverride" class="space-y-2" data-test="open">
            <h2 class="font-medium">{{ $t('rates:open.title') }}</h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('rates:open.description') }}
            </p>
            <p v-if="!open?.length" class="text-sm text-muted-foreground">
                {{ $t('rates:open.empty') }}
            </p>
            <ScrollCue v-else>
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th
                                v-for="c in [
                                    'margin.date',
                                    'margin.person',
                                    'margin.project',
                                    'margin.hours',
                                    'open.rate',
                                ]"
                                :key="c"
                                scope="col"
                                class="px-4 py-2 text-start font-medium"
                            >
                                {{ $t(`rates:${c}`) }}
                            </th>
                            <th scope="col">
                                <span class="sr-only">{{
                                    $t('rates:open.set')
                                }}</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="o in open" :key="o.id" class="border-t">
                            <td class="px-4 py-2">
                                <bdi>{{ formatDay(o.date) }}</bdi>
                                <span
                                    class="block text-xs text-muted-foreground"
                                    >{{ $t(`rates:status.${o.status}`) }}</span
                                >
                            </td>
                            <td class="px-4 py-2">
                                <bdi>{{ o.user }}</bdi>
                            </td>
                            <td class="px-4 py-2">
                                <bdi>{{ o.project }}</bdi>
                            </td>
                            <td class="px-4 py-2 tabular-nums">
                                {{ formatHours(o.minutes) }}
                            </td>
                            <td class="px-4 py-2" :data-test="`rate-${o.id}`">
                                <bdi v-if="o.rate" class="tabular-nums">{{
                                    `${formatDecimal(o.rate, 2)} ${o.rate_currency}`
                                }}</bdi>
                                <span v-else class="text-muted-foreground">{{
                                    $t('rates:open.none')
                                }}</span>
                            </td>
                            <td class="px-4 py-2 text-end">
                                <Button
                                    size="sm"
                                    variant="secondary"
                                    :data-test="`set-rate-${o.id}`"
                                    @click="editRate(o)"
                                    >{{ $t('rates:open.set') }}</Button
                                >
                            </td>
                        </tr>
                    </tbody>
                </table>
            </ScrollCue>
        </section>
    </div>
    <FormDialog
        v-model:open="rateOpen"
        :title="$t('rates:open.set_title')"
        :description="$t('rates:open.description')"
        :save="$t('rates:save')"
        :processing="rateForm.processing"
        @submit="saveRate"
    >
        <TextField
            v-model="rateForm.rate"
            name="rate"
            inputmode="decimal"
            :label="$t('rates:field.rate')"
            :errors="rateErrors"
            required
        />
        <CurrencyField
            v-model="rateForm.currency"
            name="currency"
            :label="$t('rates:field.currency')"
            :errors="rateErrors"
        />
        <TextField
            v-model="rateForm.reason"
            name="reason"
            :label="$t('rates:open.reason')"
            :errors="rateErrors"
            :maxlength="500"
            required
        />
    </FormDialog>
</template>
