<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    Check,
    ChevronLeft,
    CircleCheck,
    CircleDashed,
    ClipboardList,
    FileDown,
    Lock,
    Mail,
    Pencil,
    Plus,
    Sparkles,
    Trash2,
    TriangleAlert,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import StatusReportController from '@/actions/Modules/Projects/Http/StatusReportController';
import PdfPreview from '@/components/PdfPreview.vue';
import EmptyState from '@/components/EmptyState.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextareaField from '@/components/TextareaField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime, formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { decideAi } from '@/lib/ai';
import { formatHours } from '@/lib/hours';
import { requestJson } from '@/lib/requestJson';
import HealthBadge from '../components/HealthBadge.vue';
import HealthReasons from '../components/HealthReasons.vue';

type Health = 'green' | 'amber' | 'red';
type Report = {
    id: string;
    period_from: string;
    period_to: string;
    version: number;
    health: Health;
    highlights: string | null;
    risks: string | null;
    next_steps: string | null;
    status: 'draft' | 'approved';
    approved_at: string | null;
    approved_by: string | null;
    created_by: string;
    /** How an approved report was mailed: counts and a day, never addresses. */
    mails_sent: number;
    mails_failed: number;
    last_sent_at: string | null;
    figures: {
        as_of: string;
        health: Health;
        /** Rules besides the hour budget may have decided it (S-1921). */
        health_by_rules?: boolean;
        booked_minutes: number;
        approved_minutes: number;
        /** Hours of the period; reports approved before they existed lack them. */
        period_booked_minutes?: number;
        period_approved_minutes?: number;
        planned_minutes: number | null;
        budget_minutes?: number | null;
        /** Entries of the period not approved yet; a draft only. */
        open_entries?: number;
        /** Hours booked up to the end of the period, and the entries among them booked after it closed; a draft only. */
        booked_to_end_minutes?: number;
        late_entries?: number;
        late_minutes?: number;
        /** What came to and went from older entries since then (S-1848). */
        late_added_minutes?: number;
        late_taken_minutes?: number;
        /** Changes before this day are not known. */
        late_known_from?: string | null;
        milestones: {
            name: string;
            due_date: string;
            status: 'open' | 'reached';
        }[];
        /** More milestones exist than the report holds. */
        milestones_truncated: boolean;
    };
};

/** The server sends at most this many reports, the newest first. */
const LIST_LIMIT = 200;
/** The server takes at most this many recipients of one send. */
const MAX_RECIPIENTS = 5;

const props = defineProps<{
    project: { id: string; name: string; number: string };
    can: {
        manage: boolean;
        approve: boolean;
        send: boolean;
        budget: boolean;
    };
    reports: Report[];
    /** The light a new report would take, for whoever writes one and may see it: whether more than the hours decide it, and what could not be counted. */
    light?: { by_rules: boolean; unknown: string[] } | null;
    /** Whether a draft may get a suggestion of text by AI: AI is on and the person edits drafts. */
    ai: boolean;
    /** Addresses of the customer's contacts, for whoever may send; else empty. */
    contacts: string[];
}>();

defineOptions({
    layout: (page: { project: { id: string; name: string } }) => ({
        breadcrumbs: [
            { title: t('projects:title'), href: ProjectController.index() },
            {
                title: page.project.name,
                href: ProjectController.show(page.project.id),
            },
            {
                title: t('projects:reports.title'),
                href: StatusReportController.index(page.project.id),
            },
        ],
    }),
});

const TEXTS = ['highlights', 'risks', 'next_steps'] as const;
const HEALTH: Health[] = ['green', 'amber', 'red'];

const period = (r: Pick<Report, 'period_from' | 'period_to'>): string =>
    t('projects:reports.period', {
        from: formatDay(r.period_from),
        to: formatDay(r.period_to),
    });
/** The question before approving; a draft with time still to be approved says so. */
const approveText = (r: Report): string =>
    (r.figures.open_entries ?? 0) > 0
        ? t('projects:reports.confirm_approve_open', {
              period: period(r),
              count: r.figures.open_entries,
          })
        : t('projects:reports.confirm_approve', { period: period(r) });
const hours = (minutes: number): string =>
    t('projects:hours', { booked: formatHours(minutes) });

/** Only the last version of a period, once approved, can get a next one. */
const latest = computed(() => {
    const last = new Map<string, number>();

    for (const r of props.reports) {
        const key = `${r.period_from}/${r.period_to}`;
        last.set(key, Math.max(last.get(key) ?? 0, r.version));
    }

    return (r: Report): boolean =>
        r.status === 'approved' &&
        last.get(`${r.period_from}/${r.period_to}`) === r.version;
});

// The dialog makes a new report or changes the text of a draft.
const open = ref(false);
const editing = ref<Report | null>(null);
const values = () => ({
    period_from: '',
    period_to: '',
    health: editing.value?.health ?? '',
    highlights: editing.value?.highlights ?? '',
    risks: editing.value?.risks ?? '',
    next_steps: editing.value?.next_steps ?? '',
});
const form = useForm(values());
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
/** Not called by the budget when more than it decides, nor to who may not know the budget. */
const other = computed(() => !props.can.budget || !!props.light?.by_rules);
const healthOptions = computed(() => [
    // "Automatic" takes the health of the project, which tells the budget (BL-124).
    ...(editing.value || !props.can.budget
        ? []
        : [{ value: '', text: t('projects:reports.health_auto') }]),
    ...HEALTH.map((h) => ({
        value: h,
        text: t(
            `projects:health.${h}${other.value && h !== 'green' ? '_other' : ''}`,
        ),
    })),
]);

// A suggestion of text by AI (BL-060): it fills only empty fields and is saved, or not, like any text.
type Suggestion = {
    request: string;
    highlights: string;
    risks: string;
    next_steps: string;
};
const suggesting = ref(false);
const suggestError = ref<string | null>(null);
/** The requests of the suggestions in the fields, until the person saves or leaves them. */
const suggested = ref<string[]>([]);

/** Tells the log whether the suggestion was kept. */
function settle(accepted: boolean): void {
    for (const request of suggested.value) {
        decideAi(request, accepted);
    }

    suggested.value = [];
}

async function suggest(): Promise<void> {
    const report = editing.value;
    suggestError.value = null;

    if (!report) {
        return;
    }

    if (TEXTS.every((key) => form[key].trim() !== '')) {
        suggestError.value = t('projects:reports.ai.full');

        return;
    }

    suggesting.value = true;
    const result = await requestJson<Suggestion>(
        'POST',
        StatusReportController.suggest.url([props.project.id, report.id]),
        {},
    );
    suggesting.value = false;

    if (!result.ok) {
        suggestError.value = result.message ?? t('projects:reports.ai.failed');

        return;
    }

    // The dialog was closed or opened for another report meanwhile.
    if (!open.value || editing.value?.id !== report.id) {
        decideAi(result.data.request, false);

        return;
    }

    let filled = false;

    for (const key of TEXTS) {
        if (form[key].trim() === '' && result.data[key]) {
            form[key] = result.data[key];
            filled = true;
        }
    }

    if (filled) {
        suggested.value.push(result.data.request);
    } else {
        decideAi(result.data.request, false);
    }
}

function start(report: Report | null): void {
    editing.value = report;
    open.value = true;
}

watch(open, (shown) => {
    // A suggestion that was not saved is a suggestion that was not taken.
    settle(false);
    suggestError.value = null;

    if (shown) {
        form.defaults(values());
        form.reset();
        form.clearErrors();
    }
});

function submit(): void {
    const done = {
        preserveScroll: true,
        onSuccess: () => {
            settle(true);
            open.value = false;
        },
    };

    if (editing.value) {
        form.transform((data) => ({
            health: data.health,
            highlights: data.highlights,
            risks: data.risks,
            next_steps: data.next_steps,
        })).put(
            StatusReportController.update.url([
                props.project.id,
                editing.value.id,
            ]),
            done,
        );
    } else {
        form.transform((data) => ({
            ...data,
            health: data.health || null,
        })).post(StatusReportController.store.url(props.project.id), done);
    }
}

// The dialog mails an approved report to contacts of the customer.
const sending = ref<Report | null>(null);
const sendOpen = computed({
    get: () => sending.value !== null,
    set: (shown: boolean) => {
        if (!shown) {
            sending.value = null;
        }
    },
});
const mail = useForm({ recipients: [] as string[], note: '' });
const mailErrors = computed(
    () => mail.errors as Record<string, string | undefined>,
);
/** The first message of the list, whichever address it is about. */
const recipientError = computed(
    () =>
        Object.entries(mailErrors.value).find(([key]) =>
            key.startsWith('recipients'),
        )?.[1],
);

function startSend(report: Report): void {
    mail.reset();
    mail.clearErrors();
    sending.value = report;
}

function sendNow(): void {
    if (!sending.value) {
        return;
    }

    mail.post(
        StatusReportController.send.url([props.project.id, sending.value.id]),
        { preserveScroll: true, onSuccess: () => (sending.value = null) },
    );
}

// A sealed or outdated report is refused by the server: the reason shows on its card.
const refusals = ref<Record<string, string>>({});

function act(
    report: Report,
    how: 'approve' | 'newVersion' | 'destroy',
    confirmation?: string,
): void {
    if (confirmation && !window.confirm(confirmation)) {
        return;
    }

    refusals.value = { ...refusals.value, [report.id]: '' };
    const options = {
        preserveScroll: true,
        onError: (e: Record<string, string>) => {
            refusals.value = {
                ...refusals.value,
                [report.id]: e.report ?? Object.values(e)[0] ?? '',
            };
        },
    };
    const url = StatusReportController[how].url([props.project.id, report.id]);

    if (how === 'destroy') {
        router.delete(url, options);
    } else {
        router.post(url, {}, options);
    }
}
</script>

<template>
    <Head :title="`${project.name}: ${$t('projects:reports.title')}`" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <Link
                    :href="ProjectController.show(project.id)"
                    class="mb-2 inline-flex items-center gap-1 text-sm text-link underline-offset-4 hover:underline pointer-coarse:min-h-10"
                    data-test="back"
                >
                    <ChevronLeft class="size-4" />
                    <bdi>{{ project.number }}</bdi>
                    <bdi dir="auto">{{ project.name }}</bdi>
                </Link>
                <Heading
                    :title="$t('projects:reports.title')"
                    :description="$t('projects:reports.description')"
                />
            </div>
            <Button
                v-if="can.manage && reports.length > 0"
                data-test="new-report"
                @click="start(null)"
            >
                <Plus class="size-4" />
                {{ $t('projects:reports.new') }}
            </Button>
        </div>

        <EmptyState
            v-if="reports.length === 0"
            :icon="ClipboardList"
            :title="$t('projects:reports.empty')"
            :description="$t('projects:reports.empty_description')"
        >
            <Button
                v-if="can.manage"
                data-test="new-report"
                @click="start(null)"
            >
                <Plus class="size-4" />
                {{ $t('projects:reports.new') }}
            </Button>
        </EmptyState>

        <ul v-else class="space-y-4" data-test="report-list">
            <li
                v-for="r in reports"
                :key="r.id"
                class="space-y-4 rounded-card border bg-card p-4 text-card-foreground"
                :data-test="`report-${r.id}`"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <h2 class="me-auto text-lg font-medium">
                        <bdi>{{ period(r) }}</bdi>
                    </h2>
                    <Badge variant="outline">{{
                        $t('projects:reports.version', { version: r.version })
                    }}</Badge>
                    <Badge
                        v-if="r.status === 'approved'"
                        variant="outline"
                        class="border-transparent bg-success-subtle text-success"
                        :data-test="`status-${r.id}`"
                    >
                        <Lock aria-hidden="true" />
                        {{ $t('projects:reports.status.approved') }}
                    </Badge>
                    <Badge
                        v-else
                        variant="secondary"
                        :data-test="`status-${r.id}`"
                    >
                        <CircleDashed aria-hidden="true" />
                        {{ $t('projects:reports.status.draft') }}
                    </Badge>
                    <HealthBadge
                        :health="r.health"
                        :other="
                            !can.budget || r.figures.health_by_rules === true
                        "
                    />
                </div>

                <div
                    v-for="key in TEXTS.filter((k) => r[k])"
                    :key="key"
                    class="space-y-1 text-sm"
                >
                    <h3 class="font-medium">
                        {{ $t(`projects:reports.field.${key}`) }}
                    </h3>
                    <p
                        class="break-words whitespace-pre-wrap"
                        dir="auto"
                        :data-test="`${key}-${r.id}`"
                    >
                        {{ r[key] }}
                    </p>
                </div>

                <section v-if="r.figures.as_of" class="space-y-3">
                    <dl
                        class="grid grid-cols-2 gap-x-4 gap-y-3 text-sm md:grid-cols-4"
                        :data-test="`figures-${r.id}`"
                    >
                        <div
                            v-if="
                                typeof r.figures.period_booked_minutes ===
                                'number'
                            "
                        >
                            <dt class="text-muted-foreground">
                                {{ $t('projects:reports.booked_period') }}
                            </dt>
                            <dd
                                class="font-medium tabular-nums"
                                :data-test="`period-booked-${r.id}`"
                            >
                                <bdi>{{
                                    hours(r.figures.period_booked_minutes)
                                }}</bdi>
                            </dd>
                        </div>
                        <div
                            v-if="
                                typeof r.figures.period_approved_minutes ===
                                'number'
                            "
                        >
                            <dt class="text-muted-foreground">
                                {{ $t('projects:reports.approved_period') }}
                            </dt>
                            <dd
                                class="font-medium tabular-nums"
                                :data-test="`period-approved-${r.id}`"
                            >
                                <bdi>{{
                                    hours(r.figures.period_approved_minutes)
                                }}</bdi>
                            </dd>
                        </div>
                        <div
                            v-if="
                                typeof r.figures.booked_to_end_minutes ===
                                'number'
                            "
                        >
                            <dt class="text-muted-foreground">
                                {{ $t('projects:reports.booked_to_end') }}
                            </dt>
                            <dd
                                class="font-medium tabular-nums"
                                :data-test="`booked-to-end-${r.id}`"
                            >
                                <bdi>{{
                                    hours(r.figures.booked_to_end_minutes)
                                }}</bdi>
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">
                                {{ $t('projects:reports.booked_total') }}
                            </dt>
                            <dd class="font-medium tabular-nums">
                                <bdi>{{ hours(r.figures.booked_minutes) }}</bdi>
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">
                                {{ $t('projects:reports.approved_total') }}
                            </dt>
                            <dd class="font-medium tabular-nums">
                                <bdi>{{
                                    hours(r.figures.approved_minutes)
                                }}</bdi>
                            </dd>
                        </div>
                        <div v-if="r.figures.planned_minutes !== null">
                            <dt class="text-muted-foreground">
                                {{ $t('projects:reports.planned') }}
                            </dt>
                            <dd class="font-medium tabular-nums">
                                <bdi>{{
                                    hours(r.figures.planned_minutes)
                                }}</bdi>
                            </dd>
                        </div>
                        <div v-if="r.figures.budget_minutes != null">
                            <dt class="text-muted-foreground">
                                {{ $t('projects:figures.budget') }}
                            </dt>
                            <dd class="font-medium tabular-nums">
                                <bdi>{{ hours(r.figures.budget_minutes) }}</bdi>
                            </dd>
                        </div>
                    </dl>

                    <p
                        v-if="(r.figures.late_entries ?? 0) > 0"
                        class="flex items-start gap-2 text-sm"
                        role="note"
                        :data-test="`late-entries-${r.id}`"
                    >
                        <TriangleAlert
                            class="mt-0.5 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span>
                            {{
                                (r.figures.late_minutes ?? 0) > 0
                                    ? $t('projects:reports.late_entries', {
                                          count: r.figures.late_entries,
                                          hours: hours(
                                              r.figures.late_minutes ?? 0,
                                          ),
                                      })
                                    : $t('projects:reports.late_entries_net', {
                                          count: r.figures.late_entries,
                                      })
                            }}
                            <span class="block text-muted-foreground">{{
                                $t('projects:reports.late_entries_hint')
                            }}</span>
                        </span>
                    </p>

                    <p
                        v-if="
                            (r.figures.late_added_minutes ?? 0) > 0 ||
                            (r.figures.late_taken_minutes ?? 0) > 0 ||
                            r.figures.late_known_from
                        "
                        class="flex items-start gap-2 text-sm"
                        role="note"
                        :data-test="`late-changes-${r.id}`"
                    >
                        <TriangleAlert
                            class="mt-0.5 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span>
                            <template
                                v-if="
                                    (r.figures.late_added_minutes ?? 0) > 0 ||
                                    (r.figures.late_taken_minutes ?? 0) > 0
                                "
                                >{{
                                    $t('projects:reports.late_changes', {
                                        added: hours(
                                            r.figures.late_added_minutes ?? 0,
                                        ),
                                        taken: hours(
                                            r.figures.late_taken_minutes ?? 0,
                                        ),
                                    })
                                }}
                            </template>
                            <span
                                v-if="r.figures.late_known_from"
                                class="block text-muted-foreground"
                                >{{
                                    $t('projects:reports.late_known_from', {
                                        date: formatDay(
                                            r.figures.late_known_from,
                                        ),
                                    })
                                }}</span
                            >
                        </span>
                    </p>

                    <p
                        v-if="(r.figures.open_entries ?? 0) > 0"
                        class="flex items-start gap-2 text-sm"
                        role="note"
                        :data-test="`open-entries-${r.id}`"
                    >
                        <TriangleAlert
                            class="mt-0.5 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span>{{
                            $t('projects:reports.open_entries', {
                                count: r.figures.open_entries,
                            })
                        }}</span>
                    </p>

                    <div
                        v-if="r.figures.milestones.length > 0"
                        class="space-y-1 text-sm"
                    >
                        <h3 class="font-medium">
                            {{ $t('projects:reports.milestones') }}
                        </h3>
                        <ul class="divide-y rounded-lg border">
                            <li
                                v-for="(m, i) in r.figures.milestones"
                                :key="i"
                                class="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2"
                                :data-test="`milestone-${r.id}`"
                            >
                                <span class="me-auto" dir="auto">{{
                                    m.name
                                }}</span>
                                <span
                                    class="inline-flex items-center gap-1"
                                    :class="
                                        m.status === 'reached'
                                            ? 'text-success'
                                            : 'text-muted-foreground'
                                    "
                                >
                                    <CircleCheck
                                        v-if="m.status === 'reached'"
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                    <CircleDashed
                                        v-else
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                    {{
                                        m.status === 'reached'
                                            ? $t('projects:plan.reached')
                                            : $t(
                                                  'projects:reports.milestone_open',
                                              )
                                    }}
                                </span>
                                <bdi class="tabular-nums">{{
                                    formatDay(m.due_date)
                                }}</bdi>
                            </li>
                        </ul>
                        <p
                            v-if="r.figures.milestones_truncated"
                            class="text-xs text-muted-foreground"
                            :data-test="`milestones-truncated-${r.id}`"
                        >
                            {{ $t('projects:reports.milestones_truncated') }}
                        </p>
                    </div>

                    <p
                        class="text-xs text-muted-foreground"
                        :data-test="`figures-note-${r.id}`"
                    >
                        {{
                            $t(
                                r.status === 'approved'
                                    ? 'projects:reports.figures_sealed'
                                    : 'projects:reports.figures_live',
                            )
                        }}
                        <bdi>{{ formatDateTime(r.figures.as_of) }}</bdi>.
                        {{
                            $t(
                                r.status === 'approved'
                                    ? 'projects:reports.figures_sealed_hint'
                                    : 'projects:reports.figures_live_hint',
                            )
                        }}
                    </p>
                </section>

                <div
                    v-if="r.mails_sent > 0 || r.mails_failed > 0"
                    class="space-y-1 text-sm"
                    :data-test="`mails-${r.id}`"
                >
                    <p
                        v-if="r.mails_sent > 0 && r.last_sent_at"
                        class="flex items-center gap-1.5"
                        :data-test="`mails-sent-${r.id}`"
                    >
                        <Mail class="size-4 shrink-0" aria-hidden="true" />
                        {{
                            $t('projects:reports.mails_sent', {
                                count: r.mails_sent,
                                date: formatDateTime(r.last_sent_at),
                            })
                        }}
                    </p>
                    <p
                        v-if="r.mails_failed > 0"
                        class="flex items-center gap-1.5 font-medium text-warning"
                        role="status"
                        :data-test="`mails-failed-${r.id}`"
                    >
                        <TriangleAlert
                            class="size-4 shrink-0"
                            aria-hidden="true"
                        />
                        {{
                            $t('projects:reports.mails_failed', {
                                count: r.mails_failed,
                            })
                        }}
                    </p>
                </div>

                <div
                    v-if="r.status === 'approved' || can.manage || can.approve"
                    class="flex flex-wrap gap-2"
                >
                    <template v-if="r.status === 'draft'">
                        <Button
                            v-if="can.manage"
                            size="sm"
                            variant="outline"
                            :data-test="`edit-${r.id}`"
                            @click="start(r)"
                        >
                            <Pencil class="size-4" />
                            {{ $t('projects:edit') }}
                        </Button>
                        <Button
                            v-if="can.manage"
                            size="sm"
                            variant="outline"
                            :data-test="`delete-${r.id}`"
                            @click="
                                act(
                                    r,
                                    'destroy',
                                    $t('projects:reports.confirm_delete', {
                                        period: period(r),
                                    }),
                                )
                            "
                        >
                            <Trash2 class="size-4" />
                            {{ $t('projects:reports.delete') }}
                        </Button>
                        <Button
                            v-if="can.approve"
                            size="sm"
                            :data-test="`approve-${r.id}`"
                            @click="act(r, 'approve', approveText(r))"
                        >
                            <Check class="size-4" />
                            {{ $t('projects:reports.approve') }}
                        </Button>
                    </template>
                    <Button
                        v-else-if="can.manage && latest(r)"
                        size="sm"
                        variant="outline"
                        :data-test="`version-${r.id}`"
                        @click="act(r, 'newVersion')"
                    >
                        <Plus class="size-4" />
                        {{ $t('projects:reports.new_version') }}
                    </Button>
                    <Button
                        v-if="r.status === 'approved' && can.send"
                        size="sm"
                        variant="outline"
                        :data-test="`send-${r.id}`"
                        @click="startSend(r)"
                    >
                        <Mail class="size-4" />
                        {{ $t('projects:reports.send') }}
                    </Button>
                    <Button
                        v-if="r.status === 'approved'"
                        as-child
                        size="sm"
                        variant="outline"
                    >
                        <a
                            :href="
                                StatusReportController.pdf.url([
                                    project.id,
                                    r.id,
                                ])
                            "
                            :data-test="`pdf-${r.id}`"
                        >
                            <FileDown class="size-4" />
                            {{ $t('projects:reports.download_pdf') }}
                        </a>
                    </Button>
                    <PdfPreview
                        v-if="r.status === 'approved'"
                        :url="
                            StatusReportController.pdf.url([project.id, r.id])
                        "
                        :name="`${$t('projects:reports.title')} ${period(r)}`"
                        ><Button
                            size="sm"
                            variant="ghost"
                            :data-test="`preview-${r.id}`"
                            >{{ $t('core:preview.open') }}</Button
                        ></PdfPreview
                    >
                </div>
                <InputError :message="refusals[r.id]" />
            </li>
        </ul>
        <p
            v-if="reports.length >= LIST_LIMIT"
            class="text-sm text-muted-foreground"
            data-test="reports-capped"
        >
            {{ $t('projects:reports.capped', { count: LIST_LIMIT }) }}
        </p>
    </div>

    <FormDialog
        v-model:open="open"
        :title="
            $t(
                editing
                    ? 'projects:reports.edit_title'
                    : 'projects:reports.new_title',
            )
        "
        :description="editing ? period(editing) : undefined"
        :save="$t('projects:save')"
        :processing="form.processing"
        @submit="submit"
    >
        <template v-if="!editing">
            <TextField
                v-model="form.period_from"
                name="period_from"
                type="date"
                :label="$t('projects:reports.field.period_from')"
                :errors="errors"
                required
            />
            <TextField
                v-model="form.period_to"
                name="period_to"
                type="date"
                :label="$t('projects:reports.field.period_to')"
                :errors="errors"
                required
            />
        </template>
        <SelectField
            v-model="form.health"
            name="health"
            :label="$t('projects:reports.field.health')"
            :errors="errors"
            :options="healthOptions"
        />
        <div v-if="light" class="space-y-1 sm:col-span-2">
            <p
                v-if="light.by_rules"
                class="text-xs text-muted-foreground"
                data-test="health-note"
            >
                {{
                    $t('projects:reports.health_note', {
                        amber: $t('projects:health.amber_other'),
                        red: $t('projects:health.red_other'),
                    })
                }}
            </p>
            <HealthReasons :reasons="[]" :unknown="light.unknown" />
        </div>
        <div v-if="ai && editing" class="space-y-2 sm:col-span-2">
            <div class="flex flex-wrap items-center gap-3">
                <Button
                    type="button"
                    variant="outline"
                    :disabled="suggesting"
                    data-test="suggest"
                    @click="suggest"
                >
                    <Sparkles class="size-4" aria-hidden="true" />
                    {{
                        suggesting
                            ? $t('projects:reports.ai.busy')
                            : $t('projects:reports.ai.suggest')
                    }}
                </Button>
                <span class="text-sm text-muted-foreground">{{
                    $t('projects:reports.ai.only_empty')
                }}</span>
            </div>
            <p
                v-if="suggested.length > 0"
                class="flex items-start gap-2 text-sm"
                role="status"
                data-test="suggest-note"
            >
                <Sparkles class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                <span>{{ $t('projects:reports.ai.note') }}</span>
            </p>
            <InputError
                :message="suggestError ?? undefined"
                data-test="suggest-error"
            />
        </div>
        <TextareaField
            v-for="key in TEXTS"
            :key="key"
            v-model="form[key]"
            :name="key"
            :label="$t(`projects:reports.field.${key}`)"
            :errors="errors"
            :maxlength="4000"
            class="sm:col-span-2"
        />
        <InputError :message="errors.report" class="sm:col-span-2" />
    </FormDialog>

    <FormDialog
        v-model:open="sendOpen"
        :title="$t('projects:reports.send_title')"
        :description="sending ? period(sending) : undefined"
        :save="$t('projects:reports.send')"
        :processing="mail.processing || mail.recipients.length === 0"
        @submit="sendNow"
    >
        <template v-if="sending">
            <p
                v-if="contacts.length === 0"
                class="text-sm sm:col-span-2"
                data-test="send-none"
            >
                {{ $t('projects:reports.send_none') }}
            </p>
            <fieldset v-else class="space-y-1 sm:col-span-2">
                <legend class="mb-1 text-sm font-medium">
                    {{ $t('projects:reports.send_recipients') }}
                </legend>
                <label
                    v-for="c in contacts"
                    :key="c"
                    class="flex min-h-10 items-center gap-3 text-sm"
                    ><input
                        v-model="mail.recipients"
                        type="checkbox"
                        class="size-5"
                        :value="c"
                        :disabled="
                            mail.recipients.length >= MAX_RECIPIENTS &&
                            !mail.recipients.includes(c)
                        "
                        :data-test="`contact-${c}`"
                    /><bdi>{{ c }}</bdi></label
                >
            </fieldset>
            <InputError class="sm:col-span-2" :message="recipientError" />
            <TextareaField
                v-model="mail.note"
                name="note"
                :label="$t('projects:reports.send_note')"
                :errors="mailErrors"
                :rows="3"
                :maxlength="1000"
                class="sm:col-span-2"
            />
            <p
                v-if="mail.recipients.length > 0"
                class="text-sm sm:col-span-2"
                data-test="send-confirm"
            >
                {{
                    $t('projects:reports.send_confirm', {
                        period: period(sending),
                        version: sending.version,
                        count: mail.recipients.length,
                        addresses: mail.recipients.join(', '),
                    })
                }}
            </p>
        </template>
    </FormDialog>
</template>
