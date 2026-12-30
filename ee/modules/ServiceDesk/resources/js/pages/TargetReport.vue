<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import TargetReportController from '@/actions/Modules/ServiceDesk/Http/TargetReportController';
import TargetsController from '@/actions/Modules/ServiceDesk/Http/TargetsController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime, formatNumber } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import DeskTabs from '../components/DeskTabs.vue';

/** How many targets were met, by customer and contract (S-1907). Never by person. */
type Figure = {
    met: number;
    due: number;
    late: number;
    percent: number | null;
};
type Row = {
    company_id: string;
    company: string;
    contract_id: string | null;
    contract: string | null;
    reply: Figure;
    solve: Figure;
    median_reply_minutes: number | null;
};
type Late = {
    id: string;
    number: string;
    subject: string;
    late_minutes: number;
    target_minutes: number;
    missed_at: string;
    ended_at: string | null;
    pauses: {
        why: 'waiting' | 'said_solved' | 'status';
        status: string | null;
        from: string;
        to: string | null;
    }[];
};

const props = defineProps<{
    from: string;
    to: string;
    rows: Row[];
    late: {
        company_id: string;
        contract_id: string | null;
        kind: 'reply' | 'solve';
        requests: Late[];
        most: number;
    } | null;
    /** Whether any request ever had a target. */
    any: boolean;
    may: { kinds: boolean; targets: boolean; settings: boolean };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('servicedesk:module_name'),
                href: DeskController.index(),
            },
            {
                title: t('servicedesk:report.title'),
                href: TargetReportController.index(),
            },
        ],
    }),
});

const from = ref(props.from);
const to = ref(props.to);
const kinds = ['reply', 'solve'] as const;
const span = computed(() => ({ from: props.from, to: props.to }));
const of = computed(() =>
    props.rows.find(
        (r) =>
            r.company_id === props.late?.company_id &&
            r.contract_id === props.late?.contract_id,
    ),
);

function show(): void {
    router.get(
        TargetReportController.index.url(),
        { from: from.value, to: to.value },
        { preserveState: true },
    );
}

const lateOf = (row: Row, kind: 'reply' | 'solve') =>
    TargetReportController.index.url({
        query: {
            ...span.value,
            late: kind,
            company_id: row.company_id,
            contract_id: row.contract_id ?? undefined,
        },
    });
</script>

<template>
    <Head :title="$t('servicedesk:report.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('servicedesk:report.title')"
            :description="$t('servicedesk:report.description')"
        />
        <DeskTabs
            current="report"
            requests
            :kinds="may.kinds"
            :targets="may.targets"
            :settings="may.settings"
        />

        <EmptyState
            v-if="!any"
            :title="$t('servicedesk:report.none')"
            :description="
                $t(
                    may.targets
                        ? 'servicedesk:report.none_hint'
                        : 'servicedesk:report.none_ask',
                )
            "
        >
            <Button v-if="may.targets" as-child
                ><Link :href="TargetsController.index()">{{
                    $t('servicedesk:report.set')
                }}</Link></Button
            >
        </EmptyState>
        <template v-else>
            <form class="flex flex-wrap items-end gap-4" @submit.prevent="show">
                <TextField
                    v-model="from"
                    name="from"
                    type="date"
                    :label="$t('servicedesk:report.from')"
                    :errors="{}"
                    required
                />
                <TextField
                    v-model="to"
                    name="to"
                    type="date"
                    :label="$t('servicedesk:report.to')"
                    :errors="$page.props.errors"
                    required
                />
                <Button type="submit" variant="secondary">{{
                    $t('servicedesk:report.show')
                }}</Button>
                <Button as-child variant="ghost"
                    ><a
                        :href="
                            TargetReportController.export.url({ query: span })
                        "
                        data-test="export-report"
                        >{{ $t('servicedesk:report.export') }}</a
                    ></Button
                >
            </form>

            <p
                v-if="rows.length === 0"
                class="text-muted-foreground"
                data-test="report-empty"
            >
                {{ $t('servicedesk:report.empty') }}
            </p>
            <div v-else class="relative overflow-x-auto rounded-lg border">
                <table class="w-full text-sm" data-test="report">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th
                                v-for="c in ['company', 'contract']"
                                :key="c"
                                scope="col"
                                class="px-3 py-2 text-start font-medium"
                            >
                                {{ $t(`servicedesk:report.${c}`) }}
                            </th>
                            <th
                                v-for="k in kinds"
                                :key="k"
                                scope="col"
                                class="px-3 py-2 text-start font-medium"
                            >
                                {{ $t(`servicedesk:clock.${k}`) }}
                            </th>
                            <th
                                scope="col"
                                class="px-3 py-2 text-end font-medium"
                            >
                                {{ $t('servicedesk:report.median') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="r in rows"
                            :key="`${r.company_id}-${r.contract_id}`"
                            class="border-t"
                        >
                            <td class="px-3 py-2">
                                <bdi>{{ r.company }}</bdi>
                            </td>
                            <td class="px-3 py-2">
                                <bdi v-if="r.contract">{{ r.contract }}</bdi>
                                <span v-else class="text-muted-foreground">{{
                                    $t('servicedesk:report.no_contract')
                                }}</span>
                            </td>
                            <td
                                v-for="k in kinds"
                                :key="k"
                                class="px-3 py-2 tabular-nums"
                            >
                                <template v-if="r[k].due > 0">
                                    {{
                                        $t('servicedesk:report.of', {
                                            met: r[k].met,
                                            due: r[k].due,
                                        })
                                    }}
                                    <strong
                                        v-if="r[k].percent !== null"
                                        class="ms-2 font-medium"
                                        >{{
                                            $t('servicedesk:report.percent', {
                                                percent: formatNumber(
                                                    r[k].percent,
                                                    1,
                                                ),
                                            })
                                        }}</strong
                                    >
                                    <Link
                                        v-if="r[k].late > 0"
                                        :href="lateOf(r, k)"
                                        preserve-scroll
                                        class="ms-2 inline-flex min-h-6 items-center text-destructive underline underline-offset-4"
                                        :data-test="`late-${k}`"
                                        >{{
                                            $t('servicedesk:report.late', {
                                                count: r[k].late,
                                            })
                                        }}</Link
                                    >
                                </template>
                                <span v-else class="text-muted-foreground">{{
                                    $t('servicedesk:report.no_due')
                                }}</span>
                            </td>
                            <td class="px-3 py-2 text-end tabular-nums">
                                <bdi v-if="r.median_reply_minutes !== null">{{
                                    formatHours(r.median_reply_minutes)
                                }}</bdi>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{ $t('servicedesk:report.hint') }}
            </p>

            <section
                v-if="late"
                class="space-y-3 rounded-lg border p-4"
                aria-labelledby="late-title"
                data-test="late-list"
            >
                <h2 id="late-title" class="font-medium">
                    {{
                        $t(`servicedesk:report.late_${late.kind}`, {
                            company: of?.company ?? '',
                        })
                    }}
                </h2>
                <p
                    v-if="late.requests.length >= late.most"
                    class="text-sm text-muted-foreground"
                >
                    {{ $t('servicedesk:report.latest', { count: late.most }) }}
                </p>
                <ul class="divide-y text-sm">
                    <li
                        v-for="r in late.requests"
                        :key="r.id"
                        class="space-y-1 py-3"
                    >
                        <p>
                            <Link
                                :href="DeskController.show(r.id)"
                                class="font-medium underline underline-offset-4"
                                ><bdi>{{ r.number }}</bdi>
                                <bdi class="ms-2">{{ r.subject }}</bdi></Link
                            >
                        </p>
                        <p>
                            {{
                                $t(
                                    r.ended_at
                                        ? 'servicedesk:report.was_late'
                                        : 'servicedesk:report.is_late',
                                    {
                                        late: formatHours(r.late_minutes),
                                        target: formatHours(r.target_minutes),
                                        due: formatDateTime(r.missed_at),
                                        done: r.ended_at
                                            ? formatDateTime(r.ended_at)
                                            : '',
                                    },
                                )
                            }}
                        </p>
                        <p
                            v-for="p in r.pauses"
                            :key="p.from"
                            class="text-muted-foreground"
                        >
                            {{
                                $t(`servicedesk:report.pause_${p.why}`, {
                                    status: p.status ?? '',
                                })
                            }}
                            {{
                                $t(
                                    p.to
                                        ? 'servicedesk:report.pause_span'
                                        : 'servicedesk:report.pause_since',
                                    {
                                        from: formatDateTime(p.from),
                                        to: p.to ? formatDateTime(p.to) : '',
                                    },
                                )
                            }}
                        </p>
                    </li>
                </ul>
            </section>
        </template>
    </div>
</template>
