<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { formatMoney, formatNumber } from '@/i18n/formats';
import LinesEditor from './LinesEditor.vue';
import type { Line } from './LinesEditor.vue';
import { useLiveTotals } from './liveTotals';

/** The lines of a draft with what they add up to while they are typed (S-1800). */
const props = defineProps<{
    url: string;
    /** All that the editor holds, as it would be saved. */
    body: object;
    currency: string;
    errors: Record<string, string | undefined>;
    catalog?: InstanceType<typeof LinesEditor>['$props']['catalog'];
}>();
const lines = defineModel<Line[]>({ required: true });
const { totals, stale } = useLiveTotals(props.url, () => props.body);
const money = (minor: number) => formatMoney(minor, props.currency);
</script>

<template>
    <LinesEditor
        v-model="lines"
        :errors="errors"
        :catalog="catalog"
        :nets="stale ? [] : (totals?.line_nets ?? []).map(money)"
    >
        <div
            v-if="totals"
            class="sticky bottom-0 z-10 border-t bg-background py-3 text-sm"
            :class="{ 'opacity-60': stale }"
            :aria-busy="stale"
            data-test="live-totals"
        >
            <dl
                class="flex flex-wrap items-baseline justify-end gap-x-6 gap-y-1 tabular-nums"
            >
                <div v-if="totals.discount_minor" class="flex gap-2">
                    <dt class="text-muted-foreground">
                        {{ $t('invoices:live.discount') }}
                    </dt>
                    <dd>
                        <bdi>{{ money(-totals.discount_minor) }}</bdi>
                    </dd>
                </div>
                <div class="flex gap-2">
                    <dt class="text-muted-foreground">
                        {{ $t('invoices:field.net') }}
                    </dt>
                    <dd>
                        <bdi data-test="live-net">{{
                            money(totals.net_minor)
                        }}</bdi>
                    </dd>
                </div>
                <div
                    v-for="g in totals.groups"
                    :key="`${g.case}-${g.rate_ppm}`"
                    class="flex gap-2"
                >
                    <dt class="text-muted-foreground">
                        {{
                            $t(
                                g.case.startsWith('US_')
                                    ? 'invoices:document_us.tax_on'
                                    : 'invoices:document.tax_on',
                                {
                                    rate: formatNumber(g.rate_ppm / 10000),
                                    net: money(g.net_minor),
                                },
                            )
                        }}
                    </dt>
                    <dd>
                        <bdi>{{ money(g.tax_minor) }}</bdi>
                    </dd>
                </div>
                <div v-if="totals.gross_minor !== null" class="flex gap-2">
                    <dt class="font-medium">
                        {{ $t('invoices:field.gross') }}
                    </dt>
                    <dd class="font-medium">
                        <bdi data-test="live-gross">{{
                            money(totals.gross_minor)
                        }}</bdi>
                    </dd>
                </div>
                <div
                    v-if="
                        (totals.to_pay_minor ?? null) !== null &&
                        totals.to_pay_minor !== totals.gross_minor
                    "
                    class="flex gap-2"
                >
                    <dt class="font-medium">
                        {{ $t('invoices:document.to_pay') }}
                    </dt>
                    <dd class="font-medium">
                        <bdi data-test="live-to-pay">{{
                            money(totals.to_pay_minor ?? 0)
                        }}</bdi>
                    </dd>
                </div>
            </dl>
            <p
                v-for="reason in totals.undecided"
                :key="reason"
                class="text-end"
                data-test="live-undecided"
            >
                {{ reason }}
            </p>
            <p class="text-end text-xs text-muted-foreground">
                {{ $t('invoices:live.not_saved') }}
            </p>
        </div>
    </LinesEditor>
</template>
