<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ListTodo } from '@lucide/vue';
import { computed, reactive, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import FieldController from '@/actions/Modules/Work/Http/FieldController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import SearchController from '@/actions/Modules/Work/Http/SearchController';
import SettingsController from '@/actions/Modules/Work/Http/SettingsController';
import EmptyState from '@/components/EmptyState.vue';
import GanttChart from '@/components/GanttChart.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { t } from '@/i18n/strings';
import type { PlanItem, Zoom } from '@/lib/gantt';
import { useShortcuts } from '@/lib/shortcuts';
import BulkDialog from '../components/BulkDialog.vue';
import FilterBar from '../components/FilterBar.vue';
import PqlInput from '../components/PqlInput.vue';
import ProjectTabs from '../components/ProjectTabs.vue';
import QuickAdd from '../components/QuickAdd.vue';
import ShortcutHelp from '../components/ShortcutHelp.vue';
import TaskBoard from '../components/TaskBoard.vue';
import TaskPanel from '../components/TaskPanel.vue';
import TaskCalendar from '../components/TaskCalendar.vue';
import TaskDialog from '../components/TaskDialog.vue';
import TaskTable from '../components/TaskTable.vue';
import { useListColumns } from '../display';
import type { Kept, Named, Options, Project, Row, Opened } from '../types';

const props = defineProps<{
    projects: Named[];
    project: Project | null;
    creatable: string[];
    newProject?: {
        companies: { value: string; text: string }[];
        currency: string;
    } | null;
    editable: string[];
    bulk: boolean;
    kept: Kept[];
    pqlError: string | null;
    filters: Record<string, string>;
    issues: Row[];
    page: number;
    pages: number;
    total: number;
    options: Options | null;
    /** "" for the list, else calendar or timeline. */
    view: string;
    moves?: Record<string, Record<string, string>> | null;
    month: string;
    today: string;
    /** The task shown beside the list ("?task="). */
    opened?: Opened | null;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('work:title'), href: IssueController.index() },
        ],
    }),
});

const rights = computed(() => usePage().props.auth.permissions ?? []);
const filter = reactive({
    q: props.filters.q ?? '',
    project: props.filters.project ?? '',
    state: props.filters.state ?? '',
    assignee: props.filters.assignee ?? '',
    type: props.filters.type ?? '',
    label: props.filters.label ?? '',
    sprint: props.filters.sprint ?? '',
    priority: props.filters.priority ?? '',
    sort: props.filters.sort ?? '',
    dir: props.filters.dir ?? '',
    due:
        props.filters.due ??
        (props.filters.due_from || props.filters.due_to ? 'range' : ''),
    due_from: props.filters.due_from ?? '',
    due_to: props.filters.due_to ?? '',
    created:
        props.filters.created_from || props.filters.created_to ? 'range' : '',
    created_from: props.filters.created_from ?? '',
    created_to: props.filters.created_to ?? '',
    updated:
        props.filters.updated_from || props.filters.updated_to ? 'range' : '',
    updated_from: props.filters.updated_from ?? '',
    updated_to: props.filters.updated_to ?? '',
    reporter: props.filters.reporter ?? '',
});
const creating = ref(false);
const draft = ref('');

// On a phone the nine narrower filters wait behind one button; it says how many are set.
const moreFilters = ref(false);
const setFilters = computed(
    () =>
        [
            'assignee',
            'reporter',
            'priority',
            'due',
            'created',
            'updated',
            'type',
            'sprint',
            'label',
            'sort',
        ].filter((key) => filter[key as keyof typeof filter] !== '').length,
);

/** The quick line could not do it alone: the dialog asks for the rest. */
function more(title: string): void {
    draft.value = title;
    creating.value = true;
}

watch(creating, (now) => {
    if (!now) {
        draft.value = '';
    }
});
const creatable = computed(() =>
    props.projects.filter((p) => props.creatable.includes(p.id)),
);
// Who may start a project can start a task before the first one.
const canCreate = computed(
    () => creatable.value.length > 0 || Boolean(props.newProject),
);

// An order the query gives comes first; without one the headers sort as they do for the fields.
const ordered = computed(() => /\border\s+by\b/i.test(props.filters.pql ?? ''));

// Either the fields or the query language narrows the list.
const language = ref((props.filters.pql ?? '') !== '');
const pql = ref(props.filters.pql ?? '');
const selected = ref<string[]>([]);
const changing = ref(false);
const { hidden: own, show: showOwn } = useListColumns();
const COLUMNS = ['project', 'status', 'priority', 'assignee', 'due_date'];
// A list of one project has no column for it.
const hideable = computed(() =>
    COLUMNS.filter((c) => c !== 'project' || !props.project),
);
// The columns of a kept view are in the address; what the person chose for themselves stays aside.
const columns = ref(props.filters.columns ?? '');
const hidden = computed(() =>
    columns.value === ''
        ? own.value
        : COLUMNS.filter((c) => !columns.value.split(',').includes(c)),
);
const shown = (gone: string[]) =>
    ['title', ...COLUMNS.filter((c) => !gone.includes(c))].join(',');

function show(column: string, on: boolean): void {
    if (columns.value === '') {
        showOwn(column, on);
    } else {
        const gone = hidden.value.filter((c) => c !== column);
        columns.value = shown(on ? gone : [...gone, column]);
        search();
    }
}

/** What a kept view remembers, as the list shows it now. */
const picture = computed(() => ({
    ...Object.fromEntries(
        Object.entries(props.filters).filter(
            ([k]) => !['pql', 'kept', 'columns', 'view'].includes(k),
        ),
    ),
    ...(props.view === ''
        ? { columns: shown(hidden.value) }
        : { view: props.view }),
}));
const plain = computed(
    () =>
        !props.filters.pql &&
        hidden.value.length === 0 &&
        Object.keys(picture.value).join() === 'columns',
);

// Only what is on the page can be chosen.
watch(
    () => props.issues,
    (rows) =>
        (selected.value = selected.value.filter((id) =>
            rows.some((r) => r.id === id),
        )),
);
const oneProject = computed(() => {
    const ids = new Set(
        props.issues
            .filter((r) => selected.value.includes(r.id))
            .map((r) => r.project_id),
    );

    return props.project !== null && ids.size === 1;
});

const view = ref(props.view);
const chart = ref<InstanceType<typeof GanttChart> | null>(null);
const month = ref(props.month);
const zoom = ref<Zoom>('week');

function look(at: string): void {
    view.value = at;
    search();
}

function turn(to: string): void {
    month.value = to;
    search();
}

const bars = computed<PlanItem[]>(() =>
    props.issues.map((r) => ({
        key: r.id,
        type: 'issue',
        id: r.id,
        parent: r.parent_id,
        code: r.key,
        name: r.title,
        start: r.start_date,
        end: r.due_date,
        from: r.start_date ?? r.due_date,
        to: r.due_date ?? r.start_date,
        summary: false,
        done: r.category === 'done',
        people: r.assignee ? [r.assignee.name] : [],
        href: IssueController.show.url(r.id),
        editable: props.editable.includes(r.project_id),
    })),
);

function plan(item: PlanItem, start: string | null, end: string | null): void {
    router.patch(
        IssueController.update.url(item.id),
        {
            start_date: start,
            due_date: end,
            version: props.issues.find((r) => r.id === item.id)?.version,
        },
        {
            preserveScroll: true,
            preserveState: true,
            onError: (e) => void toast.error(Object.values(e)[0] ?? ''),
        },
    );
}

function query(page = 1): Record<string, string> {
    const given = Object.entries(
        language.value
            ? { pql: pql.value.trim(), sort: filter.sort, dir: filter.dir }
            : filter,
    ).filter(([, v]) => v !== '');

    return {
        ...Object.fromEntries(given),
        ...(view.value === '' ? {} : { view: view.value }),
        ...(columns.value === '' ? {} : { columns: columns.value }),
        ...(props.filters.kept ? { kept: props.filters.kept } : {}),
        ...(view.value === 'calendar' ? { month: month.value } : {}),
        ...(page > 1 ? { page: String(page) } : {}),
    };
}

function search(): void {
    router.get(IssueController.index.url(), query(), {
        preserveState: true,
        preserveScroll: true,
    });
}

/** Another choice for the due date drops the two days of a range. */
function rangeChosen(key: 'due' | 'created' | 'updated'): void {
    if (filter[key] !== 'range') {
        Object.assign(filter, { [`${key}_from`]: '', [`${key}_to`]: '' });
    }

    search();
}

function ranged(): void {
    const days = [
        filter.due_from,
        filter.due_to,
        filter.created_from,
        filter.created_to,
        filter.updated_from,
        filter.updated_to,
    ];

    if (days.every((d) => d === '' || d >= '1900')) {
        search();
    }
}

/** A header of the table says what to sort by and which way. */
function sorted(by: string, dir: string): void {
    Object.assign(filter, { sort: by, dir });
    search();
}

/** Types, labels and sprints belong to the project that was chosen before. */
function otherProject(): void {
    Object.assign(filter, { type: '', label: '', sprint: '' });

    if (!['', 'me', 'none'].includes(filter.assignee)) {
        filter.assignee = '';
    }

    if (filter.reporter !== 'me') {
        filter.reporter = '';
    }

    if (filter.project !== '' && filter.sort === 'project') {
        Object.assign(filter, { sort: '', dir: '' });
    }

    search();
}

function change(to: boolean): void {
    language.value = to;

    if (!to && (props.filters.pql ?? '') !== '') {
        search();
    }
}

/** The page starts anew with what was kept; one kept before S-1757 leaves the view as it is. */
function openKept(kept: Kept | null): void {
    router.get(
        IssueController.index.url(),
        kept
            ? {
                  ...(kept.pql === '' ? {} : { pql: kept.pql }),
                  ...(kept.look ??
                      (view.value === '' ? {} : { view: view.value })),
                  kept: kept.id,
              }
            : {},
        { preserveScroll: true },
    );
}

// The task chosen in the list, shown at once while the server sends the rest.
const pending = ref<Row | null>(null);

/**
 * The address says which task is beside the list. A whole visit, not a partial one: only then
 * does a save inside the panel lead back here.
 */
function beside(task: string | null): void {
    const at = new URL(window.location.href);

    if (task) {
        at.searchParams.set('task', task);
    } else {
        at.searchParams.delete('task');
    }

    router.get(
        at.pathname + at.search,
        {},
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            // Not when a newer choice has been made meanwhile.
            onFinish: () => {
                if (!pending.value || pending.value.id === task) {
                    pending.value = null;
                }
            },
        },
    );
}

/**
 * A plain click on a task shows it beside the list; with a modifier it opens as any link.
 * In the capture phase, before the link itself would leave the page.
 */
function peek(event: MouseEvent): void {
    const link = (event.target as HTMLElement).closest<HTMLElement>(
        'a[data-peek]',
    );

    if (
        link &&
        event.button === 0 &&
        !event.ctrlKey &&
        !event.metaKey &&
        !event.shiftKey &&
        !event.altKey
    ) {
        event.preventDefault();
        pending.value =
            props.issues.find((r) => r.id === link.dataset.peek) ?? null;
        beside(link.dataset.peek ?? null);
    }
}

function links(): HTMLElement[] {
    return [...document.querySelectorAll<HTMLElement>('[data-task-link]')];
}

/** The next or the one before, from wherever the focus is. */
function walk(step: number): void {
    const list = links();
    const row = document.activeElement?.closest('tr');
    const at = list.findIndex((l) => row?.contains(l));
    list[
        at < 0
            ? step > 0
                ? 0
                : list.length - 1
            : Math.min(Math.max(at + step, 0), list.length - 1)
    ]?.focus();
}

function choose(): void {
    const row = document.activeElement?.closest('tr');
    const id = props.issues[links().findIndex((l) => row?.contains(l))]?.id;

    if (props.bulk && id) {
        selected.value = selected.value.includes(id)
            ? selected.value.filter((x) => x !== id)
            : [...selected.value, id];
    }
}

/** Rows to walk through: not in the calendar or the timeline, and not in an empty list. */
const inList = () => props.view === '' && props.issues.length > 0;

useShortcuts({
    '/': {
        text: 'work:keys.slash',
        run: () =>
            document
                .querySelector<HTMLElement>('form[role=search] input')
                ?.focus(),
    },
    c: {
        text: 'work:keys.c',
        on: () => canCreate.value,
        run: () => (creating.value = true),
    },
    j: { text: 'work:keys.j', on: inList, run: () => walk(1) },
    k: { text: 'work:keys.k', on: inList, run: () => walk(-1) },
    x: {
        text: 'work:keys.x',
        on: () => props.bulk && inList(),
        run: choose,
    },
});

/** The address of this list with its filters, without the task open beside it. */
function copyLink(): void {
    const at = new URL(window.location.href);
    at.searchParams.delete('task');
    void navigator.clipboard
        ?.writeText(at.href)
        .then(() => toast.success(t('work:share.copied')));
}

const any = (list: { value: string; text: string }[]) => [
    { value: '', text: t('work:filter.any') },
    ...list,
];
const named = (list: Named[]) =>
    list.map((x) => ({ value: x.id, text: x.name }));
</script>

<template>
    <Head :title="$t('work:title')" />

    <div class="space-y-6 px-4 py-6" @click.capture="peek">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('work:title')"
                about="task"
                :description="$t('work:description')"
            />
            <div class="flex flex-wrap gap-2 print:hidden">
                <ShortcutHelp />
                <Button
                    v-if="rights.includes('work.custom_fields.manage')"
                    as-child
                    variant="outline"
                    ><Link :href="FieldController.index()">{{
                        $t('work:fields.title')
                    }}</Link></Button
                >
                <Button
                    v-if="rights.includes('work.issue_types.manage')"
                    as-child
                    variant="outline"
                    ><Link :href="SettingsController.types()">{{
                        $t('work:types.title')
                    }}</Link></Button
                >
                <Button
                    v-if="canCreate"
                    data-test="new-task"
                    @click="creating = true"
                    >{{ $t('work:new') }}</Button
                >
            </div>
        </div>
        <ProjectTabs
            v-if="project"
            class="print:hidden"
            :project="project"
            current="list"
        />
        <div
            class="flex [scrollbar-width:none] gap-1 overflow-x-auto border-b print:hidden"
            role="group"
            :aria-label="$t('work:view')"
        >
            <button
                v-for="v in ['', 'board', 'calendar', 'timeline']"
                :key="v"
                type="button"
                class="-mb-px block rounded-t-md border-b-2 px-3 py-2 text-sm font-medium whitespace-nowrap ring-ring outline-hidden transition-colors focus-visible:ring-2 focus-visible:ring-inset pointer-coarse:py-3"
                :class="
                    view === v
                        ? 'border-primary text-foreground'
                        : 'border-transparent text-muted-foreground hover:border-border hover:text-foreground'
                "
                :aria-pressed="view === v"
                :data-test="`view-${v || 'list'}`"
                @click="look(v)"
            >
                {{ $t(`work:view.${v || 'list'}`) }}
            </button>
        </div>
        <div
            class="flex flex-wrap items-end justify-between gap-3 print:hidden"
        >
            <FilterBar
                :filters="kept"
                :query="filters.pql ?? ''"
                :look="picture"
                :plain="plain"
                :opened="filters.kept"
                @open="openKept"
            />
            <Button
                size="sm"
                variant="ghost"
                data-test="language"
                @click="change(!language)"
                >{{ language ? $t('work:pql.off') : $t('work:pql.on') }}</Button
            >
        </div>
        <form
            v-if="language"
            class="print:hidden"
            role="search"
            @submit.prevent="search"
        >
            <PqlInput
                v-model="pql"
                :error="pqlError ?? undefined"
                @search="search"
            />
        </form>
        <form
            v-else
            class="grid gap-3 sm:grid-cols-3 lg:grid-cols-4 print:hidden"
            role="search"
            data-test="task-filters"
            @submit.prevent="search"
            @keydown.enter.prevent="search"
        >
            <TextField
                v-model="filter.q"
                name="q"
                type="search"
                :label="$t('work:filter.q')"
                :errors="{}"
                :maxlength="200"
            />
            <SelectField
                v-model="filter.project"
                name="project"
                :label="$t('work:field.project')"
                :errors="{}"
                :options="any(named(projects))"
                @update:model-value="otherProject"
            />
            <SelectField
                v-if="props.view !== 'board'"
                v-model="filter.state"
                name="state"
                :label="$t('work:field.status')"
                :errors="{}"
                :options="
                    any(
                        ['open', 'todo', 'in_progress', 'done'].map((s) => ({
                            value: s,
                            text: $t(`work:filter.${s}`),
                        })),
                    )
                "
                @update:model-value="search"
            />
            <Button
                type="button"
                variant="outline"
                class="self-end"
                :aria-expanded="moreFilters"
                data-test="more-filters"
                @keydown.enter.stop
                @click="moreFilters = !moreFilters"
                >{{ $t('work:filter.more', { count: setFilters }) }}</Button
            >
            <div :class="moreFilters ? 'contents' : 'hidden'">
                <SelectField
                    v-model="filter.assignee"
                    name="assignee"
                    :label="$t('work:field.assignee')"
                    :errors="{}"
                    :options="
                        any([
                            { value: 'me', text: $t('work:filter.me') },
                            { value: 'none', text: $t('work:filter.nobody') },
                            ...named(options?.people ?? []),
                        ])
                    "
                    @update:model-value="search"
                />
                <SelectField
                    v-model="filter.reporter"
                    name="reporter"
                    :label="$t('work:field.reporter')"
                    :errors="{}"
                    :options="
                        any([
                            { value: 'me', text: $t('work:filter.me') },
                            ...named(options?.people ?? []),
                        ])
                    "
                    @update:model-value="search"
                />
                <SelectField
                    v-model="filter.priority"
                    name="priority"
                    :label="$t('work:field.priority')"
                    :errors="{}"
                    :options="
                        any(
                            ['highest', 'high', 'normal', 'low', 'lowest'].map(
                                (p) => ({
                                    value: p,
                                    text: $t(`work:priority.${p}`),
                                }),
                            ),
                        )
                    "
                    @update:model-value="search"
                />
                <SelectField
                    v-model="filter.due"
                    name="due"
                    :label="$t('work:field.due_date')"
                    :errors="{}"
                    :options="
                        any([
                            {
                                value: 'overdue',
                                text: $t('work:filter.overdue'),
                            },
                            { value: 'week', text: $t('work:filter.week') },
                            { value: 'none', text: $t('work:filter.no_date') },
                            { value: 'range', text: $t('work:filter.range') },
                        ])
                    "
                    @update:model-value="rangeChosen('due')"
                />
                <template v-if="filter.due === 'range'">
                    <TextField
                        v-model="filter.due_from"
                        name="due_from"
                        type="date"
                        :label="$t('work:filter.due_from')"
                        :errors="{}"
                        @change="ranged"
                    />
                    <TextField
                        v-model="filter.due_to"
                        name="due_to"
                        type="date"
                        :label="$t('work:filter.due_to')"
                        :errors="{}"
                        @change="ranged"
                    />
                </template>
                <template
                    v-for="key in ['created', 'updated'] as const"
                    :key="key"
                >
                    <SelectField
                        v-model="filter[key]"
                        :name="key"
                        :label="$t(`work:filter.${key}`)"
                        :errors="{}"
                        :options="
                            any([
                                {
                                    value: 'range',
                                    text: $t('work:filter.range'),
                                },
                            ])
                        "
                        @update:model-value="rangeChosen(key)"
                    />
                    <template v-if="filter[key] === 'range'">
                        <TextField
                            v-model="filter[`${key}_from`]"
                            :name="`${key}_from`"
                            type="date"
                            :label="$t(`work:filter.${key}_from`)"
                            :errors="{}"
                            @change="ranged"
                        />
                        <TextField
                            v-model="filter[`${key}_to`]"
                            :name="`${key}_to`"
                            type="date"
                            :label="$t(`work:filter.${key}_to`)"
                            :errors="{}"
                            @change="ranged"
                        />
                    </template>
                </template>
                <template v-if="options">
                    <SelectField
                        v-model="filter.type"
                        name="type"
                        :label="$t('work:field.issue_type')"
                        :errors="{}"
                        :options="any(named(options.types))"
                        @update:model-value="search"
                    />
                    <SelectField
                        v-model="filter.sprint"
                        name="sprint"
                        :label="$t('work:field.sprint')"
                        :errors="{}"
                        :options="
                            any([
                                { value: 'none', text: $t('work:none') },
                                ...named(options.sprints),
                            ])
                        "
                        @update:model-value="search"
                    />
                    <SelectField
                        v-model="filter.label"
                        name="label"
                        :label="$t('work:field.label')"
                        :errors="{}"
                        :options="
                            any(
                                options.labels.map((l) => ({
                                    value: l,
                                    text: l,
                                })),
                            )
                        "
                        @update:model-value="search"
                    />
                </template>
                <SelectField
                    v-model="filter.sort"
                    name="sort"
                    :label="$t('work:sort.title')"
                    :errors="{}"
                    :options="[
                        { value: '', text: $t('work:sort.usual') },
                        ...['updated', 'created', 'due'].map((s) => ({
                            value: s,
                            text: $t(`work:sort.${s}`),
                        })),
                        ...[
                            'title',
                            ...(project ? [] : ['project']),
                            'priority',
                            'status',
                            'assignee',
                        ].map((s) => ({
                            value: s,
                            text: $t(`work:field.${s}`),
                        })),
                    ]"
                    @update:model-value="sorted(filter.sort, '')"
                />
            </div>
        </form>

        <div class="flex flex-wrap items-center gap-3 text-sm">
            <p class="text-muted-foreground" aria-live="polite">
                {{ $t('work:count', { n: total }) }}
            </p>
            <template v-if="total > 0">
                <a
                    v-for="f in ['xlsx', 'csv']"
                    :key="f"
                    class="inline-flex min-h-6 items-center text-link underline-offset-4 hover:underline print:hidden"
                    :href="
                        SearchController.export.url({
                            query: { ...query(), format: f },
                        })
                    "
                    >{{ $t(`work:export.${f}`) }}</a
                >
            </template>
            <Button
                size="sm"
                variant="link"
                class="px-0 print:hidden"
                data-test="copy-link"
                @click="copyLink"
                >{{ $t('work:share.copy') }}</Button
            >
            <DropdownMenu v-if="props.view === ''">
                <DropdownMenuTrigger as-child>
                    <Button
                        size="sm"
                        variant="link"
                        class="px-0 print:hidden"
                        data-test="columns"
                        >{{ $t('work:view.show') }}</Button
                    >
                </DropdownMenuTrigger>
                <DropdownMenuContent align="start">
                    <DropdownMenuCheckboxItem
                        v-for="c in hideable"
                        :key="c"
                        :model-value="!hidden.includes(c)"
                        :data-test="`column-${c}`"
                        @update:model-value="show(c, $event === true)"
                        @select.prevent
                    >
                        {{ $t(`work:field.${c}`) }}
                    </DropdownMenuCheckboxItem>
                </DropdownMenuContent>
            </DropdownMenu>
            <Button
                v-if="selected.length > 0"
                size="sm"
                data-test="bulk"
                @click="changing = true"
                >{{ $t('work:bulk.title', { n: selected.length }) }}</Button
            >
        </div>
        <p
            v-if="view !== '' && total > issues.length"
            class="text-sm text-warning"
            role="status"
        >
            {{ $t('work:view.cut', { n: issues.length }) }}
        </p>
        <QuickAdd
            v-if="
                props.view === '' &&
                project &&
                options &&
                props.creatable.includes(project.id)
            "
            :key="project.id"
            class="print:hidden"
            :project-id="project.id"
            :types="options.types"
            @more="more"
        />
        <TaskCalendar
            v-if="props.view === 'calendar'"
            :rows="issues"
            :month="props.month"
            :today="today"
            :editable="editable"
            @month="turn"
        />
        <EmptyState
            v-else-if="issues.length === 0"
            :title="$t('work:empty')"
            :description="
                Object.keys(props.filters).length
                    ? $t('work:empty_hint')
                    : $t('core:what.task.is')
            "
            :icon="ListTodo"
        >
            <Button
                v-if="canCreate && !Object.keys(props.filters).length"
                data-test="new-task-empty"
                @click="creating = true"
                >{{ $t('work:new') }}</Button
            >
        </EmptyState>
        <TaskBoard
            v-else-if="props.view === 'board'"
            :rows="issues"
            :moves="moves ?? {}"
            :today="today"
            :sort="filters.sort"
        />
        <div v-else-if="props.view === 'timeline'" class="space-y-3">
            <div class="flex flex-wrap items-end gap-2">
                <SelectField
                    v-model="zoom"
                    name="zoom"
                    class="max-w-48"
                    :label="$t('projects:plan.zoom')"
                    :errors="{}"
                    :options="
                        (
                            ['day', 'week', 'month', 'quarter', 'year'] as const
                        ).map((value) => ({
                            value,
                            text: t(`projects:plan.zoom.${value}`),
                        }))
                    "
                />
                <Button size="sm" variant="ghost" @click="chart?.closeAll()">{{
                    $t('projects:plan.close_all')
                }}</Button>
                <Button size="sm" variant="ghost" @click="chart?.openAll()">{{
                    $t('projects:plan.open_all')
                }}</Button>
            </div>
            <GanttChart
                ref="chart"
                :items="bars"
                :zoom="zoom"
                :today="today"
                :label="$t('work:view.timeline')"
                @plan="plan"
            />
        </div>
        <TaskTable
            v-else
            v-model:selected="selected"
            :rows="issues"
            :project="!project"
            :editable="editable"
            :selectable="bulk"
            :sortable="!ordered"
            :hidden="hidden"
            :sort="filter.sort"
            :dir="filter.dir"
            @sorted="sorted"
        />
        <nav
            v-if="pages > 1"
            class="flex items-center gap-3 text-sm"
            :aria-label="$t('work:pages', { page, pages })"
        >
            <Button
                size="sm"
                variant="outline"
                :disabled="page <= 1"
                @click="
                    router.get(IssueController.index.url(), query(page - 1))
                "
                >{{ $t('work:previous') }}</Button
            >
            <span>{{ $t('work:pages', { page, pages }) }}</span>
            <Button
                size="sm"
                variant="outline"
                :disabled="page >= pages"
                @click="
                    router.get(IssueController.index.url(), query(page + 1))
                "
                >{{ $t('work:next') }}</Button
            >
        </nav>
    </div>

    <TaskDialog
        v-model:open="creating"
        :projects="creatable"
        :new-project="newProject"
        :project-id="
            project && props.creatable.includes(project.id) ? project.id : ''
        "
        :options="options"
        :title="draft"
    />
    <TaskPanel
        :issue="opened ?? null"
        :pending="pending"
        @close="((pending = null), beside(null))"
    />
    <BulkDialog
        v-model:open="changing"
        :ids="selected"
        :options="oneProject ? options : null"
        @done="selected = []"
    />
</template>
