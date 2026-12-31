<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import ProjectListTabs from '../components/ProjectListTabs.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ChevronDown, ChevronUp } from '@lucide/vue';
import { computed, ref } from 'vue';
import PortfolioController from '@/actions/Modules/Projects/Http/PortfolioController';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import Heading from '@/components/Heading.vue';
import ScrollCue from '@/components/ScrollCue.vue';
import SavedViews from '@/components/SavedViews.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import type { Address, SavedViewsBar } from '@/types/savedViews';
import { formatHours } from '@/lib/hours';
import HealthBadge from '../components/HealthBadge.vue';
import HealthReasons from '../components/HealthReasons.vue';
import { fieldText } from '../customFields';
import { byOther } from '../health';
import { nextDirection } from '../portfolio';
import type { SortDirection } from '../portfolio';
import type { CustomField, PortfolioGroup } from '../types';

const props = defineProps<{
    status: string | null;
    group: string | null;
    sort: string;
    dir: SortDirection;
    /** The exact matches asked for on own fields, by field id. */
    filters: Record<string, string>;
    limit: number;
    truncated: boolean;
    /** The own fields marked "in list" that the user may see. */
    columns: CustomField[];
    groups: PortfolioGroup[];
    statuses: string[];
    /** Every own field the user may see, for the filter. */
    fields: CustomField[];
    canEdit: boolean;
    /** Null for who may see no project. */
    saved?: SavedViewsBar | null;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('projects:title'), href: ProjectController.index() },
            {
                title: t('projects:portfolio.title'),
                href: PortfolioController.index(),
            },
        ],
    }),
});

const filtering = ref<Record<string, string>>(
    Object.fromEntries(
        props.fields.map((f) => [f.id, props.filters[f.id] ?? '']),
    ),
);
const filtered = computed(() => Object.keys(props.filters).length > 0);
/** What is shown now, without the usual order. */
const address = computed((): Address => ({
    ...(props.status ? { status: props.status } : {}),
    ...(props.group ? { group: props.group } : {}),
    ...(props.sort === 'name' && props.dir === 'asc'
        ? {}
        : { sort: props.sort, dir: props.dir }),
    ...(filtered.value ? { field: props.filters } : {}),
}));

// The budget is a column only when it is shown for at least one project.
const showBudget = computed(() =>
    props.groups.some((g) => g.rows.some((r) => r.budget_used !== undefined)),
);
// Health follows from the budget, so it is a column under the same condition (BL-124).
const showHealth = computed(() =>
    props.groups.some((g) => g.rows.some((r) => r.health !== undefined)),
);
/** On a tablet these stand under the name, so the table fits. */
const UNDER = ['number', 'company'];
const cols = computed(() => [
    ...[
        'number',
        'name',
        'company',
        'lead',
        'status',
        ...(showHealth.value ? ['health'] : []),
    ].map((key) => ({
        key,
        label: t(
            key === 'lead'
                ? 'projects:portfolio.lead'
                : `projects:field.${key}`,
        ),
    })),
    ...(showBudget.value
        ? [
              {
                  key: 'budget_used',
                  label: t('projects:portfolio.budget_used'),
              },
          ]
        : []),
    { key: 'planned', label: t('projects:field.planned_hours') },
    { key: 'booked', label: t('projects:portfolio.booked') },
    { key: 'milestone', label: t('projects:portfolio.milestone') },
    ...props.columns.map((f) => ({ key: `field.${f.id}`, label: f.name })),
]);

/** The page with some of the choices changed; the others stay. */
type Query = Record<string, string | Record<string, string> | null>;

function link(change: Query) {
    const query: Query = {
        status: props.status,
        group: props.group,
        sort: props.sort,
        dir: props.dir,
        ...(filtered.value ? { field: props.filters } : {}),
        // The view that was opened, so that it can be changed.
        saved: props.saved?.opened ?? null,
        ...change,
    };

    return PortfolioController.index({
        query: Object.fromEntries(
            Object.entries(query).filter(([, v]) => v !== null),
        ),
    });
}

function applyFilter(): void {
    const field = Object.fromEntries(
        Object.entries(filtering.value).filter(([, value]) => value !== ''),
    );

    router.get(
        PortfolioController.index.url(),
        {
            ...(props.status ? { status: props.status } : {}),
            ...(props.group ? { group: props.group } : {}),
            sort: props.sort,
            dir: props.dir,
            ...(Object.keys(field).length ? { field } : {}),
            ...(props.saved?.opened ? { saved: props.saved.opened } : {}),
        },
        { preserveState: true },
    );
}

function groupLabel(group: PortfolioGroup): string {
    if (props.group === 'status') {
        return t(`projects:status.${group.key}`);
    }

    return (
        group.label ||
        (props.group === 'lead' ? t('projects:portfolio.no_lead') : '')
    );
}

function ariaSort(key: string): 'ascending' | 'descending' | 'none' {
    return props.sort !== key
        ? 'none'
        : props.dir === 'asc'
          ? 'ascending'
          : 'descending';
}
</script>

<template>
    <Head :title="$t('projects:portfolio.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('projects:title')"
            :description="$t('projects:portfolio.description')"
        />
        <ProjectListTabs current="portfolio" :can-edit="canEdit" />
        <SavedViews v-if="saved" :saved="saved" :address="address" />

        <div class="flex flex-wrap gap-2">
            <Button
                v-for="s in [null, ...statuses]"
                :key="s ?? 'all'"
                as-child
                class="shadow-none"
                :variant="s === status ? 'secondary' : 'outline'"
            >
                <Link
                    :href="link({ status: s })"
                    :aria-current="s === status ? 'page' : undefined"
                    data-test="status"
                    >{{
                        s === null
                            ? $t('projects:portfolio.all')
                            : $t(`projects:status.${s}`)
                    }}</Link
                >
            </Button>
        </div>

        <div
            class="flex flex-wrap items-center gap-2"
            role="group"
            :aria-label="$t('projects:portfolio.group')"
        >
            <span class="text-sm text-muted-foreground">{{
                $t('projects:portfolio.group')
            }}</span>
            <Button
                v-for="g in [null, 'customer', 'lead', 'status']"
                :key="g ?? 'none'"
                as-child
                size="sm"
                class="shadow-none"
                :variant="g === group ? 'secondary' : 'outline'"
            >
                <Link
                    :href="link({ group: g })"
                    :aria-current="g === group ? 'page' : undefined"
                    :data-test="`group-${g ?? 'none'}`"
                    >{{ $t(`projects:portfolio.group_${g ?? 'none'}`) }}</Link
                >
            </Button>
        </div>

        <form
            v-if="fields.length > 0"
            class="flex flex-wrap items-end gap-3"
            :aria-label="$t('projects:fields.filter')"
            data-test="field-filter"
            @submit.prevent="applyFilter"
        >
            <template v-for="field in fields" :key="field.id">
                <SelectField
                    v-if="field.type === 'select'"
                    v-model="filtering[field.id]"
                    :name="`field.${field.id}`"
                    :label="field.name"
                    :errors="{}"
                    :options="[
                        { value: '', text: $t('projects:fields.any') },
                        ...field.options.map((value) => ({
                            value,
                            text: value,
                        })),
                    ]"
                />
                <TextField
                    v-else
                    v-model="filtering[field.id]"
                    :name="`field.${field.id}`"
                    :type="field.type === 'date' ? 'date' : 'text'"
                    :decimal="field.type === 'number'"
                    :label="field.name"
                    :maxlength="255"
                    :errors="{}"
                />
            </template>
            <Button
                type="submit"
                variant="secondary"
                data-test="apply-filter"
                >{{ $t('projects:fields.apply') }}</Button
            >
            <Button v-if="filtered" as-child variant="ghost"
                ><Link :href="link({ field: null })" data-test="clear-filter">{{
                    $t('projects:fields.reset')
                }}</Link></Button
            >
        </form>

        <p v-if="truncated" class="text-sm text-muted-foreground" role="status">
            {{ $t('projects:portfolio.truncated', { limit }) }}
        </p>

        <p v-if="groups.length === 0" class="text-muted-foreground">
            {{ $t('projects:empty') }}
        </p>
        <ScrollCue v-else>
            <table class="w-full text-sm" data-test="portfolio">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="col in cols"
                            :key="col.key"
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                            :class="[
                                UNDER.includes(col.key) && 'max-xl:hidden',
                                col.key === 'name' &&
                                    'sticky start-0 z-10 min-w-40 bg-muted',
                            ]"
                            :aria-sort="ariaSort(col.key)"
                            dir="auto"
                        >
                            <Link
                                :href="
                                    link({
                                        sort: col.key,
                                        dir: nextDirection(sort, dir, col.key),
                                    })
                                "
                                class="inline-flex min-h-6 items-center gap-1 underline-offset-4 hover:underline pointer-coarse:min-h-10"
                                :data-test="`sort-${col.key}`"
                            >
                                {{ col.label }}
                                <ChevronUp
                                    v-if="sort === col.key && dir === 'asc'"
                                    class="size-3"
                                />
                                <ChevronDown
                                    v-else-if="sort === col.key"
                                    class="size-3"
                                />
                            </Link>
                            <template v-if="col.key === 'name'">
                                <Link
                                    v-for="under in cols.filter((c) =>
                                        UNDER.includes(c.key),
                                    )"
                                    :key="under.key"
                                    :href="
                                        link({
                                            sort: under.key,
                                            dir: nextDirection(
                                                sort,
                                                dir,
                                                under.key,
                                            ),
                                        })
                                    "
                                    class="flex min-h-6 items-center gap-1 text-sm font-normal underline-offset-4 hover:underline xl:hidden pointer-coarse:min-h-10"
                                    :data-test="`sort-${under.key}-narrow`"
                                >
                                    {{ under.label }}
                                    <ChevronUp
                                        v-if="
                                            sort === under.key && dir === 'asc'
                                        "
                                        class="size-3"
                                    />
                                    <ChevronDown
                                        v-else-if="sort === under.key"
                                        class="size-3"
                                    />
                                </Link>
                            </template>
                        </th>
                    </tr>
                </thead>
                <tbody
                    v-for="g in groups"
                    :key="g.key ?? 'none'"
                    data-test="group"
                >
                    <tr v-if="group" class="border-t bg-muted/30">
                        <th
                            :colspan="cols.length"
                            scope="colgroup"
                            class="px-4 py-2 text-start font-semibold"
                            dir="auto"
                        >
                            <bdi>{{ groupLabel(g) }}</bdi>
                        </th>
                    </tr>
                    <tr
                        v-for="row in g.rows"
                        :key="row.id"
                        class="border-t"
                        data-test="project"
                    >
                        <template v-for="col in cols" :key="col.key">
                            <td
                                v-if="col.key === 'number'"
                                class="px-4 py-3 max-xl:hidden"
                            >
                                <bdi class="font-mono text-xs">{{
                                    row.number
                                }}</bdi>
                            </td>
                            <td
                                v-else-if="col.key === 'name'"
                                class="sticky start-0 z-10 max-w-64 min-w-40 bg-background px-4 py-3 font-medium"
                            >
                                <Link
                                    :href="ProjectController.show(row.id)"
                                    class="text-link underline-offset-4 hover:underline"
                                    dir="auto"
                                    >{{ row.name }}</Link
                                >
                                <bdi
                                    class="block font-mono text-xs font-normal text-muted-foreground xl:hidden"
                                    >{{ row.number }}</bdi
                                >
                                <bdi
                                    class="block truncate text-xs font-normal text-muted-foreground xl:hidden"
                                    >{{ row.company }}</bdi
                                >
                            </td>
                            <td
                                v-else-if="col.key === 'company'"
                                class="max-w-56 truncate px-4 py-3 max-xl:hidden"
                            >
                                <bdi>{{ row.company }}</bdi>
                            </td>
                            <td
                                v-else-if="col.key === 'lead'"
                                class="px-4 py-3"
                            >
                                <bdi v-if="row.lead">{{ row.lead.name }}</bdi>
                                <span v-else class="text-muted-foreground">{{
                                    $t('projects:portfolio.unassigned')
                                }}</span>
                            </td>
                            <td
                                v-else-if="col.key === 'status'"
                                class="px-4 py-3"
                            >
                                {{ $t(`projects:status.${row.status}`) }}
                            </td>
                            <td
                                v-else-if="col.key === 'health'"
                                class="px-4 py-3"
                            >
                                <HealthBadge
                                    v-if="row.health"
                                    :health="row.health"
                                    :other="byOther(row.health_reasons)"
                                />
                                <HealthReasons
                                    class="mt-1"
                                    :reasons="row.health_reasons ?? []"
                                    :unknown="row.health_unknown"
                                />
                            </td>
                            <td
                                v-else-if="col.key === 'budget_used'"
                                class="px-4 py-3 tabular-nums"
                            >
                                <template v-if="row.budget_used != null">{{
                                    $t('projects:portfolio.percent', {
                                        percent: row.budget_used,
                                    })
                                }}</template>
                            </td>
                            <td
                                v-else-if="col.key === 'planned'"
                                class="px-4 py-3 tabular-nums"
                            >
                                <template v-if="row.planned_minutes">{{
                                    formatHours(row.planned_minutes)
                                }}</template>
                                <span v-else class="text-muted-foreground">{{
                                    $t('projects:portfolio.not_planned')
                                }}</span>
                            </td>
                            <td
                                v-else-if="col.key === 'booked'"
                                class="px-4 py-3 tabular-nums"
                            >
                                {{ formatHours(row.booked_minutes) }}
                            </td>
                            <td
                                v-else-if="col.key === 'milestone'"
                                class="px-4 py-3"
                            >
                                <template v-if="row.milestone"
                                    ><bdi dir="auto">{{
                                        row.milestone.name
                                    }}</bdi>
                                    <span
                                        class="text-muted-foreground tabular-nums"
                                        ><bdi>{{
                                            formatDay(row.milestone.due_date)
                                        }}</bdi></span
                                    ></template
                                >
                                <span v-else class="text-muted-foreground">{{
                                    $t('projects:portfolio.no_milestone')
                                }}</span>
                            </td>
                            <td v-else class="px-4 py-3">
                                <bdi>{{
                                    fieldText(
                                        columns.find(
                                            (f) => `field.${f.id}` === col.key,
                                        ) as CustomField,
                                        row.fields,
                                    )
                                }}</bdi>
                            </td>
                        </template>
                    </tr>
                    <tr
                        class="border-t bg-muted/50 font-medium"
                        data-test="sum"
                    >
                        <template v-for="col in cols" :key="col.key">
                            <th
                                v-if="col.key === 'name'"
                                scope="row"
                                class="sticky start-0 z-10 bg-muted px-4 py-3 text-start whitespace-nowrap"
                            >
                                {{ $t('projects:portfolio.sum') }},
                                {{
                                    $t('projects:portfolio.count', {
                                        count: g.sum.projects,
                                    })
                                }}
                            </th>
                            <td
                                v-else-if="
                                    col.key === 'budget_used' &&
                                    g.sum.budget_used !== undefined
                                "
                                class="px-4 py-3 tabular-nums"
                            >
                                {{
                                    $t('projects:portfolio.percent', {
                                        percent: g.sum.budget_used,
                                    })
                                }}
                            </td>
                            <td
                                v-else-if="
                                    col.key === 'planned' &&
                                    g.sum.planned_minutes > 0
                                "
                                class="px-4 py-3 tabular-nums"
                            >
                                {{ formatHours(g.sum.planned_minutes) }}
                            </td>
                            <td
                                v-else-if="col.key === 'booked'"
                                class="px-4 py-3 tabular-nums"
                            >
                                {{ formatHours(g.sum.booked_minutes) }}
                            </td>
                            <td
                                v-else
                                class="px-4 py-3"
                                :class="
                                    UNDER.includes(col.key) && 'max-xl:hidden'
                                "
                            ></td>
                        </template>
                    </tr>
                </tbody>
            </table>
        </ScrollCue>
    </div>
</template>
