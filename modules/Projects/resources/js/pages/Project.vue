<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import {
    ArrowDown,
    ArrowUp,
    IndentDecrease,
    IndentIncrease,
    GripVertical,
    Pencil,
    Plus,
    Trash2,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import HistoryController from '@/actions/Modules/Projects/Http/HistoryController';
import MemberController from '@/actions/Modules/Projects/Http/MemberController';
import PlanController from '@/actions/Modules/Projects/Http/PlanController';
import HealthRuleController from '@/actions/Modules/Projects/Http/HealthRuleController';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import StatusReportController from '@/actions/Modules/Projects/Http/StatusReportController';
import WorkPackageController from '@/actions/Modules/Projects/Http/WorkPackageController';
import AboutThing from '@/components/AboutThing.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDay, formatMoney, formatNumber } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import { useTouchDrag } from '@/lib/touch';
import ContractDialog from '../components/ContractDialog.vue';
import RoleHoursDialog from '../components/RoleHoursDialog.vue';
import OwnFieldValues from '../components/OwnFieldValues.vue';
import HealthBadge from '../components/HealthBadge.vue';
import HealthReasons from '../components/HealthReasons.vue';
import KeepDialog from '../components/KeepDialog.vue';
import KickoffPoints from '../components/KickoffPoints.vue';
import PackageBoard from '../components/PackageBoard.vue';
import PackageDialog from '../components/PackageDialog.vue';
import ProjectTotals from '../components/ProjectTotals.vue';
import PasteRows from '../components/PasteRows.vue';
import ProjectDialog from '../components/ProjectDialog.vue';
import type { Explanation } from '../explained';
import { againstPlan, costAgainstPlan, invoiceBalance } from '../figures';
import type { Figure } from '../figures';
import { fieldText } from '../customFields';
import { byOther } from '../health';
import { ZONES, dropPlace, placeOf } from '../packageOrder';
import type { Place, Zone } from '../packageOrder';
import { namesOf } from '../people';
import type {
    ContractData,
    Kickoff,
    Option,
    PackageData,
    PackageTotals,
    ProjectDetails,
    ProjectFormMeta,
} from '../types';

const page = usePage();
const props = defineProps<{
    project: ProjectDetails;
    /** How its figures are made, and what is missing. */
    explained: Explanation;
    /** What the project was made from, for example a quote. */
    origin: { label: string; href: string } | null;
    form: ProjectFormMeta;
    /** For the window that copies: the choices of a new project. */
    copyForm: ProjectFormMeta | null;
    /** What must be settled at its start (S-1805). */
    kickoff: Kickoff;
    users: Option[];
    roles: Option[];
    contractTypes: string[];
    categories: { value: string; text: string; hidden: boolean }[];
    jobRoles: { id: string; name: string }[];
    /** The day where the company works (Y-m-d). */
    today: string;
}>();

defineOptions({
    layout: (page: { project: ProjectDetails }) => ({
        breadcrumbs: [
            { title: t('projects:title'), href: ProjectController.index() },
            {
                title: page.project.name,
                href: ProjectController.show(page.project.id),
            },
        ],
    }),
});

const editing = ref(false);
// Own fields (BL-052) that hold a value, for the user who may see them.
const shownFields = computed(() =>
    (props.form.fields ?? []).filter((f) => props.project.fields?.[f.id]),
);
const keeping = ref(false);
const copying = ref(false);
const contractOpen = ref(false);
const quotasOpen = ref(false);
const contract = ref<ContractData | null>(null);
const packageOpen = ref(false);
const workPackage = ref<PackageData | null>(null);

/** The window of a work package from the list of what is missing, or of a new one. */
function plan(id: string | null): void {
    workPackage.value =
        props.project.work_packages.find((p) => p.id === id) ?? null;
    packageOpen.value = true;
}

// The work packages as a list or as a board (BL-091), as the person left it.
const VIEW = 'projects.packages';
function storedView(): 'list' | 'board' {
    try {
        return localStorage.getItem(VIEW) === 'board' ? 'board' : 'list';
    } catch {
        return 'list';
    }
}
const packageView = ref(storedView());
watch(packageView, (view) => {
    try {
        localStorage.setItem(VIEW, view);
    } catch {
        // Storage is blocked: the choice holds until the page is left.
    }
});

const member = useForm({
    user_id: '',
    project_role_id: props.roles[1]?.value ?? '',
});
const memberErrors = computed(
    () => member.errors as Record<string, string | undefined>,
);

function addMember(): void {
    member.post(MemberController.store.url(props.project.id), {
        preserveScroll: true,
        onSuccess: () => member.reset('user_id'),
    });
}

function siblings(p: PackageData): PackageData[] {
    return props.project.work_packages.filter(
        (x) => x.parent_id === p.parent_id,
    );
}

/** The last move, said aloud, and where the package stood before it. */
const moved = ref('');
const moveError = ref('');
const back = ref<(Place & { id: string; seen: string }) | null>(null);

function move(
    p: PackageData,
    parentId: string | null,
    place: number,
    undoing = false,
): void {
    const from = { id: p.id, ...placeOf(props.project.work_packages, p.id) };
    router.post(
        WorkPackageController.move.url([props.project.id, p.id]),
        { parent_id: parentId, place, seen: props.project.wbs_seen },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                moved.value = '';
                moveError.value = '';
            },
            onSuccess: () => {
                back.value = undoing
                    ? null
                    : { ...from, seen: props.project.wbs_seen };
                moved.value = t('projects:moved', {
                    name: p.name,
                    code:
                        props.project.work_packages.find((x) => x.id === p.id)
                            ?.wbs_code ?? '',
                });
            },
            onError: (errors) => {
                back.value = null;
                moveError.value =
                    Object.values(errors)[0] ?? t('core:common.error_title');
            },
        },
    );
}

function undoMove(): void {
    const p = props.project.work_packages.find((x) => x.id === back.value?.id);

    if (p && back.value) {
        move(p, back.value.parentId, back.value.place, true);
    }
}

/* Dragging a package to its place (S-1851); the buttons do the same by keyboard. */
const dragged = ref<string | null>(null);
const over = ref<{ id: string; zone: Zone } | null>(null);
const goal = computed(() =>
    dragged.value && over.value
        ? dropPlace(
              props.project.work_packages,
              dragged.value,
              over.value.id,
              over.value.zone,
          )
        : null,
);

function hover(cell: string | null): void {
    const [id, zone] = (cell ?? '').split(':');
    over.value = id && zone ? { id, zone: zone as Zone } : null;
}

function letGo(cell: string | null): void {
    hover(cell);
    const place = goal.value;
    const p = props.project.work_packages.find((x) => x.id === dragged.value);
    dragged.value = null;
    over.value = null;

    if (p && place) {
        move(p, place.parentId, place.place);
    }
}

const touch = useTouchDrag({
    start: (id) => (dragged.value = id),
    over: hover,
    drop: letGo,
});

function grab(event: DragEvent, p: PackageData): void {
    if (touch.holding()) {
        event.preventDefault();

        return;
    }
    const row = (event.target as Element).closest('li');

    if (event.dataTransfer && row) {
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', p.name);
        event.dataTransfer.setDragImage(row, 0, 0);
    }
    // A page that changes under the pointer at once ends the drag in some browsers.
    setTimeout(() => (dragged.value = p.id));
}

function shift(p: PackageData, by: number): void {
    move(p, p.parent_id, siblings(p).indexOf(p) + by);
}

function indent(p: PackageData): void {
    const above = siblings(p)[siblings(p).indexOf(p) - 1];

    if (above) {
        move(p, above.id, 9999);
    }
}

function outdent(p: PackageData): void {
    const parent = props.project.work_packages.find(
        (x) => x.id === p.parent_id,
    );

    if (parent) {
        move(p, parent.parent_id, siblings(parent).indexOf(parent) + 1);
    }
}

function depth(p: PackageData): number {
    return p.wbs_code.split('.').length - 1;
}

/*
 * Plan against actual of a work package (S-0942) and totals of a contract
 * (S-0944, S-0945). The server sends values only to those who may see them.
 */

const hours = (minutes: number): string =>
    t('projects:hours', { booked: formatHours(minutes) });
const money = (minor: number): string =>
    formatMoney(minor, props.project.currency);

function missing(
    list: Figure[],
    sales: number | undefined,
    cost: number | undefined,
): Figure[] {
    for (const [key, count] of [
        ['without_sales', sales],
        ['without_cost', cost],
    ] as const) {
        if (count) {
            list.push({
                key,
                label: t(`projects:figures.${key}`),
                value: formatNumber(count),
                alert: true,
            });
        }
    }

    return list;
}

function purchased(list: Figure[], minor: number | undefined): void {
    if (minor) {
        list.push({
            key: 'purchased',
            label: t('projects:figures.purchased'),
            value: money(minor),
        });
    }
}

/** The margin (S-1828); with a gap in it, it says that it is not known (S-1917). */
function margin(
    list: Figure[],
    minor: number | null | undefined,
    percent: number | null | undefined,
    gaps: number,
): void {
    if (minor === null && gaps > 0) {
        list.push({
            key: 'margin',
            label: t('projects:figures.margin'),
            value: t('projects:figures.unknown'),
        });
    }

    if (minor != null) {
        list.push({
            key: 'margin',
            label: t('projects:figures.margin'),
            value:
                percent == null
                    ? money(minor)
                    : t('projects:figures.margin_of', {
                          amount: money(minor),
                          percent: formatNumber(percent),
                      }),
            alert: minor < 0,
        });
    }
}

function packageFigures(
    p: Pick<
        PackageTotals,
        | 'approved_minutes'
        | 'cost_minor'
        | 'planned_cost_minor'
        | 'purchased_minor'
        | 'sales_minor'
        | 'without_sales'
        | 'without_cost'
        | 'margin_minor'
        | 'margin_percent'
        | 'deviation_minutes'
        | 'deviation_percent'
        | 'left_minutes'
        | 'deviation_cost_minor'
        | 'deviation_cost_percent'
    >,
): Figure[] {
    const list: Figure[] = [];

    if (p.approved_minutes !== undefined) {
        list.push({
            key: 'approved',
            label: t('projects:figures.approved'),
            value: hours(p.approved_minutes),
        });
        list.push(...againstPlan(p));
    }

    if (p.cost_minor !== undefined) {
        if (p.planned_cost_minor != null) {
            list.push({
                key: 'planned_cost',
                label: t('projects:figures.planned_cost'),
                value: money(p.planned_cost_minor),
            });
        }

        list.push({
            key: 'cost',
            label: t('projects:figures.cost'),
            value: money(p.cost_minor),
            alert:
                p.planned_cost_minor != null &&
                p.cost_minor + (p.purchased_minor ?? 0) > p.planned_cost_minor,
        });
        purchased(list, p.purchased_minor);
        list.push(...costAgainstPlan(p, props.project.currency));
    }

    if (p.sales_minor !== undefined) {
        list.push({
            key: 'value',
            label: t('projects:figures.value'),
            value: money(p.sales_minor),
        });
    }

    if (p.sales_minor || p.cost_minor || p.purchased_minor) {
        margin(
            list,
            p.margin_minor,
            p.margin_percent,
            (p.without_sales ?? 0) + (p.without_cost ?? 0),
        );
    }

    return missing(list, p.without_sales, p.without_cost);
}

/** A parent with every package below it (P-5): booked of planned, then the figures of one package. */
function includingFigures(s: PackageTotals): Figure[] {
    const list: Figure[] = [
        {
            key: 'booked',
            label: t('projects:figures.booked'),
            value: s.planned_minutes
                ? t('projects:hours_of', {
                      booked: formatHours(s.booked_minutes),
                      budget: formatHours(s.planned_minutes),
                  })
                : hours(s.booked_minutes),
        },
        ...packageFigures(s),
    ];

    if (s.without_planned_cost) {
        list.push({
            key: 'without_planned_cost',
            label: t('projects:figures.without_planned_cost'),
            value: formatNumber(s.without_planned_cost),
        });
    }

    return list;
}

function contractFigures(c: ContractData): Figure[] {
    const s = c.totals;

    if (!s) {
        return [];
    }

    const list: Figure[] = [
        {
            key: 'used',
            label: t('projects:figures.used'),
            value: hours(s.approved_minutes),
        },
    ];

    if (s.budget_minutes != null && s.remaining_minutes != null) {
        list.push(
            {
                key: 'budget',
                label: t('projects:figures.budget'),
                value: hours(s.budget_minutes),
            },
            s.remaining_minutes < 0
                ? {
                      key: 'over',
                      label: t('projects:figures.over'),
                      value: hours(-s.remaining_minutes),
                      alert: true,
                  }
                : {
                      key: 'remaining',
                      label: t('projects:figures.remaining'),
                      value: hours(s.remaining_minutes),
                  },
        );
    }

    if (s.budget_minor !== undefined) {
        const left = s.left_minor ?? 0;

        list.push(
            {
                key: 'money_budget',
                label: t('projects:figures.money_budget'),
                value: money(s.budget_minor),
            },
            {
                key: 'money_used',
                label: t('projects:figures.money_used'),
                value: money(s.used_minor ?? 0),
            },
            {
                key: left < 0 ? 'money_over' : 'money_left',
                label: t(
                    `projects:figures.${left < 0 ? 'money_over' : 'money_left'}`,
                ),
                value: money(Math.abs(left)),
                alert: left < 0,
            },
        );

        if (s.expenses_minor) {
            list.push({
                key: 'expenses_counted',
                label: t('projects:figures.expenses_counted'),
                value: money(s.expenses_minor),
            });
        }

        if (s.expenses_not_counted) {
            list.push({
                key: 'expenses_not_counted',
                label: t('projects:figures.expenses_not_counted'),
                value: formatNumber(s.expenses_not_counted),
                alert: true,
            });
        }
    }

    list.push({
        key: 'billable',
        label: t('projects:figures.billable'),
        value: hours(s.billable_minutes),
    });

    if (
        s.invoiced_minutes !== undefined &&
        s.not_invoiced_minutes !== undefined
    ) {
        const left = invoiceBalance('time', s.not_invoiced_minutes);

        list.push(
            {
                key: 'invoiced',
                label: t('projects:figures.invoiced'),
                value: hours(s.invoiced_minutes),
            },
            {
                key: left.key,
                label: t(`projects:figures.${left.key}`),
                value: hours(left.amount),
                alert: left.alert,
            },
        );
    }

    if (s.sales_minor !== undefined) {
        list.push({
            key: 'value',
            label: t('projects:figures.value'),
            value: money(s.sales_minor),
        });
    }

    if (
        s.invoiced_sales_minor !== undefined &&
        s.not_invoiced_sales_minor !== undefined
    ) {
        const left = invoiceBalance('value', s.not_invoiced_sales_minor);

        list.push(
            {
                key: 'invoiced_value',
                label: t('projects:figures.invoiced_value'),
                value: money(s.invoiced_sales_minor),
            },
            {
                key: left.key,
                label: t(`projects:figures.${left.key}`),
                value: money(left.amount),
                alert: left.alert,
            },
        );
    }

    if (s.cost_minor !== undefined) {
        if (s.planned_cost_minor != null) {
            list.push({
                key: 'planned_cost',
                label: t('projects:figures.planned_cost'),
                value: money(s.planned_cost_minor),
            });
        }

        list.push({
            key: 'cost',
            label: t('projects:figures.cost'),
            value: money(s.cost_minor),
        });
        purchased(list, s.purchased_minor);
    }

    if (s.margin_from_invoices === 1) {
        list.push({
            key: 'invoiced_net',
            label: t('projects:figures.invoiced_net'),
            value: money(s.invoiced_net_minor ?? 0),
        });
    }

    margin(
        list,
        s.margin_minor,
        s.margin_percent,
        (s.without_sales ?? 0) + (s.without_cost ?? 0),
    );

    // Invoiced entries without a value in the project currency, and packages without a planned cost.
    for (const [key, count] of [
        ['invoiced_without_sales', s.invoiced_without_sales],
        ['invoices_left_out', s.invoices_left_out],
        ['without_planned_cost', s.without_planned_cost],
    ] as const) {
        if (count) {
            list.push({
                key,
                label: t(`projects:figures.${key}`),
                value: formatNumber(count),
                alert: key !== 'without_planned_cost',
            });
        }
    }

    return missing(list, s.without_sales, s.without_cost);
}

/** Sales values are at the rates of the entries, rounded once per package and rate. */
const marginShown = computed(() =>
    [...props.project.work_packages, ...props.project.contracts].some((row) =>
        'totals' in row && row.totals
            ? 'margin_minor' in row.totals
            : 'margin_minor' in row,
    ),
);
const packageValues = computed(() =>
    props.project.work_packages.some((p) => p.sales_minor !== undefined),
);
const contractValues = computed(() =>
    props.project.contracts.some((c) => c.totals?.sales_minor !== undefined),
);
</script>

<template>
    <Head :title="project.name" />

    <div class="space-y-8 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <Heading
                    :title="project.name"
                    about="project"
                    :description="`${project.number}, ${project.company}`"
                />
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <Button as-child size="sm" variant="outline"
                        ><Link
                            :href="PlanController.show(project.id)"
                            data-test="plan"
                            >{{ $t('projects:plan.title') }}</Link
                        ></Button
                    >
                    <Button as-child size="sm" variant="outline"
                        ><Link
                            :href="HistoryController.show(project.id)"
                            data-test="history"
                            >{{ $t('projects:history.title') }}</Link
                        ></Button
                    >
                    <Button as-child size="sm" variant="outline"
                        ><Link
                            :href="StatusReportController.index(project.id)"
                            data-test="reports"
                            >{{ $t('projects:reports.title') }}</Link
                        ></Button
                    >
                    <!-- Of the Business edition (S-1918): there only with its module. -->
                    <Button
                        v-if="
                            page.props.auth.permissionsAnywhere?.includes(
                                'controlling.view',
                            )
                        "
                        as-child
                        size="sm"
                        variant="outline"
                        ><Link
                            :href="`/controlling/projects/${project.id}/earned-value`"
                            data-test="earned-value"
                            >{{ $t('controlling:earned.title') }}</Link
                        ></Button
                    >
                    <!-- Of the Business edition (S-1926): there only with its module. -->
                    <Button
                        v-if="
                            page.props.auth.permissionsAnywhere?.includes(
                                'planning.view',
                            )
                        "
                        as-child
                        size="sm"
                        variant="outline"
                        ><Link
                            :href="`/planning/projects/${project.id}`"
                            data-test="planned-hours"
                            >{{ $t('planning:plan.title') }}</Link
                        ></Button
                    >
                    <Button
                        v-if="form.can.edit"
                        as-child
                        size="sm"
                        variant="outline"
                        ><Link
                            :href="HealthRuleController.editProject(project.id)"
                            data-test="health-rules"
                            >{{ $t('projects:health_rules.open') }}</Link
                        ></Button
                    >
                    <Button
                        v-if="form.can.edit"
                        size="sm"
                        variant="outline"
                        data-test="keep-template"
                        @click="keeping = true"
                        >{{ $t('projects:templates.keep') }}</Button
                    >
                    <Button
                        v-if="form.can.copy"
                        size="sm"
                        variant="outline"
                        data-test="copy-project"
                        @click="copying = true"
                        >{{ $t('projects:copy') }}</Button
                    >
                    <Badge variant="secondary">{{
                        $t(`projects:status.${project.status}`)
                    }}</Badge>
                    <HealthBadge
                        v-if="project.health"
                        :health="project.health"
                        :other="byOther(project.health_reasons)"
                    />
                    <span class="tabular-nums">{{
                        project.budget_minutes
                            ? $t('projects:hours_of', {
                                  booked: formatHours(project.booked_minutes),
                                  budget: formatHours(project.budget_minutes),
                              })
                            : $t('projects:hours', {
                                  booked: formatHours(project.booked_minutes),
                              })
                    }}</span>
                    <span
                        v-if="project.budget_minor"
                        class="tabular-nums"
                        data-test="project-budget"
                        >{{ $t('projects:figures.money_budget') }}:
                        <bdi>{{ money(project.budget_minor) }}</bdi></span
                    >
                    <Link
                        v-if="origin"
                        :href="origin.href"
                        class="text-link underline-offset-4 hover:underline"
                        >{{
                            $t('projects:origin', { number: origin.label })
                        }}</Link
                    >
                </div>
            </div>
            <Button
                v-if="form.can.edit"
                data-test="edit-project"
                @click="editing = true"
            >
                <Pencil class="size-4" />
                {{ $t('projects:edit') }}
            </Button>
        </div>

        <HealthReasons
            :reasons="project.health_reasons ?? []"
            :unknown="project.health_unknown"
        />

        <p
            v-if="project.rate_missing"
            class="rounded-lg border bg-muted/50 px-4 py-3 text-sm"
            data-test="rate-missing"
        >
            {{ $t('projects:rate_missing') }}
            <Link
                :href="project.rate_missing"
                class="text-link underline underline-offset-4"
                >{{ $t('projects:rate_missing_add') }}</Link
            >
        </p>

        <ProjectTotals
            :project="project"
            :explained="explained"
            :can-plan="form.can.wbs"
            @plan="plan"
        />

        <KickoffPoints
            :project-id="project.id"
            :kickoff="kickoff"
            :can-edit="form.can.edit"
        />

        <section v-if="shownFields.length > 0" class="space-y-3">
            <h2 class="font-medium">{{ $t('projects:fields.title') }}</h2>
            <dl
                class="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2 lg:grid-cols-3"
                data-test="own-field-values"
            >
                <div v-for="field in shownFields" :key="field.id">
                    <dt class="text-muted-foreground" dir="auto">
                        {{ field.name }}
                    </dt>
                    <dd dir="auto">{{ fieldText(field, project.fields) }}</dd>
                </div>
            </dl>
        </section>

        <section id="packages" class="scroll-mt-20 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="me-auto font-medium">
                    {{ $t('projects:section.wbs') }}
                </h2>
                <div
                    v-if="project.work_packages.length > 0"
                    class="flex gap-1"
                    role="group"
                    :aria-label="$t('projects:view.label')"
                >
                    <Button
                        v-for="v in ['list', 'board'] as const"
                        :key="v"
                        size="sm"
                        :variant="packageView === v ? 'secondary' : 'ghost'"
                        :aria-pressed="packageView === v"
                        :data-test="`packages-${v}`"
                        @click="packageView = v"
                        >{{ $t(`projects:view.${v}`) }}</Button
                    >
                </div>
                <Button
                    v-if="form.can.wbs"
                    size="sm"
                    data-test="new-package"
                    @click="((workPackage = null), (packageOpen = true))"
                >
                    <Plus class="size-4" />
                    {{ $t('projects:new_package') }}
                </Button>
                <PasteRows v-if="form.can.wbs" :project="project" />
            </div>
            <p
                v-if="project.work_packages.length === 0"
                class="text-muted-foreground"
            >
                {{ $t('projects:none') }}
            </p>
            <div
                v-if="project.work_packages.length > 0"
                class="flex flex-wrap items-center gap-2 text-sm empty:hidden"
            >
                <p role="status" data-test="package-moved">{{ moved }}</p>
                <Button
                    v-if="back?.seen === project.wbs_seen"
                    size="sm"
                    variant="outline"
                    data-test="undo-move"
                    @click="undoMove"
                    >{{ $t('projects:undo_move') }}</Button
                >
                <p
                    v-if="moveError"
                    role="alert"
                    class="text-destructive"
                    data-test="move-error"
                >
                    {{ moveError }}
                </p>
            </div>
            <PackageBoard
                v-if="
                    project.work_packages.length > 0 && packageView === 'board'
                "
                :project="project"
                :can-move="form.can.wbs"
                :today="today"
                @open="((workPackage = $event), (packageOpen = true))"
            />
            <ul
                v-else-if="project.work_packages.length > 0"
                class="divide-y rounded-lg border"
            >
                <li
                    v-for="p in project.work_packages"
                    :key="p.id"
                    class="relative flex flex-wrap items-center gap-2 px-4 py-2 text-sm"
                    :class="dragged === p.id ? 'opacity-60' : ''"
                    :style="{ paddingInlineStart: `${1 + depth(p) * 1.5}rem` }"
                    :data-test="`package-row-${p.wbs_code}`"
                >
                    <template v-if="dragged && dragged !== p.id">
                        <div
                            v-for="zone in ZONES"
                            :key="zone"
                            class="absolute inset-x-0 z-10"
                            :class="{
                                'top-0 h-[30%]': zone === 'before',
                                'top-[30%] h-[40%]': zone === 'into',
                                'bottom-0 h-[30%]': zone === 'after',
                            }"
                            :data-cell="`${p.id}:${zone}`"
                            @dragover.prevent="hover(`${p.id}:${zone}`)"
                            @dragleave="over = null"
                            @drop.prevent="letGo(`${p.id}:${zone}`)"
                        />
                        <span
                            v-if="goal && over?.id === p.id"
                            aria-hidden="true"
                            class="pointer-events-none absolute"
                            :class="{
                                'inset-0 ring-2 ring-ring ring-inset':
                                    over.zone === 'into',
                                'end-0 h-1 rounded-full bg-primary':
                                    over.zone !== 'into',
                                '-top-0.5': over.zone === 'before',
                                '-bottom-0.5': over.zone === 'after',
                            }"
                            :style="
                                over.zone === 'into'
                                    ? {}
                                    : {
                                          insetInlineStart: `${1 + (depth(p) + (goal.parentId === p.id ? 1 : 0)) * 1.5}rem`,
                                      }
                            "
                            data-test="drop-mark"
                        />
                    </template>
                    <span
                        v-if="form.can.wbs"
                        class="-ms-2 flex size-9 shrink-0 cursor-grab items-center justify-center text-muted-foreground pointer-coarse:size-11 pointer-coarse:select-none pointer-coarse:[-webkit-touch-callout:none]"
                        draggable="true"
                        aria-hidden="true"
                        :title="$t('projects:drag')"
                        data-test="package-grip"
                        @dragstart="grab($event, p)"
                        @dragend="
                            dragged = null;
                            over = null;
                        "
                        @touchstart.passive="touch.begin($event, p.id)"
                        @touchmove="touch.move($event)"
                        @touchend="touch.end($event)"
                        @touchcancel="
                            touch.cancel();
                            dragged = null;
                        "
                        @contextmenu="
                            touch.holding() && $event.preventDefault()
                        "
                        ><GripVertical class="size-4"
                    /></span>
                    <bdi class="font-mono text-xs text-muted-foreground">{{
                        p.wbs_code
                    }}</bdi>
                    <span class="grow font-medium" dir="auto">{{
                        p.name
                    }}</span>
                    <Badge v-if="p.status === 'closed'" variant="outline">{{
                        $t('projects:status.closed')
                    }}</Badge>
                    <span
                        v-if="p.percent_complete > 0"
                        class="text-muted-foreground tabular-nums"
                        data-test="package-percent"
                        >{{
                            $t('projects:board.percent', {
                                n: p.percent_complete,
                            })
                        }}</span
                    >
                    <Badge v-if="p.service_category" variant="secondary">{{
                        p.category_name
                    }}</Badge>
                    <span
                        v-if="
                            p.owner_id &&
                            namesOf([p.owner_id], project.members).length
                        "
                        class="text-muted-foreground"
                        data-test="package-owner"
                        >{{
                            $t('projects:people.owner', {
                                name: namesOf([p.owner_id], project.members)[0],
                            })
                        }}</span
                    >
                    <span
                        v-if="namesOf(p.assignee_ids, project.members).length"
                        class="text-muted-foreground"
                        data-test="package-assignees"
                        >{{
                            $t('projects:people.assignees', {
                                names: namesOf(
                                    p.assignee_ids,
                                    project.members,
                                ).join(', '),
                            })
                        }}</span
                    >
                    <span class="text-muted-foreground tabular-nums">{{
                        p.planned_minutes
                            ? $t('projects:hours_of', {
                                  booked: formatHours(p.booked_minutes),
                                  budget: formatHours(p.planned_minutes),
                              })
                            : $t('projects:hours', {
                                  booked: formatHours(p.booked_minutes),
                              })
                    }}</span>
                    <span v-if="form.can.wbs" class="flex">
                        <Button
                            variant="ghost"
                            size="icon"
                            :aria-label="$t('projects:move_up')"
                            :disabled="siblings(p).indexOf(p) === 0"
                            @click="shift(p, -1)"
                            ><ArrowUp class="size-4"
                        /></Button>
                        <Button
                            variant="ghost"
                            size="icon"
                            :aria-label="$t('projects:move_down')"
                            :disabled="
                                siblings(p).indexOf(p) ===
                                siblings(p).length - 1
                            "
                            @click="shift(p, 1)"
                            ><ArrowDown class="size-4"
                        /></Button>
                        <Button
                            variant="ghost"
                            size="icon"
                            :aria-label="$t('projects:move_in')"
                            :disabled="siblings(p).indexOf(p) === 0"
                            @click="indent(p)"
                            ><IndentIncrease class="size-4"
                        /></Button>
                        <Button
                            variant="ghost"
                            size="icon"
                            :aria-label="$t('projects:move_out')"
                            :disabled="!p.parent_id"
                            @click="outdent(p)"
                            ><IndentDecrease class="size-4"
                        /></Button>
                        <Button
                            variant="ghost"
                            size="icon"
                            :aria-label="$t('projects:edit_package')"
                            @click="((workPackage = p), (packageOpen = true))"
                            ><Pencil class="size-4"
                        /></Button>
                    </span>
                    <OwnFieldValues
                        :fields="form.packageFields ?? []"
                        :values="p.fields"
                    />
                    <dl
                        v-if="packageFigures(p).length"
                        class="flex basis-full flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground"
                        data-test="package-figures"
                    >
                        <div
                            v-for="f in packageFigures(p)"
                            :key="f.key"
                            class="flex gap-1"
                            :class="{ 'text-destructive': f.alert }"
                            :data-test="`package-${f.key}`"
                        >
                            <dt>{{ f.label }}</dt>
                            <dd class="tabular-nums">
                                <bdi>{{ f.value }}</bdi>
                            </dd>
                        </div>
                    </dl>
                    <div
                        v-if="p.including_children"
                        class="flex basis-full flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground"
                        data-test="package-including-children"
                    >
                        <span class="font-medium">{{
                            $t('projects:figures.including_children')
                        }}</span>
                        <dl class="flex flex-wrap gap-x-4 gap-y-1">
                            <div
                                v-for="f in includingFigures(
                                    p.including_children,
                                )"
                                :key="f.key"
                                class="flex gap-1"
                                :class="{ 'text-destructive': f.alert }"
                                :data-test="`including-${f.key}`"
                            >
                                <dt>{{ f.label }}</dt>
                                <dd class="tabular-nums">
                                    <bdi>{{ f.value }}</bdi>
                                </dd>
                            </div>
                        </dl>
                    </div>
                </li>
            </ul>
            <p
                v-if="packageValues"
                class="text-xs text-muted-foreground"
                data-test="package-value-note"
            >
                {{ $t('projects:figures.value_note') }}
                <template v-if="marginShown">{{
                    $t('projects:figures.margin_note')
                }}</template>
            </p>
        </section>

        <div class="grid gap-8 lg:grid-cols-2">
            <section class="space-y-3">
                <h2 class="font-medium">
                    {{ $t('projects:section.members') }}
                </h2>
                <ul class="space-y-1 text-sm">
                    <li
                        v-for="m in project.members"
                        :key="m.id"
                        class="flex items-center gap-2"
                    >
                        <bdi class="font-medium">{{ m.name }}</bdi>
                        <span class="grow text-muted-foreground">{{
                            m.role
                        }}</span>
                        <Button
                            v-if="form.can.members"
                            variant="ghost"
                            size="icon"
                            :aria-label="$t('projects:remove')"
                            @click="
                                router.delete(
                                    MemberController.destroy.url([
                                        project.id,
                                        m.id,
                                    ]),
                                    { preserveScroll: true },
                                )
                            "
                            ><Trash2 class="size-4"
                        /></Button>
                    </li>
                </ul>
                <form
                    v-if="form.can.members"
                    class="grid items-end gap-2 sm:grid-cols-[1fr_1fr_auto]"
                    @submit.prevent="addMember"
                >
                    <SelectField
                        v-model="member.user_id"
                        name="user_id"
                        :label="$t('projects:field.user')"
                        :errors="memberErrors"
                        :options="[
                            { value: '', text: t('projects:choose') },
                            ...users,
                        ]"
                    />
                    <SelectField
                        v-model="member.project_role_id"
                        name="project_role_id"
                        :label="$t('projects:field.role')"
                        :errors="memberErrors"
                        :options="roles"
                    />
                    <Button
                        type="submit"
                        variant="secondary"
                        :disabled="!member.user_id || member.processing"
                        >{{ $t('projects:add') }}</Button
                    >
                </form>
            </section>

            <section id="contracts" class="scroll-mt-20 space-y-3">
                <div class="flex items-center justify-between gap-4">
                    <div class="flex items-center gap-1">
                        <h2 class="font-medium">
                            {{ $t('projects:section.contracts') }}
                        </h2>
                        <AboutThing thing="contract" />
                    </div>
                    <Button
                        v-if="form.can.contracts"
                        size="sm"
                        variant="secondary"
                        data-test="new-contract"
                        @click="((contract = null), (contractOpen = true))"
                    >
                        <Plus class="size-4" />
                        {{ $t('projects:new_contract') }}
                    </Button>
                </div>
                <p
                    v-if="project.contracts.length === 0"
                    class="text-muted-foreground"
                >
                    {{ $t('projects:none') }}
                </p>
                <ul class="space-y-1 text-sm">
                    <li
                        v-for="c in project.contracts"
                        :key="c.id"
                        class="flex flex-wrap items-center gap-2"
                    >
                        <bdi class="font-medium">{{ c.number }}</bdi>
                        <span class="grow text-muted-foreground">{{
                            $t(`projects:contract.${c.contract_type}`)
                        }}</span>
                        <Button
                            v-if="c.invoice_url"
                            as-child
                            variant="outline"
                            size="sm"
                        >
                            <Link
                                :href="c.invoice_url"
                                :data-test="`set-up-invoice-${c.number}`"
                                >{{ $t('projects:contract_invoice') }}</Link
                            >
                        </Button>
                        <Button
                            v-if="form.can.contracts"
                            variant="ghost"
                            size="icon"
                            :aria-label="$t('projects:edit_contract')"
                            @click="((contract = c), (contractOpen = true))"
                            ><Pencil class="size-4"
                        /></Button>
                        <OwnFieldValues
                            :fields="form.contractFields ?? []"
                            :values="c.fields"
                        />
                        <dl
                            v-if="contractFigures(c).length"
                            class="grid basis-full grid-cols-[auto_1fr] gap-x-4 gap-y-0.5 text-xs text-muted-foreground"
                            data-test="contract-figures"
                        >
                            <template
                                v-for="f in contractFigures(c)"
                                :key="f.key"
                            >
                                <dt :class="{ 'text-destructive': f.alert }">
                                    {{ f.label }}
                                </dt>
                                <dd
                                    class="tabular-nums"
                                    :class="{ 'text-destructive': f.alert }"
                                    :data-test="`contract-${f.key}`"
                                >
                                    <bdi>{{ f.value }}</bdi>
                                </dd>
                            </template>
                        </dl>
                        <p
                            v-if="c.quotas?.length && c.not_running"
                            class="basis-full text-xs text-muted-foreground"
                            data-test="contract-not-running"
                        >
                            {{
                                $t(`projects:quota.${c.not_running.why}`, {
                                    contract: c.number,
                                    day: c.not_running.on
                                        ? formatDay(c.not_running.on)
                                        : '',
                                })
                            }}
                        </p>
                        <dl
                            v-if="c.quotas?.length"
                            class="grid basis-full grid-cols-[auto_1fr] gap-x-4 gap-y-0.5 text-xs text-muted-foreground"
                            data-test="contract-quotas"
                        >
                            <template
                                v-for="q in c.quotas"
                                :key="`${q.job_role_id}${q.period}`"
                            >
                                <dt>
                                    <bdi>{{
                                        q.job_role_id === null
                                            ? $t('projects:quota.whole')
                                            : q.role
                                    }}</bdi>
                                    ·
                                    {{ $t(`projects:quota.now_${q.period}`) }}
                                </dt>
                                <dd
                                    class="tabular-nums"
                                    :class="{
                                        'text-destructive': q.left_minutes < 0,
                                    }"
                                >
                                    {{
                                        $t(
                                            q.left_minutes < 0
                                                ? 'projects:quota.over'
                                                : c.not_running
                                                  ? 'projects:quota.used'
                                                  : 'projects:quota.left',
                                            {
                                                used: hours(q.used_minutes),
                                                planned: hours(q.minutes),
                                                rest: hours(
                                                    Math.abs(q.left_minutes),
                                                ),
                                            },
                                        )
                                    }}
                                    <span
                                        v-if="q.waiting_minutes"
                                        class="block"
                                        >{{
                                            $t('projects:quota.waiting', {
                                                waiting: hours(
                                                    q.waiting_minutes,
                                                ),
                                            })
                                        }}</span
                                    >
                                    <span
                                        v-if="q.part && !c.not_running"
                                        class="block"
                                        >{{ $t('projects:quota.part') }}</span
                                    >
                                </dd>
                            </template>
                        </dl>
                        <Button
                            v-if="form.can.contracts && c.quotas"
                            variant="link"
                            size="sm"
                            class="h-auto px-0"
                            :data-test="`quotas-${c.number}`"
                            @click="((contract = c), (quotasOpen = true))"
                            >{{ $t('projects:quota.title') }}</Button
                        >
                    </li>
                </ul>
                <p
                    v-if="contractValues"
                    class="text-xs text-muted-foreground"
                    data-test="contract-value-note"
                >
                    {{ $t('projects:figures.value_note') }}
                    <template v-if="marginShown">{{
                        $t('projects:figures.margin_note')
                    }}</template>
                </p>
            </section>
        </div>
    </div>

    <ProjectDialog v-model:open="editing" :meta="form" :project="project" />
    <ContractDialog
        v-if="project.client_rounding"
        v-model:open="contractOpen"
        :project-id="project.id"
        :contract="contract"
        :types="contractTypes"
        :money="form.can.money"
        :currency="form.can.sales ? project.currency : null"
        :fields="form.contractFields"
        :client-rounding="project.client_rounding"
    />
    <RoleHoursDialog
        v-if="form.can.contracts"
        v-model:open="quotasOpen"
        :project-id="project.id"
        :contract="contract"
        :job-roles="jobRoles"
    />
    <PackageDialog
        v-model:open="packageOpen"
        :project="project"
        :work-package="workPackage"
        :categories="categories"
        :job-roles="jobRoles"
        :cost="form.can.cost ?? false"
        :fields="form.packageFields"
    />

    <KeepDialog v-model:open="keeping" :project="project" />
    <ProjectDialog
        v-if="copyForm"
        v-model:open="copying"
        :meta="copyForm"
        :copy-of="project"
    />
</template>
