<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { CalendarOff, Plus } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AbsenceController from '@/actions/Modules/Absences/Http/AbsenceController';
import FormDialog from '@/components/FormDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import AbsenceTabs from '../components/AbsenceTabs.vue';
import ConflictList from '../components/ConflictList.vue';
import YearSwitch from '../components/YearSwitch.vue';
import { amountText, formatAmount, hoursText } from '../halves';
import type { Conflict } from '../types';

type Absence = {
    id: string;
    type: string;
    status: string;
    start_date: string;
    end_date: string;
    halves: number;
    /** By the hour on one day (S-1854). */
    minutes?: number | null;
    from_time?: string | null;
    to_time?: string | null;
    note: string | null;
    decision_note: string | null;
    deputy: string | null;
    decided_by: string | null;
    can_cancel: boolean;
    /** A deputy is named and the absence is not over (S-1844). */
    can_end_deputy?: boolean;
};

const props = defineProps<{
    year: number;
    balance: {
        entitled: number;
        carried: number;
        approved: number;
        requested: number;
        left: number;
        available?: number;
        /** Beside the half days, when there are hours. */
        minutes?: Record<string, number>;
        day_minutes?: number;
    };
    absences: Absence[];
    /** The sorts that can be taken by the hour. */
    hourly?: string[];
    types: string[];
    deputies: { value: string; text: string }[];
    today: string;
    conflicts?: Conflict[];
    /** For whom the user decides on time and expenses today (S-1844). */
    standsFor?: { name: string; until: string; secondFactor: boolean }[];
    tabs: { request: boolean; approve: boolean; manage: boolean };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('absences:title'), href: AbsenceController.index() },
        ],
    }),
});

const figures = computed(() =>
    (
        [
            'entitled',
            'carried',
            'approved',
            'requested',
            'left',
            'available',
        ] as const
    ).filter((f) => props.balance[f] !== undefined),
);

const open = ref(false);
const form = useForm({
    type: 'vacation',
    start_date: props.today,
    end_date: props.today,
    half_start: false,
    half_end: false,
    from_time: '',
    to_time: '',
    deputy_id: '',
    note: '',
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const single = computed(() => form.start_date === form.end_date);
const byHour = ref(false);
const canHour = computed(() => props.hourly?.includes(form.type) ?? false);
/** By the hour: one day, nothing of half days and no deputy. */
const hours = computed(() => byHour.value && canHour.value);

// What the absence would meet, asked for as soon as the days are chosen.
watch(
    () =>
        [
            open.value,
            form.start_date,
            hours.value ? form.start_date : form.end_date,
        ] as const,
    ([shown, from, to]) => {
        if (shown && from && to && to >= from) {
            router.reload({ only: ['conflicts'], data: { from, to } });
        }
    },
);

function create(): void {
    form.reset();
    form.clearErrors();
    byHour.value = false;
    open.value = true;
}

/** The end follows a start that is moved behind it. */
function onStart(value: string | number | null): void {
    form.start_date = String(value ?? '');

    if (form.end_date < form.start_date) {
        form.end_date = form.start_date;
    }
}

function submit(): void {
    form.transform((d) => ({
        ...d,
        end_date: hours.value ? d.start_date : d.end_date,
        half_start: d.half_start && !hours.value,
        half_end: d.half_end && !hours.value && d.start_date !== d.end_date,
        from_time: hours.value ? d.from_time : null,
        to_time: hours.value ? d.to_time : null,
        deputy_id: hours.value ? null : d.deputy_id || null,
        note: d.note || null,
    })).post(AbsenceController.store.url(), {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
}

const cancelling = ref<Absence | null>(null);
const cancelOpen = ref(false);
const cancelForm = useForm({});

function cancel(): void {
    if (cancelling.value) {
        cancelForm.post(AbsenceController.cancel.url(cancelling.value.id), {
            preserveScroll: true,
            onSuccess: () => (cancelOpen.value = false),
        });
    }
}
</script>

<template>
    <Head :title="$t('absences:title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('absences:title')"
                :description="$t('absences:description')"
            />
            <Button data-test="new-absence" @click="create"
                ><Plus class="size-4" />{{ $t('absences:new') }}</Button
            >
        </div>
        <AbsenceTabs :tabs="tabs" current="own" />

        <ul
            v-if="standsFor && standsFor.length > 0"
            class="space-y-1 rounded-lg border p-4 text-sm"
            data-test="stands-for"
        >
            <li v-for="s in standsFor" :key="s.name">
                {{
                    $t(
                        s.secondFactor
                            ? 'absences:stands_for_factor'
                            : 'absences:stands_for',
                        { name: s.name, date: formatDay(s.until) },
                    )
                }}
            </li>
        </ul>

        <section class="space-y-3 rounded-lg border p-4" data-test="balance">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-medium">
                    {{ $t('absences:balance.title', { year: String(year) }) }}
                </h2>
                <YearSwitch
                    :year="year"
                    :href="
                        (y) => AbsenceController.index({ query: { year: y } })
                    "
                />
            </div>
            <dl class="grid grid-cols-2 gap-4 sm:grid-cols-5">
                <div v-for="figure in figures" :key="figure">
                    <dt class="text-sm text-muted-foreground">
                        {{ $t(`absences:balance.${figure}`) }}
                    </dt>
                    <dd
                        class="font-semibold tabular-nums"
                        :class="
                            figure === 'left'
                                ? [
                                      balance.minutes?.left
                                          ? 'text-xl'
                                          : 'text-3xl',
                                      balance.left < 0 ||
                                      (balance.minutes?.left ?? 0) < 0
                                          ? 'text-destructive'
                                          : '',
                                  ]
                                : 'text-xl text-muted-foreground'
                        "
                        :data-test="`balance-${figure}`"
                    >
                        <bdi>{{
                            formatAmount(
                                balance[figure] ?? 0,
                                balance.minutes?.[figure],
                            )
                        }}</bdi>
                    </dd>
                </div>
            </dl>
            <p
                v-if="balance.minutes && balance.day_minutes"
                class="text-sm text-muted-foreground"
                data-test="day-length"
            >
                {{
                    $t('absences:balance.day', {
                        hours: hoursText(balance.day_minutes),
                    })
                }}
            </p>
        </section>

        <EmptyState
            v-if="absences.length === 0"
            :icon="CalendarOff"
            :title="$t('absences:empty')"
        />
        <div v-else class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="column in [
                                'type',
                                'start_date',
                                'end_date',
                                'days',
                                'deputy',
                                'status',
                                'note',
                            ]"
                            :key="column"
                            scope="col"
                            class="px-3 py-2 text-start font-medium"
                        >
                            {{ $t(`absences:field.${column}`) }}
                        </th>
                        <th scope="col">
                            <span class="sr-only">{{
                                $t('absences:field.actions')
                            }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="a in absences" :key="a.id" class="border-t">
                        <td class="px-3 py-2">
                            {{ $t(`absences:type.${a.type}`) }}
                        </td>
                        <td class="px-3 py-2">
                            <bdi>{{ formatDay(a.start_date) }}</bdi>
                        </td>
                        <td class="px-3 py-2">
                            <bdi>{{ formatDay(a.end_date) }}</bdi>
                        </td>
                        <td class="px-3 py-2 tabular-nums">
                            <bdi>{{ formatAmount(a.halves, a.minutes) }}</bdi>
                            <div
                                v-if="a.from_time"
                                class="whitespace-nowrap text-muted-foreground"
                            >
                                <bdi>{{ `${a.from_time}-${a.to_time}` }}</bdi>
                            </div>
                        </td>
                        <td class="px-3 py-2">
                            <bdi>{{ a.deputy }}</bdi>
                            <Button
                                v-if="a.can_end_deputy"
                                size="sm"
                                variant="ghost"
                                data-test="end-deputy"
                                :aria-label="`${$t('absences:deputy.end')}: ${a.deputy ?? ''}`"
                                @click="
                                    router.post(
                                        AbsenceController.endDeputy.url(a.id),
                                        {},
                                        { preserveScroll: true },
                                    )
                                "
                                >{{ $t('absences:deputy.end') }}</Button
                            >
                        </td>
                        <td class="px-3 py-2">
                            <Badge
                                :variant="
                                    a.status === 'approved'
                                        ? 'default'
                                        : 'outline'
                                "
                                :data-test="`status-${a.status}`"
                                >{{ $t(`absences:status.${a.status}`) }}</Badge
                            >
                        </td>
                        <td class="px-3 py-2">
                            <bdi>{{ a.note }}</bdi>
                            <p v-if="a.decision_note">
                                <bdi>{{
                                    [a.decided_by, a.decision_note]
                                        .filter(Boolean)
                                        .join(': ')
                                }}</bdi>
                            </p>
                        </td>
                        <td class="px-3 py-2 text-end">
                            <Button
                                v-if="a.can_cancel"
                                size="sm"
                                variant="ghost"
                                data-test="cancel"
                                @click="((cancelling = a), (cancelOpen = true))"
                                >{{ $t('absences:cancel') }}</Button
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <FormDialog
        v-model:open="open"
        :title="$t('absences:new')"
        :description="$t('absences:new_description')"
        :save="$t('absences:send')"
        :processing="form.processing"
        @submit="submit"
    >
        <SelectField
            v-model="form.type"
            name="type"
            :label="$t('absences:field.type')"
            :errors="errors"
            :options="
                types.map((value) => ({
                    value,
                    text: $t(`absences:type.${value}`),
                }))
            "
        />
        <SelectField
            v-if="!hours"
            v-model="form.deputy_id"
            name="deputy_id"
            :label="$t('absences:field.deputy')"
            :errors="errors"
            :options="[
                { value: '', text: $t('absences:no_deputy') },
                ...deputies,
            ]"
        />
        <TextField
            :model-value="form.start_date"
            name="start_date"
            type="date"
            :label="$t('absences:field.start_date')"
            :errors="errors"
            required
            @update:model-value="onStart"
        />
        <TextField
            v-if="!hours"
            v-model="form.end_date"
            name="end_date"
            type="date"
            :label="$t('absences:field.end_date')"
            :errors="errors"
            required
        />
        <div v-if="canHour" class="sm:col-span-2">
            <label class="flex min-h-10 items-center gap-2 text-sm"
                ><input v-model="byHour" type="checkbox" name="by_hour" />{{
                    $t('absences:hourly')
                }}</label
            >
            <p v-if="hours" class="mt-1 text-sm text-muted-foreground">
                {{ $t('absences:hourly_hint') }}
            </p>
        </div>
        <template v-if="hours">
            <TextField
                v-model="form.from_time"
                name="from_time"
                type="time"
                :label="$t('absences:field.from_time')"
                :errors="errors"
                required
            />
            <TextField
                v-model="form.to_time"
                name="to_time"
                type="time"
                :label="$t('absences:field.to_time')"
                :errors="errors"
                required
            />
            <InputError
                class="sm:col-span-2"
                :message="errors.end_date || errors.half_start"
            />
        </template>
        <div v-else>
            <label class="flex items-center gap-2 text-sm"
                ><input
                    v-model="form.half_start"
                    type="checkbox"
                    name="half_start"
                />{{
                    $t(single ? 'absences:half' : 'absences:field.half_start')
                }}</label
            >
            <InputError :message="errors.half_start" />
        </div>
        <div v-if="!single && !hours">
            <label class="flex items-center gap-2 text-sm"
                ><input
                    v-model="form.half_end"
                    type="checkbox"
                    name="half_end"
                />{{ $t('absences:field.half_end') }}</label
            >
            <InputError :message="errors.half_end" />
        </div>
        <TextField
            v-model="form.note"
            class="sm:col-span-2"
            name="note"
            :maxlength="1000"
            :label="$t('absences:field.note')"
            :errors="errors"
        />
        <div
            v-if="conflicts && conflicts.length > 0"
            class="space-y-2 rounded-lg border p-3 sm:col-span-2"
            role="status"
        >
            <p class="text-sm font-medium">
                {{ $t('absences:conflict.title') }}
            </p>
            <ConflictList :conflicts="conflicts" />
        </div>
    </FormDialog>
    <FormDialog
        v-model:open="cancelOpen"
        :title="$t('absences:cancel')"
        :description="$t('absences:cancel_description')"
        :save="$t('absences:cancel')"
        :processing="cancelForm.processing"
        @submit="cancel"
    >
        <p v-if="cancelling" class="text-sm sm:col-span-2">
            <bdi>{{
                `${formatDay(cancelling.start_date)} - ${formatDay(cancelling.end_date)}`
            }}</bdi>,
            {{ amountText(cancelling.halves, cancelling.minutes) }}
        </p>
    </FormDialog>
</template>
