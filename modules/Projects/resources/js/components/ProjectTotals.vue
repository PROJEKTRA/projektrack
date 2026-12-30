<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import TimesheetController from '@/actions/Modules/Timesheets/Http/TimesheetController';
import { Button } from '@/components/ui/button';
import { formatMoney, formatNumber } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import { againstPlan, costAgainstPlan } from '../figures';
import type { Explanation } from '../explained';
import type { Figure } from '../figures';
import type { ProjectDetails } from '../types';
import HowCounted from './HowCounted.vue';
import WhatIsMissing from './WhatIsMissing.vue';

/** Plan and actual of the whole project in one line (S-1917); its work packages and contracts follow on the page. */
const props = defineProps<{
    project: ProjectDetails;
    explained: Explanation;
    canPlan: boolean;
}>();
/** The window of a work package, or that of a new one. */
const emit = defineEmits<{ plan: [packageId: string | null] }>();

/** The figure of the list of figures behind each line here (S-2045). */
const HOW: Record<string, string> = {
    approved: 'approved_minutes',
    percent: 'percent_complete',
    deviation: 'deviation_minutes',
    plan_left: 'left_minutes',
    booked_of_budget: 'booked_minutes',
    cost_total: 'cost',
    deviation_cost: 'deviation_cost',
    purchased_in_it: 'purchased',
    own_expenses_in_it: 'own_expenses_in_cost',
    own_expenses_beside: 'own_expenses',
    income: 'income',
    margin: 'margin',
    money_left: 'budget_left',
    money_over: 'budget_left',
};

const line = computed(() => props.project.totals);
const money = (minor: number): string =>
    formatMoney(minor, props.project.currency);
const of = (booked: number, planned?: number | null): string =>
    planned
        ? t('projects:hours_of', {
              booked: formatHours(booked),
              budget: formatHours(planned),
          })
        : t('projects:hours', { booked: formatHours(booked) });

const canBook = computed(() =>
    usePage().props.auth.permissions.includes('timesheets.view'),
);

/** Nothing planned and nothing approved: there are no figures yet. */
const empty = computed(
    () =>
        props.project.work_packages.length === 0 &&
        line.value.approved_minutes === 0,
);

/** Three groups: hours, cost, and what it brings. What a person may not see is not sent. */
const groups = computed<Figure[][]>(() => {
    const s = line.value;
    const figure = (key: string, value: string, alert = false): Figure => ({
        key,
        label: t(`projects:figures.${key}`),
        value,
        alert,
    });
    const count = (key: string, n?: number): Figure[] =>
        n ? [figure(key, formatNumber(n), true)] : [];
    const cost = s.cost_total_minor;
    const gaps =
        (s.without_sales ?? 0) +
        (s.without_cost ?? 0) +
        (s.unpriced_minutes ?? 0);

    return [
        [
            figure('approved', of(s.approved_minutes ?? 0, s.planned_minutes)),
            figure('percent', `${formatNumber(s.percent_complete)}%`),
            ...againstPlan(s),
            ...(props.project.budget_minutes
                ? [
                      figure(
                          'booked_of_budget',
                          of(s.booked_minutes, props.project.budget_minutes),
                          s.booked_minutes > props.project.budget_minutes,
                      ),
                  ]
                : []),
        ],
        cost === undefined
            ? []
            : [
                  figure(
                      'cost_total',
                      s.planned_cost_minor == null
                          ? money(cost)
                          : t('projects:figures.of_planned', {
                                amount: money(cost),
                                planned: money(s.planned_cost_minor),
                            }),
                  ),
                  ...costAgainstPlan(s, props.project.currency),
                  ...(s.purchased_minor
                      ? [figure('purchased_in_it', money(s.purchased_minor))]
                      : []),
                  ...(s.own_expenses_counted_minor
                      ? [
                            figure(
                                'own_expenses_in_it',
                                money(s.own_expenses_counted_minor),
                            ),
                        ]
                      : []),
                  ...((s.own_expenses_minor ?? 0) >
                  (s.own_expenses_counted_minor ?? 0)
                      ? [
                            figure(
                                'own_expenses_beside',
                                money(
                                    (s.own_expenses_minor ?? 0) -
                                        (s.own_expenses_counted_minor ?? 0),
                                ),
                            ),
                        ]
                      : []),
                  ...count('own_expenses_other', s.own_expenses_other),
                  ...count('without_cost', s.without_cost),
                  ...count('without_planned_cost', s.without_planned_cost),
              ],
        [
            ...(s.income_minor === undefined
                ? []
                : [
                      figure(
                          'income',
                          s.income_minor === null
                              ? t('projects:figures.unknown')
                              : money(s.income_minor),
                      ),
                  ]),
            ...(s.margin_minor === undefined
                ? []
                : [
                      figure(
                          'margin',
                          s.margin_minor === null
                              ? t('projects:figures.unknown')
                              : s.margin_percent == null
                                ? money(s.margin_minor)
                                : t('projects:figures.margin_of', {
                                      amount: money(s.margin_minor),
                                      percent: formatNumber(s.margin_percent),
                                  }),
                          (s.margin_minor ?? 0) < 0,
                      ),
                  ]),
            ...(s.left_minor === undefined
                ? []
                : [
                      figure(
                          s.left_minor < 0 ? 'money_over' : 'money_left',
                          money(Math.abs(s.left_minor)),
                          s.left_minor < 0,
                      ),
                  ]),
            ...count('expenses_other', s.expenses_not_counted),
            ...count('invoices_left_out', s.invoices_left_out),
            ...(gaps === 0 ? [] : count('without_sales', s.without_sales)),
            ...(s.without_contract
                ? [figure('without_contract', t('projects:figures.no'), true)]
                : []),
            ...(s.unpriced_minutes
                ? [figure('unpriced', of(s.unpriced_minutes), true)]
                : []),
        ],
    ].filter((group) => group.length > 0);
});
</script>

<template>
    <section class="space-y-3" data-test="project-totals">
        <h2 class="font-medium">{{ $t('projects:figures.title') }}</h2>
        <div
            v-if="empty"
            class="flex flex-wrap items-center gap-2 text-sm"
            data-test="no-figures"
        >
            <p class="text-muted-foreground">
                {{ $t('projects:figures.empty') }}
            </p>
            <Button
                v-if="canPlan"
                size="sm"
                variant="outline"
                @click="emit('plan', null)"
                >{{ $t('projects:new_package') }}</Button
            >
            <Button v-if="canBook" as-child size="sm" variant="outline"
                ><Link :href="TimesheetController.index()">{{
                    $t('projects:figures.book')
                }}</Link></Button
            >
        </div>
        <div v-else class="grid gap-4 rounded-lg border p-4 md:grid-cols-3">
            <dl v-for="(group, i) in groups" :key="i" class="space-y-1 text-sm">
                <div
                    v-for="f in group"
                    :key="f.key"
                    class="flex flex-wrap justify-between gap-x-3"
                    :class="{ 'text-destructive': f.alert }"
                    :data-test="`total-${f.key}`"
                >
                    <dt :class="{ 'text-muted-foreground': !f.alert }">
                        {{ f.label }}
                        <HowCounted
                            v-if="HOW[f.key]"
                            :explained="explained"
                            :figure="HOW[f.key]"
                        />
                    </dt>
                    <dd class="font-medium tabular-nums">
                        <bdi>{{ f.value }}</bdi>
                    </dd>
                </div>
            </dl>
        </div>
        <WhatIsMissing
            :missing="explained.missing"
            :start="empty || line.approved_minutes === 0"
            @edit="emit('plan', $event)"
        />
    </section>
</template>
