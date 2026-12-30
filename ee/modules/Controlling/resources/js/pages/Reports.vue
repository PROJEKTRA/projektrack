<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { Download, Mail } from '@lucide/vue';
import { computed, reactive, watch } from 'vue';
import ReportController from '@/actions/Modules/Controlling/Http/ReportController';
import ScheduleController from '@/actions/Modules/Controlling/Http/ScheduleController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import ScrollCue from '@/components/ScrollCue.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { written } from '../lib/cards';
import type { Targets } from '../lib/cards';

/** The fixed reports (S-2049): what is shown here is what the files hold. */
type Line = { cells: (string | number | null)[]; currency: string | null };
type Asked = {
    report: string | null;
    period: string | null;
    from: string;
    to: string;
    of: string | null;
};

const props = defineProps<{
    reports: { key: string; name: string; about: string; of: string[] }[];
    report: {
        name: string;
        about: string;
        from: string;
        to: string;
        columns: { name: string; kind: string }[];
        rows: Line[];
        totals: Line[];
        notes: string[];
    } | null;
    more: number;
    asked: Asked;
    problem: string | null;
    periods: string[];
    targets: Targets;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('controlling:reports.title'),
                href: ReportController.index(),
            },
        ],
    }),
});

const page = usePage();
const errors = computed(
    () => page.props.errors as Record<string, string | undefined>,
);

const asked = reactive({
    report: props.asked.report ?? '',
    period: props.asked.period ?? '',
    from: props.asked.from,
    to: props.asked.to,
    of: props.asked.of ?? '',
});
const chosen = computed(() =>
    props.reports.find((r) => r.key === asked.report),
);
const targets = computed(() =>
    (chosen.value?.of ?? []).flatMap((kind) =>
        props.targets[kind as keyof Targets].map((one) => ({
            value: `${kind}:${one.id}`,
            text: t(`controlling:cards.of_${kind}`, { name: one.name }),
        })),
    ),
);
watch(targets, (list) => {
    if (!list.some((one) => one.value === asked.of)) {
        asked.of = '';
    }
});

/** What the page shows now, for its files: never what is chosen and not shown yet. */
const shown = computed(() => query(props.asked));

function query(of: Asked | typeof asked): Record<string, string> {
    const days: Record<string, string> = of.period
        ? { period: of.period }
        : { from: of.from, to: of.to };

    return of.of ? { ...days, of: of.of } : days;
}

function show(): void {
    router.get(
        ReportController.index.url(),
        { report: asked.report, ...query(asked) },
        { preserveState: true, preserveScroll: true },
    );
}

function cell(line: Line, i: number): string {
    const value = line.cells[i];

    if (value === null) {
        return t('controlling:cards.not_known');
    }

    return typeof value === 'number'
        ? written(
              value,
              props.report?.columns[i].kind ?? '',
              line.currency ?? undefined,
          )
        : value;
}
</script>

<template>
    <Head :title="$t('controlling:reports.title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                class="max-w-3xl"
                :title="$t('controlling:reports.title')"
                :description="$t('controlling:reports.help')"
            />
            <Button as-child variant="outline" data-test="by-mail"
                ><Link :href="ScheduleController.index()"
                    ><Mail aria-hidden="true" />{{
                        $t('controlling:reports.by_mail')
                    }}</Link
                ></Button
            >
        </div>
        <EmptyState
            v-if="reports.length === 0"
            :title="$t('controlling:reports.none')"
        />
        <template v-else>
            <form class="flex flex-wrap items-end gap-3" @submit.prevent="show">
                <SelectField
                    v-model="asked.report"
                    name="report"
                    :label="$t('controlling:reports.choose')"
                    :options="
                        reports.map((r) => ({ value: r.key, text: r.name }))
                    "
                    :errors="errors"
                />
                <SelectField
                    v-model="asked.period"
                    name="period"
                    :label="$t('controlling:reports.period')"
                    :options="[
                        ...periods.map((p) => ({
                            value: p,
                            text: $t(`controlling:cards.period.${p}`),
                        })),
                        {
                            value: '',
                            text: $t('controlling:reports.period_own'),
                        },
                    ]"
                    :errors="errors"
                />
                <template v-if="asked.period === ''">
                    <TextField
                        v-model="asked.from"
                        type="date"
                        name="from"
                        :label="$t('controlling:reports.from')"
                        :errors="errors"
                        required
                    />
                    <TextField
                        v-model="asked.to"
                        type="date"
                        name="to"
                        :label="$t('controlling:reports.to')"
                        :errors="errors"
                        required
                    />
                </template>
                <SelectField
                    v-if="targets.length"
                    v-model="asked.of"
                    class="max-w-72"
                    name="of"
                    :label="$t('controlling:cards.of_label')"
                    :options="[
                        { value: '', text: $t('controlling:cards.of_all') },
                        ...targets,
                    ]"
                    :errors="errors"
                />
                <Button type="submit" data-test="show">{{
                    $t('controlling:reports.show')
                }}</Button>
            </form>

            <p v-if="problem" role="alert" data-test="problem">
                {{ problem }}
            </p>
            <section v-if="report" class="space-y-3">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="max-w-3xl">
                        <h2 class="text-lg font-medium">{{ report.name }}</h2>
                        <p class="text-sm text-muted-foreground">
                            <bdi>{{ formatDay(report.from) }}</bdi> -
                            <bdi>{{ formatDay(report.to) }}</bdi>
                        </p>
                        <p class="mt-1 text-sm" data-test="about">
                            {{ report.about }}
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-for="format in ['xlsx', 'pdf']"
                            :key="format"
                            as-child
                            variant="outline"
                            ><a
                                :href="
                                    ReportController.file.url(
                                        props.asked.report ?? '',
                                        {
                                            query: { ...shown, format },
                                        },
                                    )
                                "
                                :data-test="`file-${format}`"
                                download
                                ><Download aria-hidden="true" />{{
                                    $t(
                                        `controlling:reports.as_${format === 'xlsx' ? 'sheet' : 'pdf'}`,
                                    )
                                }}</a
                            ></Button
                        >
                    </div>
                </div>
                <p v-if="report.rows.length === 0" data-test="nothing">
                    {{ $t('controlling:reports.nothing') }}
                </p>
                <ScrollCue v-else>
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b">
                                <th
                                    v-for="(column, i) in report.columns"
                                    :key="i"
                                    scope="col"
                                    class="px-3 py-2 font-medium"
                                    :class="
                                        column.kind === 'text'
                                            ? 'text-start'
                                            : 'text-end'
                                    "
                                >
                                    {{ column.name }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="(line, r) in report.rows"
                                :key="r"
                                class="border-b"
                                data-test="row"
                            >
                                <td
                                    v-for="(column, i) in report.columns"
                                    :key="i"
                                    class="px-3 py-2"
                                    :class="
                                        column.kind === 'text'
                                            ? 'text-start'
                                            : 'text-end whitespace-nowrap tabular-nums'
                                    "
                                >
                                    <bdi>{{ cell(line, i) }}</bdi>
                                </td>
                            </tr>
                        </tbody>
                        <tfoot>
                            <tr
                                v-for="(line, r) in report.totals"
                                :key="r"
                                class="font-medium"
                                data-test="total"
                            >
                                <td
                                    v-for="(column, i) in report.columns"
                                    :key="i"
                                    class="px-3 py-2"
                                    :class="
                                        column.kind === 'text'
                                            ? 'text-start'
                                            : 'text-end whitespace-nowrap tabular-nums'
                                    "
                                >
                                    <bdi>{{ cell(line, i) }}</bdi>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </ScrollCue>
                <div class="space-y-0.5 text-xs text-muted-foreground">
                    <p v-if="more" data-test="more">
                        {{ $t('controlling:reports.more', { count: more }) }}
                    </p>
                    <p v-for="note in report.notes" :key="note">{{ note }}</p>
                </div>
            </section>
        </template>
    </div>
</template>
