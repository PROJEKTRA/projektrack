<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import RatingReportController from '@/actions/Modules/ServiceDesk/Http/RatingReportController';
import SettingsController from '@/actions/Modules/ServiceDesk/Http/SettingsController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDate, formatNumber } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import DeskTabs from '../components/DeskTabs.vue';

/** How satisfied customers are, by month, customer and kind of request (S-2005). Never by person. */
type Figure = {
    satisfied: number;
    answers: number;
    questions: number;
    percent: number | null;
};
type Row = Figure & { id: string; name: string };

const props = defineProps<{
    from: string;
    to: string;
    only: { company_id: string | null; request_type_id: string | null };
    total: Figure;
    months: Row[];
    customers: Row[];
    kinds: Row[];
    answers: {
        id: string;
        number: string;
        company: string;
        kind: string | null;
        closed_at: string;
        score: number;
        comment: string | null;
    }[];
    most: number;
    /** Whether anybody was ever asked. */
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
                title: t('servicedesk:satisfaction.title'),
                href: RatingReportController.index(),
            },
        ],
    }),
});

const from = ref(props.from);
const to = ref(props.to);
const query = computed(() => ({
    from: props.from,
    to: props.to,
    company_id: props.only.company_id ?? undefined,
    request_type_id: props.only.request_type_id ?? undefined,
}));
const tables = computed(() => [
    { key: 'month', rows: props.months.length > 1 ? props.months : [] },
    { key: 'company', rows: props.customers },
    { key: 'kind', rows: props.kinds },
]);
/** A click on a customer or a kind shows only this one. */
const narrow = (key: string, id: string) =>
    key === 'month' || id === ''
        ? null
        : RatingReportController.index.url({
              query: {
                  ...query.value,
                  [key === 'company' ? 'company_id' : 'request_type_id']: id,
              },
          });
const said = (f: Figure) =>
    f.percent === null
        ? ''
        : t('servicedesk:satisfaction.share', {
              percent: formatNumber(f.percent),
          });

function show(): void {
    router.get(
        RatingReportController.index.url(),
        { ...query.value, from: from.value, to: to.value },
        { preserveState: true },
    );
}
</script>

<template>
    <Head :title="$t('servicedesk:satisfaction.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('servicedesk:satisfaction.title')"
            about="rating"
            :description="$t('servicedesk:satisfaction.description')"
        />
        <DeskTabs
            current="satisfaction"
            requests
            :kinds="may.kinds"
            :targets="may.targets"
            :settings="may.settings"
        />

        <EmptyState
            v-if="!any"
            :title="$t('servicedesk:satisfaction.none')"
            :description="
                $t(
                    may.settings
                        ? 'servicedesk:satisfaction.none_hint'
                        : 'servicedesk:satisfaction.none_ask',
                )
            "
        >
            <Button v-if="may.settings" as-child
                ><Link :href="SettingsController.edit()">{{
                    $t('servicedesk:settings.title')
                }}</Link></Button
            >
        </EmptyState>
        <template v-else>
            <form class="flex flex-wrap items-end gap-4" @submit.prevent="show">
                <TextField
                    v-model="from"
                    name="from"
                    type="date"
                    :label="$t('servicedesk:satisfaction.from')"
                    :errors="{}"
                    required
                />
                <TextField
                    v-model="to"
                    name="to"
                    type="date"
                    :label="$t('servicedesk:satisfaction.to')"
                    :errors="$page.props.errors"
                    required
                />
                <Button type="submit" variant="secondary">{{
                    $t('servicedesk:satisfaction.show')
                }}</Button>
                <Button as-child variant="ghost"
                    ><a
                        :href="RatingReportController.export.url({ query })"
                        data-test="export-satisfaction"
                        >{{ $t('servicedesk:satisfaction.export') }}</a
                    ></Button
                >
                <Button
                    v-if="only.company_id || only.request_type_id"
                    as-child
                    variant="ghost"
                    ><Link
                        :href="
                            RatingReportController.index.url({
                                query: { from: props.from, to: props.to },
                            })
                        "
                        >{{ $t('servicedesk:satisfaction.all') }}</Link
                    ></Button
                >
            </form>

            <p class="text-lg" role="status" data-test="satisfaction-total">
                <strong v-if="total.percent !== null" class="me-2">{{
                    said(total)
                }}</strong>
                {{
                    $t('servicedesk:satisfaction.of', {
                        answers: total.answers,
                        questions: total.questions,
                    })
                }}
            </p>

            <template v-for="table in tables" :key="table.key">
                <div
                    v-if="table.rows.length > 0"
                    class="relative overflow-x-auto rounded-lg border"
                >
                    <table
                        class="w-full text-sm"
                        :data-test="`by-${table.key}`"
                    >
                        <thead class="bg-muted/50 text-muted-foreground">
                            <tr>
                                <th
                                    v-for="(c, i) in [
                                        table.key,
                                        'percent',
                                        'satisfied',
                                        'answers',
                                        'questions',
                                    ]"
                                    :key="c"
                                    scope="col"
                                    class="px-3 py-2 font-medium"
                                    :class="i === 0 ? 'text-start' : 'text-end'"
                                >
                                    {{ $t(`servicedesk:satisfaction.${c}`) }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="r in table.rows"
                                :key="r.id"
                                class="border-t"
                            >
                                <th
                                    scope="row"
                                    class="px-3 py-2 text-start font-normal"
                                >
                                    <Link
                                        v-if="narrow(table.key, r.id)"
                                        :href="narrow(table.key, r.id)!"
                                        class="inline-flex min-h-6 items-center underline underline-offset-4"
                                        ><bdi>{{ r.name }}</bdi></Link
                                    >
                                    <bdi v-else>{{ r.name }}</bdi>
                                </th>
                                <td class="px-3 py-2 text-end tabular-nums">
                                    <template v-if="r.percent !== null">{{
                                        $t('servicedesk:satisfaction.number', {
                                            percent: formatNumber(r.percent),
                                        })
                                    }}</template>
                                    <span
                                        v-else
                                        class="text-muted-foreground"
                                        >{{
                                            $t('servicedesk:satisfaction.few')
                                        }}</span
                                    >
                                </td>
                                <td
                                    v-for="c in [
                                        r.satisfied,
                                        r.answers,
                                        r.questions,
                                    ].map((n, i) => ({ n, i }))"
                                    :key="c.i"
                                    class="px-3 py-2 text-end tabular-nums"
                                >
                                    {{ formatNumber(c.n) }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </template>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{ $t('servicedesk:satisfaction.hint') }}
            </p>

            <section
                v-if="answers.length > 0"
                class="space-y-3 rounded-lg border p-4"
                aria-labelledby="answers-title"
                data-test="answers"
            >
                <h2 id="answers-title" class="font-medium">
                    {{ $t('servicedesk:satisfaction.list') }}
                </h2>
                <p
                    v-if="answers.length >= most"
                    class="text-sm text-muted-foreground"
                >
                    {{ $t('servicedesk:satisfaction.first', { count: most }) }}
                </p>
                <ul class="divide-y text-sm">
                    <li
                        v-for="a in answers"
                        :key="`${a.id}-${a.closed_at}`"
                        class="space-y-1 py-3"
                    >
                        <p class="flex flex-wrap items-center gap-x-3">
                            <strong class="font-medium">{{
                                $t('servicedesk:satisfaction.score', {
                                    score: a.score,
                                })
                            }}</strong>
                            <Link
                                :href="DeskController.show(a.id)"
                                class="inline-flex min-h-6 items-center underline underline-offset-4"
                                ><bdi>{{ a.number }}</bdi></Link
                            >
                            <bdi>{{ a.company }}</bdi>
                            <bdi v-if="a.kind">{{ a.kind }}</bdi>
                            <bdi class="text-muted-foreground">{{
                                formatDate(a.closed_at)
                            }}</bdi>
                        </p>
                        <p
                            v-if="a.comment"
                            class="break-words whitespace-pre-wrap"
                            dir="auto"
                        >
                            {{ a.comment }}
                        </p>
                    </li>
                </ul>
            </section>
        </template>
    </div>
</template>
