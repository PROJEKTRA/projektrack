<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import AllocationController from '@/actions/Modules/Planning/Http/AllocationController';
import CapacityController from '@/actions/Modules/Planning/Http/CapacityController';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import { Button } from '@/components/ui/button';
import { formatDay, formatMonth, formatPlain } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import LoadCell from '../components/LoadCell.vue';
import { shift } from '../load';
import type { Cell } from '../load';

/** S-1925: hours people have against hours planned for them, by week or by month. */
type Named = { id: string; name: string };
type Total = {
    available_minutes: number | null;
    planned_minutes: number;
    tentative_minutes: number;
    percent: number | null;
    people_over: number | null;
};

const props = defineProps<{
    scale: 'weeks' | 'months';
    tentative: boolean;
    step: 'own' | 'teams' | 'people';
    least: number;
    periods: { from: string; to: string }[];
    people: (Named & { shown: boolean; assumed: boolean; periods: Cell[] })[];
    more: boolean;
    total: Total[] | null;
    groups: {
        department: Named | null;
        periods: { state: 'known' | 'few'; percent?: number | null }[];
    }[];
    open: { person: Named | null; periods: number[] }[];
    choices: { departments: Named[]; projects: Named[]; roles: Named[] };
    chosen: {
        department: string | null;
        project: string | null;
        role: string | null;
    };
    from: string | null;
    today: string;
    /** Whether the person may change whose figures the company shows. */
    canChoose: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('planning:capacity.title'),
                href: CapacityController.index(),
            },
        ],
    }),
});

const first = computed(() => props.periods[0]?.from ?? props.today);
const nothing = computed(
    () =>
        props.open.length === 0 &&
        props.people.every((p) =>
            p.periods.every((cell) => cell.planned_minutes === 0),
        ),
);
const hidden = computed(() => props.people.some((p) => !p.shown));
const assumed = computed(() => props.people.some((p) => p.assumed));
const count = computed(() => (props.scale === 'weeks' ? 13 : 12));

function go(change: Record<string, string | null>): void {
    const query: Record<string, string | null> = {
        scale: props.scale === 'weeks' ? null : props.scale,
        from: props.from,
        tentative: props.tentative ? null : '0',
        ...props.chosen,
        ...change,
    };
    router.get(
        CapacityController.index.url(),
        Object.fromEntries(
            Object.entries(query).filter(([, value]) => value !== null),
        ) as Record<string, string>,
        { preserveScroll: true, preserveState: true },
    );
}

const options = (list: Named[], all: string) => [
    { value: '', text: t(all) },
    ...list.map((one) => ({ value: one.id, text: one.name })),
];
const heading = (period: { from: string }) =>
    props.scale === 'weeks'
        ? formatDay(period.from)
        : formatMonth(period.from.slice(0, 7));
const percent = (value: number | null | undefined) =>
    value == null
        ? t('planning:capacity.not_known')
        : t('planning:capacity.percent', { percent: formatPlain(value) });
</script>

<template>
    <Head :title="$t('planning:capacity.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('planning:capacity.title')"
            :description="$t('planning:capacity.description')"
            about="capacity"
        />

        <div class="flex flex-wrap items-end gap-3">
            <SelectField
                class="min-w-36"
                :model-value="scale"
                name="scale"
                :label="$t('planning:capacity.scale')"
                :errors="{}"
                :options="[
                    { value: 'weeks', text: t('planning:capacity.weeks') },
                    { value: 'months', text: t('planning:capacity.months') },
                ]"
                @update:model-value="
                    go({ scale: $event === 'months' ? 'months' : null })
                "
            />
            <SelectField
                v-if="choices.departments.length > 0"
                class="max-w-60 min-w-40"
                :model-value="chosen.department ?? ''"
                name="department"
                :label="$t('planning:capacity.department')"
                :errors="{}"
                :options="options(choices.departments, 'planning:capacity.all')"
                @update:model-value="go({ department: $event || null })"
            />
            <SelectField
                v-if="choices.projects.length > 0"
                class="max-w-60 min-w-40"
                :model-value="chosen.project ?? ''"
                name="project"
                :label="$t('planning:capacity.project')"
                :errors="{}"
                :options="options(choices.projects, 'planning:capacity.all')"
                @update:model-value="go({ project: $event || null })"
            />
            <SelectField
                v-if="choices.roles.length > 0"
                class="max-w-60 min-w-40"
                :model-value="chosen.role ?? ''"
                name="role"
                :label="$t('planning:capacity.role')"
                :errors="{}"
                :options="options(choices.roles, 'planning:capacity.all')"
                @update:model-value="go({ role: $event || null })"
            />
            <label class="flex items-center gap-2 pb-2 text-sm">
                <input
                    type="checkbox"
                    :checked="tentative"
                    data-test="tentative"
                    @change="
                        go({
                            tentative: ($event.target as HTMLInputElement)
                                .checked
                                ? null
                                : '0',
                        })
                    "
                />
                {{ $t('planning:capacity.with_tentative') }}
            </label>
        </div>

        <div class="flex flex-wrap gap-2">
            <Button
                size="sm"
                variant="outline"
                data-test="before"
                @click="go({ from: shift(first, scale, -count) })"
                >{{ $t('planning:capacity.before') }}</Button
            >
            <Button
                v-if="from !== null"
                size="sm"
                variant="outline"
                data-test="now"
                @click="go({ from: null })"
                >{{ $t('planning:capacity.now') }}</Button
            >
            <Button
                size="sm"
                variant="outline"
                data-test="after"
                @click="go({ from: shift(first, scale, count) })"
                >{{ $t('planning:capacity.after') }}</Button
            >
            <Button v-if="chosen.project" as-child size="sm" data-test="to-plan"
                ><Link :href="AllocationController.show(chosen.project)">{{
                    $t('planning:capacity.to_plan')
                }}</Link></Button
            >
        </div>

        <p v-if="people.length === 0" class="text-sm" data-test="nobody">
            {{ $t('planning:capacity.nobody') }}
        </p>
        <template v-else>
            <p
                v-if="nothing"
                class="rounded-card border bg-card p-4 text-sm"
                data-test="nothing-planned"
            >
                {{ $t('planning:capacity.nothing') }}
            </p>
            <p
                v-if="hidden"
                class="rounded-card border bg-card p-4 text-sm"
                data-test="hidden-people"
            >
                {{ $t('planning:capacity.hidden') }}
                <Link
                    v-if="canChoose"
                    href="/timesheets/privacy"
                    class="underline underline-offset-4"
                    >{{ $t('planning:capacity.hidden_link') }}</Link
                >
            </p>
            <p v-if="more" class="text-sm" data-test="more">
                {{ $t('planning:capacity.more', { n: people.length }) }}
            </p>

            <div
                class="relative overflow-x-auto rounded-lg border"
                tabindex="0"
                role="region"
                :aria-label="$t('planning:capacity.title')"
            >
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th
                                scope="col"
                                class="sticky start-0 z-10 bg-muted p-3 text-start"
                            >
                                {{ $t('planning:capacity.person') }}
                            </th>
                            <th
                                v-for="period in periods"
                                :key="period.from"
                                scope="col"
                                class="min-w-36 p-3 text-start"
                                :aria-current="
                                    period.from <= today && today <= period.to
                                        ? 'date'
                                        : undefined
                                "
                            >
                                <bdi>{{ heading(period) }}</bdi>
                                <span
                                    v-if="
                                        period.from <= today &&
                                        today <= period.to
                                    "
                                    class="block text-xs font-normal"
                                    >{{ $t('planning:capacity.current') }}</span
                                >
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-if="total"
                            class="border-t bg-muted/30 align-top"
                            data-test="total"
                        >
                            <th
                                scope="row"
                                class="sticky start-0 z-10 bg-muted p-3 text-start font-medium"
                            >
                                {{ $t('planning:capacity.total') }}
                            </th>
                            <td v-for="(cell, i) in total" :key="i" class="p-3">
                                <LoadCell :cell />
                                <span
                                    v-if="cell.people_over"
                                    class="mt-1 block text-xs font-medium"
                                    data-test="people-over"
                                    >{{
                                        $t('planning:capacity.people_over', {
                                            n: cell.people_over,
                                        })
                                    }}</span
                                >
                            </td>
                        </tr>
                        <tr
                            v-for="group in groups"
                            :key="group.department?.id ?? 'company'"
                            class="border-t bg-muted/30 align-top"
                            data-test="group"
                        >
                            <th
                                scope="row"
                                class="sticky start-0 z-10 bg-muted p-3 text-start font-medium"
                            >
                                <bdi>{{
                                    group.department?.name ??
                                    $t('planning:capacity.company')
                                }}</bdi>
                            </th>
                            <td
                                v-for="(cell, i) in group.periods"
                                :key="i"
                                class="p-3"
                            >
                                <bdi>{{
                                    cell.state === 'few'
                                        ? $t('planning:capacity.few')
                                        : $t('planning:capacity.about', {
                                              percent: percent(cell.percent),
                                          })
                                }}</bdi>
                            </td>
                        </tr>
                        <tr
                            v-for="person in people"
                            :key="person.id"
                            class="border-t align-top"
                            data-test="person"
                        >
                            <th
                                scope="row"
                                class="sticky start-0 z-10 bg-background p-3 text-start font-medium"
                            >
                                <bdi>{{ person.name }}</bdi>
                                <span
                                    v-if="person.assumed"
                                    class="block text-xs font-normal text-muted-foreground"
                                    >{{ $t('planning:capacity.assumed') }}</span
                                >
                            </th>
                            <td
                                v-for="(cell, i) in person.periods"
                                :key="i"
                                class="p-3"
                                data-test="cell"
                            >
                                <LoadCell :cell />
                            </td>
                        </tr>
                        <tr
                            v-for="row in open"
                            :key="row.person?.id ?? 'nobody'"
                            class="border-t align-top"
                            data-test="open-work"
                        >
                            <th
                                scope="row"
                                class="sticky start-0 z-10 bg-background p-3 text-start font-medium"
                            >
                                {{ $t('planning:capacity.open') }}
                                <s v-if="row.person" class="block font-normal"
                                    ><bdi>{{ row.person.name }}</bdi></s
                                >
                            </th>
                            <td
                                v-for="(minutes, i) in row.periods"
                                :key="i"
                                class="p-3"
                            >
                                <bdi v-if="minutes > 0">{{
                                    $t('planning:capacity.open_hours', {
                                        hours: formatHours(minutes),
                                    })
                                }}</bdi>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="flex flex-wrap gap-4 text-sm text-muted-foreground">
                <span class="flex items-center gap-2"
                    ><span
                        class="size-3 rounded-sm bg-[#257de0] dark:bg-[#338ced]"
                        aria-hidden="true"
                    />{{ $t('planning:capacity.firm_part') }}</span
                >
                <span class="flex items-center gap-2"
                    ><span
                        class="size-3 rounded-sm bg-[#f47230] dark:bg-[#e76624]"
                        aria-hidden="true"
                    />{{ $t('planning:capacity.tentative_part') }}</span
                >
                <span class="flex items-center gap-2"
                    ><span
                        class="h-3 w-0.5 bg-foreground"
                        aria-hidden="true"
                    />{{ $t('planning:capacity.available_part') }}</span
                >
            </p>
            <p class="text-sm text-muted-foreground">
                {{ $t('planning:capacity.how') }}
                <template v-if="assumed">{{
                    $t('planning:capacity.assumed_how')
                }}</template>
                <template v-if="groups.length > 0">{{
                    $t('planning:capacity.groups_how', { least })
                }}</template>
            </p>
        </template>
    </div>
</template>
