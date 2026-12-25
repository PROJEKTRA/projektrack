<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AbsenceController from '@/actions/Modules/Absences/Http/AbsenceController';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay, formatMonth, formatPlain } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import ScrollCue from '@/components/ScrollCue.vue';
import AbsenceTabs from '../components/AbsenceTabs.vue';

type Absence = {
    /** Only for who may cancel it. */
    id: string | null;
    type: string;
    half: boolean;
    waiting: boolean;
};
type Person = {
    id: string;
    name: string;
    off: Record<string, string> | [];
    absences: Record<string, Absence[]> | [];
};

const props = defineProps<{
    month: string;
    view?: 'month' | 'quarter';
    previous: string;
    next: string;
    today: string;
    days: { date: string; weekend: boolean }[];
    people: Person[];
    more: boolean;
    tabs: { request: boolean; approve: boolean; manage: boolean };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('absences:team.title'),
                href: AbsenceController.team(),
            },
        ],
    }),
});

/** The months shown, each with the number of its days. */
const months = computed(() => {
    const spans: { month: string; days: number }[] = [];

    for (const day of props.days) {
        const month = day.date.slice(0, 7);

        if (spans.at(-1)?.month === month) {
            spans[spans.length - 1].days++;
        } else {
            spans.push({ month, days: 1 });
        }
    }

    return spans;
});
const link = (month: string, view = props.view ?? 'month') =>
    AbsenceController.team({
        query: view === 'quarter' ? { month, view } : { month },
    });

// PHP sends an empty map as a list.
const off = (p: Person, date: string): string | undefined =>
    (p.off as Record<string, string>)[date];
const away = (p: Person, date: string): Absence[] =>
    (p.absences as Record<string, Absence[]>)[date] ?? [];

const describe = (a: Absence): string =>
    [
        t(`absences:type.${a.type}`),
        ...(a.half ? [t('absences:half')] : []),
        ...(a.waiting ? [t('absences:waiting')] : []),
    ].join(', ');

const label = (p: Person, day: { date: string; weekend: boolean }): string =>
    [
        ...away(p, day.date).map(describe),
        ...(off(p, day.date) ? [off(p, day.date)] : []),
        ...(day.weekend ? [t('absences:weekend')] : []),
    ].join(', ');

/** The types shown in the table, so the one letter in a cell can be read. */
const legend = computed(() => {
    const types = new Set<string>();

    for (const p of props.people) {
        for (const list of Object.values(
            p.absences as Record<string, Absence[]>,
        )) {
            list.forEach((a) => types.add(a.type));
        }
    }

    return [...types].sort();
});
/** Public holidays and company days in the months shown, with their names. */
const holidays = computed(() => {
    const named = new Map<string, string>();

    for (const p of props.people) {
        for (const [date, name] of Object.entries(
            p.off as Record<string, string>,
        )) {
            named.set(date, name);
        }
    }

    return [...named.entries()].sort(([a], [b]) => a.localeCompare(b));
});

const chosen = ref<{ id: string; text: string } | null>(null);
const open = ref(false);
const form = useForm({ reason: '' });
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function choose(p: Person, date: string, absence: Absence): void {
    if (absence.id) {
        form.reset();
        form.clearErrors();
        chosen.value = {
            id: absence.id,
            text: `${p.name}, ${formatDay(date)}: ${describe(absence)}`,
        };
        open.value = true;
    }
}

function cancel(): void {
    if (chosen.value) {
        const shown =
            props.view === 'quarter'
                ? { query: { month: props.month, view: props.view } }
                : undefined;
        form.post(AbsenceController.cancel.url(chosen.value.id, shown), {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        });
    }
}
</script>

<template>
    <Head :title="$t('absences:team.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="`${$t('absences:team.title')} ${months.map((m) => formatMonth(m.month)).join(', ')}`"
            :description="$t('absences:team.description')"
        />
        <AbsenceTabs :tabs="tabs" current="team" />
        <div class="flex flex-wrap gap-2">
            <Button as-child variant="secondary" size="sm"
                ><Link :href="link(previous)">{{
                    $t('absences:previous')
                }}</Link></Button
            >
            <Button as-child variant="secondary" size="sm"
                ><Link :href="link(next)">{{
                    $t('absences:next')
                }}</Link></Button
            >
            <Button as-child variant="outline" size="sm"
                ><Link
                    :href="
                        link(month, view === 'quarter' ? 'month' : 'quarter')
                    "
                    data-test="team-view"
                    >{{
                        $t(
                            view === 'quarter'
                                ? 'absences:team.one_month'
                                : 'absences:team.quarter',
                        )
                    }}</Link
                ></Button
            >
        </div>

        <ScrollCue reveal="[data-today]">
            <table class="text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr v-if="months.length > 1">
                        <td class="sticky start-0 z-10 bg-muted"></td>
                        <th
                            v-for="m in months"
                            :key="m.month"
                            scope="colgroup"
                            :colspan="m.days"
                            class="border-s px-1 py-1 text-start font-medium"
                        >
                            {{ formatMonth(m.month) }}
                        </th>
                    </tr>
                    <tr>
                        <th
                            scope="col"
                            class="sticky start-0 z-10 w-24 max-w-24 bg-muted px-2 py-2 text-start font-medium"
                        >
                            {{ $t('absences:field.person') }}
                        </th>
                        <th
                            v-for="day in days"
                            :key="day.date"
                            scope="col"
                            class="w-8 min-w-8 py-2 text-center font-normal tabular-nums"
                            :data-today="day.date === today ? '' : undefined"
                            :class="
                                day.date === today
                                    ? 'font-semibold text-foreground underline'
                                    : ''
                            "
                        >
                            <span class="sr-only">{{
                                formatDay(day.date)
                            }}</span><span aria-hidden="true">{{
                                formatPlain(Number(day.date.slice(8)))
                            }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="p in people" :key="p.id" class="border-t">
                        <th
                            scope="row"
                            class="sticky start-0 z-10 w-24 max-w-24 truncate bg-background px-2 py-2 text-start font-normal"
                            :title="p.name"
                        >
                            <bdi>{{ p.name }}</bdi>
                        </th>
                        <td
                            v-for="day in days"
                            :key="day.date"
                            class="h-9 border-s p-0.5"
                            :class="
                                day.weekend || off(p, day.date)
                                    ? 'bg-muted/60'
                                    : ''
                            "
                            :title="label(p, day) || undefined"
                        >
                            <div class="flex h-full gap-0.5">
                                <component
                                    :is="a.id ? 'button' : 'span'"
                                    v-for="(a, i) in away(p, day.date)"
                                    :key="i"
                                    :type="a.id ? 'button' : undefined"
                                    class="flex h-full min-h-6 min-w-6 items-center justify-center rounded-sm border text-xs pointer-coarse:min-h-10 pointer-coarse:min-w-10"
                                    :class="[
                                        a.half ? 'w-1/2' : 'w-full',
                                        a.waiting
                                            ? 'border-dashed border-primary text-foreground'
                                            : 'border-transparent bg-primary text-primary-foreground',
                                    ]"
                                    :data-test="`absence-${p.id}-${day.date}`"
                                    @click="choose(p, day.date, a)"
                                >
                                    <span aria-hidden="true">{{
                                        $t(`absences:type.${a.type}`).slice(
                                            0,
                                            1,
                                        )
                                    }}</span>
                                    <span class="sr-only">{{
                                        describe(a)
                                    }}</span>
                                </component>
                                <span
                                    v-if="
                                        off(p, day.date) &&
                                        away(p, day.date).length === 0
                                    "
                                    class="sr-only"
                                    >{{ off(p, day.date) }}</span
                                >
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </ScrollCue>
        <section
            v-if="legend.length > 0 || holidays.length > 0"
            class="space-y-2 text-sm"
            data-test="team-legend"
        >
            <ul v-if="legend.length > 0" class="flex flex-wrap gap-x-4 gap-y-1">
                <li v-for="type in legend" :key="type">
                    <span class="font-medium" aria-hidden="true">{{
                        $t(`absences:type.${type}`).slice(0, 1)
                    }}</span>
                    {{ $t(`absences:type.${type}`) }}
                </li>
            </ul>
            <ul
                v-if="holidays.length > 0"
                class="flex flex-wrap gap-x-4 gap-y-1 text-muted-foreground"
                data-test="team-holidays"
            >
                <li v-for="[date, name] in holidays" :key="date">
                    <bdi class="tabular-nums">{{ formatDay(date) }}</bdi>
                    <bdi>{{ name }}</bdi>
                </li>
            </ul>
        </section>
        <p v-if="more" class="text-sm text-muted-foreground">
            {{ $t('absences:team.more', { count: people.length }) }}
        </p>
    </div>

    <FormDialog
        v-model:open="open"
        :title="$t('absences:cancel')"
        :description="$t('absences:cancel_description')"
        :save="$t('absences:cancel')"
        :processing="form.processing"
        @submit="cancel"
    >
        <p class="text-sm sm:col-span-2">
            <bdi>{{ chosen?.text }}</bdi>
        </p>
        <TextField
            v-model="form.reason"
            class="sm:col-span-2"
            name="reason"
            :maxlength="500"
            :label="$t('absences:team.reason')"
            :errors="errors"
            required
        />
    </FormDialog>
</template>
