<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ScrollText } from '@lucide/vue';
import { computed, reactive } from 'vue';
import RuleController from '@/actions/Modules/Automation/Http/RuleController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import RunLog from '../components/RunLog.vue';
import type { Run } from '../types';

type Filters = Partial<
    Record<'from' | 'to' | 'rule' | 'status' | 'item' | 'run', string | null>
>;

const props = defineProps<{
    runs: {
        data: (Run & {
            rule: { id: string; name: string };
            project: string | null;
            trigger: string | null;
            link: string | null;
        })[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    rules: { id: string; name: string }[];
    filters: Filters;
    statuses: string[];
    canManage: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('automation:title'), href: RuleController.index() },
            { title: t('automation:log.title'), href: RuleController.runs() },
        ],
    }),
});

const form = reactive({
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
    rule: props.filters.rule ?? '',
    status: props.filters.status ?? '',
    item: props.filters.item ?? '',
});
const page = usePage();
const errors = computed(
    () => (page.props.errors ?? {}) as Record<string, string | undefined>,
);
const filtered = computed(() =>
    Object.values(props.filters).some((v) => v !== null && v !== ''),
);
const ruleOptions = computed(() => [
    { value: '', text: t('automation:log.all_rules') },
    ...props.rules.map((r) => ({ value: r.id, text: r.name })),
]);
const statusOptions = computed(() => [
    { value: '', text: t('automation:log.all_status') },
    ...props.statuses.map((s) => ({
        value: s,
        text: t(`automation:status.${s}`),
    })),
]);

function apply(): void {
    router.get(
        RuleController.runs.url(),
        Object.fromEntries(Object.entries(form).filter(([, v]) => v !== '')),
        { preserveScroll: true, preserveState: true },
    );
}
</script>

<template>
    <Head :title="$t('automation:log.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('automation:log.title')"
            :description="$t('automation:log.description')"
        />
        <form
            class="grid gap-4 rounded-lg border p-4 sm:grid-cols-2 lg:grid-cols-3"
            data-test="run-filters"
            @submit.prevent="apply"
        >
            <SelectField
                v-model="form.rule"
                name="rule"
                :label="$t('automation:log.rule')"
                :options="ruleOptions"
                :errors="errors"
            />
            <SelectField
                v-model="form.status"
                name="status"
                :label="$t('automation:log.status')"
                :options="statusOptions"
                :errors="errors"
            />
            <TextField
                v-model="form.item"
                name="item"
                :label="$t('automation:log.item')"
                :errors="errors"
            />
            <TextField
                v-model="form.from"
                name="from"
                type="date"
                :label="$t('automation:log.from')"
                :errors="errors"
            />
            <TextField
                v-model="form.to"
                name="to"
                type="date"
                :label="$t('automation:log.to')"
                :errors="errors"
            />
            <div class="flex items-end gap-2">
                <Button type="submit" variant="secondary">{{
                    $t('automation:log.apply')
                }}</Button>
                <Button v-if="filtered" as-child variant="ghost">
                    <Link :href="RuleController.runs.url()">{{
                        $t('automation:log.reset')
                    }}</Link>
                </Button>
            </div>
        </form>

        <p
            v-if="runs.data.length === 0 && filtered"
            class="text-sm text-muted-foreground"
            role="status"
        >
            {{ $t('automation:log.none') }}
        </p>
        <EmptyState
            v-else-if="runs.data.length === 0"
            :icon="ScrollText"
            :title="$t('automation:log.empty')"
            :description="$t('automation:log.empty_hint')"
        >
            <Button v-if="canManage" as-child>
                <Link :href="RuleController.create.url()">{{
                    $t('automation:log.templates')
                }}</Link>
            </Button>
        </EmptyState>
        <ul v-else class="divide-y rounded-lg border" data-test="runs">
            <li v-for="r in runs.data" :key="r.id" class="space-y-2 p-4">
                <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                    <Link
                        class="font-medium text-link underline-offset-4 hover:underline"
                        :href="RuleController.show.url(r.rule.id)"
                        ><bdi>{{ r.rule.name }}</bdi></Link
                    >
                    <Badge
                        :variant="
                            ['failed', 'stopped'].includes(r.status)
                                ? 'destructive'
                                : 'secondary'
                        "
                        >{{ $t(`automation:status.${r.status}`) }}</Badge
                    >
                    <bdi class="text-sm tabular-nums">{{
                        formatDateTime(r.at)
                    }}</bdi>
                </div>
                <p
                    class="flex flex-wrap gap-x-4 gap-y-1 text-sm text-muted-foreground"
                >
                    <span>{{
                        r.trigger
                            ? $t('automation:log.started', {
                                  trigger: $t(r.trigger),
                              })
                            : $t('automation:gone')
                    }}</span>
                    <Link
                        v-if="r.item && r.link"
                        class="text-link underline-offset-4 hover:underline"
                        :href="r.link"
                        ><bdi>{{ r.item }}</bdi></Link
                    >
                    <bdi v-else-if="r.item">{{ r.item }}</bdi>
                    <bdi v-if="r.person">{{ r.person }}</bdi>
                    <bdi>{{ r.project ?? $t('automation:everywhere') }}</bdi>
                    <span v-if="r.resume_at">{{
                        $t('automation:next', {
                            time: formatDateTime(r.resume_at),
                        })
                    }}</span>
                </p>
                <p v-if="r.status === 'skipped' && r.log[0]" class="text-sm">
                    <bdi>{{ r.log[0].what }}</bdi>
                </p>
                <RunLog v-else-if="r.log.length > 0" :log="r.log" />
            </li>
        </ul>

        <nav
            v-if="runs.last_page > 1"
            class="flex flex-wrap items-center gap-3"
            :aria-label="$t('automation:log.title')"
        >
            <Button
                v-if="runs.prev_page_url"
                as-child
                variant="secondary"
                size="sm"
                ><Link :href="runs.prev_page_url">{{
                    $t('automation:log.previous')
                }}</Link></Button
            >
            <Button
                v-if="runs.next_page_url"
                as-child
                variant="secondary"
                size="sm"
                ><Link :href="runs.next_page_url">{{
                    $t('automation:log.next')
                }}</Link></Button
            >
        </nav>
    </div>
</template>
