<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AbsenceController from '@/actions/Modules/Absences/Http/AbsenceController';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import SavedViews from '@/components/SavedViews.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay, formatMonth, formatPlain } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import type { Address, SavedViewsBar } from '@/types/savedViews';
import ScrollCue from '@/components/ScrollCue.vue';
import AbsenceTabs from '../components/AbsenceTabs.vue';
import { hoursText } from '../halves';

type Absence = {
    /** Only for who may cancel it. */
    id: string | null;
    type: string;
    half: boolean;
    /** By the hour (S-1854). */
    minutes?: number | null;
    from_time?: string | null;
    to_time?: string | null;
    /** Whether a deputy can be ended, for who decides on the person. */
    deputy?: boolean;
    waiting: boolean;
};
type Person = {
    id: string;
    name: string;
    /** Of single days: not in the view of a year. */
    off?: Record<string, string> | [];
    absences?: Record<string, Absence[]> | [];
    /** Minutes to work without and with absences (S-2034), of whom the viewer may know them. */
    hours?: { full: number; free: number; assumed: boolean };
    /** Only in the view of a year: half days of each month, by what the viewer may know. */
    months?: {
        month: string;
        away: Record<string, number> | [];
        /** At work, only not here: no days absent. */
        elsewhere: Record<string, number> | [];
        waiting: number;
        /** Of absences by the hour. */
        minutes?: number;
        waiting_minutes?: number;
    }[];
};
type View = 'month' | 'quarter' | 'year';
/** Half days of the people shown: who would work, and who does. */
type Day = { date: string; weekend: boolean; planned: number; there: number };

const props = defineProps<{
    month: string;
    view?: View;
    projects?: { id: string; name: string }[];
    project?: string | null;
    /** Those with somebody the viewer sees (S-1855). */
    departments?: { id: string; name: string }[];
    department?: string | null;
    /** What is chosen, as in the address of the page (S-1852). */
    address?: Address;
    saved?: SavedViewsBar;
    previous: string;
    next: string;
    today: string;
    days: Day[];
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
const views: View[] = ['month', 'quarter', 'year'];
const query = (
    month: string,
    view: View,
    project = props.project,
    department = props.department,
) => ({
    month,
    ...(view === 'month' ? {} : { view }),
    ...(project ? { project_id: project } : {}),
    ...(department ? { department_id: department } : {}),
});
const link = (month: string, view: View = props.view ?? 'month') =>
    AbsenceController.team({ query: query(month, view) });
/** "last" stays last month when the calendar is saved. */
const shown = computed(() =>
    typeof props.address?.month === 'string'
        ? props.address.month
        : props.month,
);
const project = computed({
    get: () => props.project ?? 'all',
    set: (id: string) =>
        router.get(
            AbsenceController.team.url({
                query: query(
                    shown.value,
                    props.view ?? 'month',
                    id === 'all' ? null : id,
                ),
            }),
        ),
});

const department = computed({
    get: () => props.department ?? 'all',
    set: (id: string) =>
        router.get(
            AbsenceController.team.url({
                query: query(
                    shown.value,
                    props.view ?? 'month',
                    props.project,
                    id === 'all' ? null : id,
                ),
            }),
        ),
});

/** How many are there on a day; the shade only repeats the number. */
const there = (day: Day): string =>
    day.planned === 0
        ? t('absences:team.nobody')
        : t('absences:team.there_of', {
              there: formatPlain(day.there / 2),
              planned: formatPlain(day.planned / 2),
          });
const shade = (day: Day): string => {
    if (day.planned === 0) {
        return '';
    }

    const share = day.there / day.planned;

    return share > 0.8
        ? 'bg-primary/40'
        : share > 0.5
          ? 'bg-primary/25'
          : 'bg-primary/10';
};
/** The day of each month on which the most are missing; none when nobody is. Of two such days the one with fewer people. */
const fewest = computed(() => {
    const days = new Map<string, Day>();

    for (const day of props.days) {
        const least = days.get(day.date.slice(0, 7));
        const missing = day.planned - day.there;
        const most = least ? least.planned - least.there : -1;

        if (
            missing > 0 &&
            (missing > most ||
                (missing === most && day.there < (least?.there ?? 0)))
        ) {
            days.set(day.date.slice(0, 7), day);
        }
    }

    return days;
});
/** What is left of the hours to work, and whether they were set. */
const hoursOf = (hours: NonNullable<Person['hours']>): string =>
    [
        t('absences:team.hours_of', {
            free: hoursText(hours.free),
            full: hoursText(hours.full),
        }),
        ...(hours.assumed ? [t('absences:team.hours_assumed')] : []),
    ].join('. ');
type MonthOf = NonNullable<Person['months']>[number];
const sorts = (of: MonthOf['away']): [string, number][] =>
    Object.entries(of as Record<string, number>);
const total = (of: MonthOf['away']): number =>
    sorts(of).reduce((all, [, halves]) => all + halves, 0);
const sum = (m: MonthOf): number => total(m.away);
const monthLabel = (m: MonthOf): string =>
    [
        ...[...sorts(m.away), ...sorts(m.elsewhere)].map(
            ([type, halves]) =>
                `${t(`absences:type.${type}`)}: ${formatPlain(halves / 2)}`,
        ),
        ...(m.minutes
            ? [`${t('absences:hourly')}: ${hoursText(m.minutes)}`]
            : []),
        ...(m.waiting > 0
            ? [`${t('absences:waiting')}: ${formatPlain(m.waiting / 2)}`]
            : []),
        ...(m.waiting_minutes
            ? [`${t('absences:waiting')}: ${hoursText(m.waiting_minutes)}`]
            : []),
    ].join(', ');

// PHP sends an empty map as a list.
const off = (p: Person, date: string): string | undefined =>
    ((p.off ?? {}) as Record<string, string>)[date];
const away = (p: Person, date: string): Absence[] =>
    ((p.absences ?? {}) as Record<string, Absence[]>)[date] ?? [];

const describe = (a: Absence): string =>
    [
        t(`absences:type.${a.type}`),
        ...(a.half ? [t('absences:half')] : []),
        ...(a.from_time ? [`${a.from_time}-${a.to_time}`] : []),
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
            (p.absences ?? {}) as Record<string, Absence[]>,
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
            (p.off ?? {}) as Record<string, string>,
        )) {
            named.set(date, name);
        }
    }

    return [...named.entries()].sort(([a], [b]) => a.localeCompare(b));
});

const chosen = ref<{ id: string; text: string; deputy: boolean } | null>(null);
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
            deputy: absence.deputy ?? false,
        };
        open.value = true;
    }
}

function endDeputy(): void {
    if (chosen.value) {
        router.post(
            AbsenceController.endDeputy.url(chosen.value.id),
            {},
            { preserveScroll: true, onSuccess: () => (open.value = false) },
        );
    }
}

function cancel(): void {
    if (chosen.value) {
        const stay = { query: query(shown.value, props.view ?? 'month') };
        form.post(AbsenceController.cancel.url(chosen.value.id, stay), {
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
            :title="`${$t('absences:team.title')} ${view === 'year' ? month.slice(0, 4) : months.map((m) => formatMonth(m.month)).join(', ')}`"
            :description="$t('absences:team.description')"
        />
        <AbsenceTabs :tabs="tabs" current="team" />
        <SavedViews v-if="saved" :saved="saved" :address="address ?? {}" />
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
            <Button as-child variant="secondary" size="sm"
                ><Link
                    :href="link('last', view === 'year' ? 'month' : view)"
                    data-test="team-last-month"
                    >{{ $t('core:list.last_month') }}</Link
                ></Button
            >
            <Button
                v-for="v in views"
                :key="v"
                as-child
                :variant="v === (view ?? 'month') ? 'default' : 'outline'"
                size="sm"
                ><Link
                    :href="link(shown, v)"
                    :aria-current="v === (view ?? 'month') ? 'true' : undefined"
                    :data-test="`team-view-${v}`"
                    >{{
                        $t(
                            v === 'month'
                                ? 'absences:team.one_month'
                                : `absences:team.${v}`,
                        )
                    }}</Link
                ></Button
            >
        </div>

        <div class="grid max-w-2xl gap-4 sm:grid-cols-2">
            <SelectField
                v-if="projects && projects.length > 0"
                v-model="project"
                name="project_id"
                :label="$t('absences:team.project')"
                :hint="$t('absences:team.there_help')"
                :errors="{}"
                :options="[
                    { value: 'all', text: $t('absences:team.everybody') },
                    ...projects.map((p) => ({ value: p.id, text: p.name })),
                ]"
            />
            <SelectField
                v-if="departments && departments.length > 0"
                v-model="department"
                name="department_id"
                :label="$t('core:departments.one')"
                :errors="{}"
                :options="[
                    { value: 'all', text: $t('core:departments.every') },
                    ...departments.map((d) => ({ value: d.id, text: d.name })),
                ]"
            />
        </div>

        <ScrollCue v-if="view === 'year'">
            <table class="w-full text-sm" data-test="team-year">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            scope="col"
                            class="sticky start-0 z-10 w-24 max-w-24 bg-muted px-2 py-2 text-start font-medium sm:w-40 sm:max-w-40"
                        >
                            {{ $t('absences:field.person') }}
                        </th>
                        <th
                            v-for="m in months"
                            :key="m.month"
                            scope="col"
                            class="border-s p-0 text-center font-medium tabular-nums"
                        >
                            <Link
                                :href="link(m.month, 'month')"
                                class="flex min-h-10 items-center justify-center px-1 underline-offset-4 hover:underline"
                                :data-test="`open-${m.month}`"
                                >{{ formatMonth(m.month) }}</Link
                            >
                        </th>
                    </tr>
                    <tr class="border-t text-foreground" data-test="fewest">
                        <th
                            scope="row"
                            class="sticky start-0 z-10 w-24 max-w-24 bg-muted px-2 py-2 text-start font-medium sm:w-40 sm:max-w-40"
                        >
                            {{ $t('absences:team.fewest') }}
                        </th>
                        <td
                            v-for="m in months"
                            :key="m.month"
                            class="border-s px-1 text-center tabular-nums"
                            :class="
                                fewest.get(m.month)
                                    ? shade(fewest.get(m.month)!)
                                    : ''
                            "
                            :title="
                                fewest.get(m.month)
                                    ? `${formatDay(fewest.get(m.month)!.date)}: ${there(fewest.get(m.month)!)}`
                                    : undefined
                            "
                        >
                            <template v-if="fewest.get(m.month)"
                                ><span aria-hidden="true">{{
                                    formatPlain(
                                        (fewest.get(m.month)!.planned -
                                            fewest.get(m.month)!.there) /
                                            2,
                                    )
                                }}</span
                                ><span class="sr-only"
                                    >{{ formatDay(fewest.get(m.month)!.date) }}:
                                    {{ there(fewest.get(m.month)!) }}</span
                                ></template
                            >
                        </td>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="p in people" :key="p.id" class="border-t">
                        <th
                            scope="row"
                            class="sticky start-0 z-10 w-24 max-w-24 truncate bg-background px-2 py-2 text-start font-normal sm:w-40 sm:max-w-40"
                            :title="p.name"
                        >
                            <bdi>{{ p.name }}</bdi>
                        </th>
                        <td
                            v-for="m in p.months ?? []"
                            :key="m.month"
                            class="h-9 border-s px-1 text-center tabular-nums"
                            :title="monthLabel(m) || undefined"
                            :data-test="`year-${p.id}-${m.month}`"
                        >
                            <template v-if="monthLabel(m)"
                                ><span aria-hidden="true"
                                    ><template v-if="sum(m) > 0">{{
                                        formatPlain(sum(m) / 2)
                                    }}</template
                                    ><span
                                        v-if="sorts(m.elsewhere).length"
                                        class="ms-1 text-xs text-muted-foreground"
                                        >({{
                                            formatPlain(total(m.elsewhere) / 2)
                                        }})</span
                                    ><span
                                        v-if="m.minutes"
                                        class="ms-1 text-xs whitespace-nowrap"
                                        >{{ hoursText(m.minutes) }}</span
                                    ><span
                                        v-if="m.waiting > 0"
                                        class="ms-1 rounded-sm border border-dashed border-primary px-1"
                                        >{{ formatPlain(m.waiting / 2) }}</span
                                    ><span
                                        v-if="m.waiting_minutes"
                                        class="ms-1 rounded-sm border border-dashed border-primary px-1 text-xs whitespace-nowrap"
                                        >{{
                                            hoursText(m.waiting_minutes)
                                        }}</span
                                    ></span
                                ><span class="sr-only">{{
                                    monthLabel(m)
                                }}</span></template
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </ScrollCue>
        <ScrollCue v-else reveal="[data-today]">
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
                            class="sticky start-0 z-10 w-24 max-w-24 bg-muted px-2 py-2 text-start font-medium sm:w-40 sm:max-w-40"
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
                    <tr class="border-t text-foreground" data-test="there">
                        <th
                            scope="row"
                            class="sticky start-0 z-10 w-24 max-w-24 bg-muted px-2 py-2 text-start font-medium sm:w-40 sm:max-w-40"
                        >
                            {{ $t('absences:team.there') }}
                        </th>
                        <td
                            v-for="day in days"
                            :key="day.date"
                            class="border-s text-center text-xs tabular-nums"
                            :class="shade(day)"
                            :title="there(day)"
                        >
                            <span v-if="day.planned > 0" aria-hidden="true">{{
                                formatPlain(day.there / 2)
                            }}</span><span class="sr-only">{{
                                there(day)
                            }}</span>
                        </td>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="p in people" :key="p.id" class="border-t">
                        <th
                            scope="row"
                            class="sticky start-0 z-10 w-24 max-w-24 truncate bg-background px-2 py-2 text-start font-normal sm:w-40 sm:max-w-40"
                            :title="p.name"
                        >
                            <bdi>{{ p.name }}</bdi>
                            <span
                                v-if="p.hours"
                                class="block truncate text-xs text-muted-foreground"
                                :title="hoursOf(p.hours)"
                                data-test="team-hours"
                                ><span aria-hidden="true">{{
                                    hoursText(p.hours.free)
                                }}</span
                                ><span v-if="p.hours.assumed" aria-hidden="true"
                                    >*</span
                                ><span class="sr-only">{{
                                    hoursOf(p.hours)
                                }}</span></span
                            >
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
                                        a.minutes
                                            ? 'w-1/4'
                                            : a.half
                                              ? 'w-1/2'
                                              : 'w-full',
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
        <p
            v-if="people.some((p) => p.hours?.assumed)"
            class="text-sm text-muted-foreground"
            data-test="team-assumed"
        >
            * {{ $t('absences:team.hours_assumed') }}
        </p>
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
        <p v-if="chosen?.deputy" class="text-sm sm:col-span-2">
            {{ $t('absences:deputy.end_hint') }}
            <Button
                type="button"
                size="sm"
                variant="secondary"
                class="ms-2"
                data-test="end-deputy"
                @click="endDeputy"
                >{{ $t('absences:deputy.end') }}</Button
            >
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
