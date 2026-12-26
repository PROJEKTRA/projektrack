<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AbsenceController from '@/actions/Modules/Absences/Http/AbsenceController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import AbsenceTabs from '../components/AbsenceTabs.vue';
import ConflictList from '../components/ConflictList.vue';
import { formatAmount } from '../halves';
import type { Conflict } from '../types';

const props = defineProps<{
    requests: {
        id: string;
        person: string;
        type: string;
        start_date: string;
        end_date: string;
        halves: number;
        /** By the hour on one day (S-1854). */
        minutes?: number | null;
        from_time?: string | null;
        to_time?: string | null;
        deputy: string | null;
        note: string | null;
        left: number | null;
        left_minutes?: number;
        first_by: string | null;
        waits_for: string | null;
        conflicts: Conflict[];
        booked: number;
    }[];
    tabs: { request: boolean; approve: boolean; manage: boolean };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('absences:approvals.title'),
                href: AbsenceController.approvals(),
            },
        ],
    }),
});

const chosen = ref<string[]>([]);
const form = useForm({ ids: [] as string[], decision: 'approve', reason: '' });
const all = computed({
    get: () =>
        props.requests.length > 0 &&
        chosen.value.length === props.requests.length,
    set: (on: boolean) =>
        (chosen.value = on ? props.requests.map((r) => r.id) : []),
});

function decide(decision: string): void {
    form.ids = chosen.value;
    form.decision = decision;
    form.post(AbsenceController.decide.url(), {
        preserveScroll: true,
        onSuccess: () => {
            chosen.value = [];
            form.reset();
        },
    });
}
</script>

<template>
    <Head :title="$t('absences:approvals.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('absences:approvals.title')"
            :description="$t('absences:approvals.description')"
        />
        <AbsenceTabs :tabs="tabs" current="approvals" />

        <p v-if="requests.length === 0" class="text-muted-foreground">
            {{ $t('absences:approvals.empty') }}
        </p>
        <template v-else>
            <div class="relative overflow-x-auto rounded-lg border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th scope="col" class="px-3 py-2">
                                <input
                                    v-model="all"
                                    type="checkbox"
                                    :aria-label="
                                        $t('absences:approvals.select_all')
                                    "
                                    data-test="select-all"
                                />
                            </th>
                            <th
                                v-for="column in [
                                    'person',
                                    'type',
                                    'start_date',
                                    'end_date',
                                    'days',
                                    'left',
                                    'deputy',
                                    'note',
                                    'conflicts',
                                ]"
                                :key="column"
                                scope="col"
                                class="px-3 py-2 text-start font-medium"
                            >
                                {{ $t(`absences:field.${column}`) }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in requests" :key="r.id" class="border-t">
                            <td class="px-3 py-2 text-center">
                                <input
                                    v-model="chosen"
                                    type="checkbox"
                                    :value="r.id"
                                    :aria-label="`${$t('absences:approvals.select')}: ${r.person}`"
                                />
                            </td>
                            <td class="px-3 py-2">
                                <bdi>{{ r.person }}</bdi>
                                <p
                                    v-if="r.first_by || r.waits_for"
                                    class="text-xs text-muted-foreground"
                                >
                                    {{
                                        r.first_by
                                            ? $t(
                                                  'absences:approvals.first_by',
                                                  {
                                                      name: r.first_by,
                                                  },
                                              )
                                            : $t(
                                                  'absences:approvals.waits_for',
                                                  {
                                                      name: r.waits_for ?? '',
                                                  },
                                              )
                                    }}
                                </p>
                            </td>
                            <td class="px-3 py-2">
                                {{ $t(`absences:type.${r.type}`) }}
                            </td>
                            <td class="px-3 py-2">
                                <bdi>{{ formatDay(r.start_date) }}</bdi>
                            </td>
                            <td class="px-3 py-2">
                                <bdi>{{ formatDay(r.end_date) }}</bdi>
                            </td>
                            <td class="px-3 py-2 tabular-nums">
                                <bdi>{{
                                    formatAmount(r.halves, r.minutes)
                                }}</bdi>
                                <div
                                    v-if="r.from_time"
                                    class="whitespace-nowrap text-muted-foreground"
                                >
                                    <bdi>{{
                                        `${r.from_time}-${r.to_time}`
                                    }}</bdi>
                                </div>
                            </td>
                            <td
                                class="px-3 py-2 tabular-nums"
                                :class="
                                    (r.left ?? 0) < 0 ||
                                    (r.left_minutes ?? 0) < 0
                                        ? 'font-medium text-destructive'
                                        : ''
                                "
                            >
                                <bdi>{{
                                    r.left === null
                                        ? ''
                                        : formatAmount(r.left, r.left_minutes)
                                }}</bdi>
                            </td>
                            <td class="px-3 py-2">
                                <bdi>{{ r.deputy }}</bdi>
                            </td>
                            <td class="px-3 py-2">
                                <bdi>{{ r.note }}</bdi>
                            </td>
                            <td class="px-3 py-2">
                                <ConflictList
                                    v-if="r.conflicts.length > 0"
                                    :conflicts="r.conflicts"
                                />
                                <p v-if="r.booked > 0">
                                    {{
                                        $t('absences:approvals.booked', {
                                            count: r.booked,
                                        })
                                    }}
                                </p>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="flex flex-wrap items-start gap-2">
                <Button
                    :disabled="chosen.length === 0 || form.processing"
                    data-test="approve"
                    @click="decide('approve')"
                    >{{ $t('absences:approvals.approve') }}</Button
                >
                <div class="grid gap-1">
                    <Input
                        v-model="form.reason"
                        class="w-72"
                        maxlength="500"
                        dir="auto"
                        :placeholder="$t('absences:approvals.reason')"
                        :aria-label="$t('absences:approvals.reason')"
                    />
                    <InputError :message="form.errors.reason" />
                </div>
                <Button
                    variant="secondary"
                    :disabled="chosen.length === 0 || form.processing"
                    data-test="reject"
                    @click="decide('reject')"
                    >{{ $t('absences:approvals.reject') }}</Button
                >
            </div>
        </template>
    </div>
</template>
