<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { History as HistoryIcon } from '@lucide/vue';
import CompanyController from '@/actions/Modules/Crm/Http/CompanyController';
import HistoryController from '@/actions/Modules/Crm/Http/HistoryController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { formatDay, formatMoney } from '@/i18n/formats';
import { t } from '@/i18n/strings';

type Event = {
    day: string;
    kind: string;
    text: string;
    args: Record<string, string | number>;
    href: string;
    /** A document, not a page. */
    file: boolean;
    amount_minor: number | null;
    currency: string | null;
};

const props = defineProps<{
    company: { id: string; name: string };
    history: {
        data: Event[];
        page: number;
        pages: number;
        kinds: string[];
        years: string[];
    };
    kind: string | null;
    year: string | null;
}>();

defineOptions({
    layout: (page: { company: { id: string; name: string } }) => ({
        breadcrumbs: [
            { title: t('crm:title'), href: CompanyController.index() },
            {
                title: page.company.name,
                href: CompanyController.show(page.company.id),
            },
            {
                title: t('crm:history.title'),
                href: HistoryController.show(page.company.id),
            },
        ],
    }),
});

/** The address of this list with another choice; what is not chosen is not in it. */
function address(change: {
    kind?: string | null;
    year?: string | null;
    page?: number;
}): string {
    const { kind, year } = { kind: props.kind, year: props.year, ...change };

    return HistoryController.show.url(props.company.id, {
        query: {
            ...(kind ? { kind } : {}),
            ...(year ? { year } : {}),
            ...(change.page && change.page > 1 ? { page: change.page } : {}),
        },
    });
}

function choose(field: 'kind' | 'year', event: globalThis.Event): void {
    router.get(
        address({ [field]: (event.target as HTMLSelectElement).value || null }),
        {},
        { preserveState: true, preserveScroll: true, replace: true },
    );
}
</script>

<template>
    <Head :title="`${company.name}: ${$t('crm:history.title')}`" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('crm:history.title')"
            :description="$t('crm:history.description')"
        />

        <div class="flex flex-wrap items-end gap-4 text-sm">
            <label class="grid gap-1">
                <span class="font-medium">{{ $t('crm:history.kind') }}</span>
                <select
                    :value="kind ?? ''"
                    class="min-h-10 rounded-md border bg-background px-3"
                    data-test="history-kind"
                    @change="choose('kind', $event)"
                >
                    <option value="">{{ $t('crm:history.all_kinds') }}</option>
                    <option v-for="k in history.kinds" :key="k" :value="k">
                        {{ $t(`${k}:title`) }}
                    </option>
                </select>
            </label>
            <label class="grid gap-1">
                <span class="font-medium">{{ $t('crm:history.year') }}</span>
                <select
                    :value="year ?? ''"
                    class="min-h-10 rounded-md border bg-background px-3"
                    data-test="history-year"
                    @change="choose('year', $event)"
                >
                    <option value="">{{ $t('crm:history.all_years') }}</option>
                    <option v-for="y in history.years" :key="y" :value="y">
                        {{ y }}
                    </option>
                </select>
            </label>
        </div>

        <EmptyState
            v-if="history.data.length === 0"
            :icon="HistoryIcon"
            :title="
                kind || year
                    ? $t('crm:history.none_found')
                    : $t('crm:history.empty')
            "
        />
        <ol
            v-else
            class="divide-y rounded-lg border text-sm"
            data-test="client-history"
        >
            <li
                v-for="(e, i) in history.data"
                :key="i"
                class="flex flex-wrap items-baseline gap-x-4 gap-y-1 px-4 py-2.5"
            >
                <bdi class="w-28 shrink-0 text-muted-foreground tabular-nums">{{
                    formatDay(e.day)
                }}</bdi>
                <span class="min-w-0 grow basis-64">
                    <component
                        :is="e.file ? 'a' : Link"
                        :href="e.href"
                        class="text-link underline-offset-4 hover:underline"
                        ><bdi>{{ $t(e.text, e.args) }}</bdi></component
                    >
                </span>
                <span class="text-muted-foreground">{{
                    $t(`${e.kind}:title`)
                }}</span>
                <bdi
                    v-if="e.amount_minor !== null && e.currency"
                    class="w-36 shrink-0 text-end tabular-nums"
                    >{{ formatMoney(e.amount_minor, e.currency) }}</bdi
                >
            </li>
        </ol>

        <nav
            v-if="history.pages > 1"
            class="flex flex-wrap items-center gap-3 text-sm"
        >
            <Button v-if="history.page > 1" as-child variant="secondary"
                ><Link :href="address({ page: history.page - 1 })">{{
                    $t('core:audit.page.previous')
                }}</Link></Button
            >
            <span>{{
                $t('core:audit.page.page_of', {
                    page: history.page,
                    pages: history.pages,
                })
            }}</span>
            <Button
                v-if="history.page < history.pages"
                as-child
                variant="secondary"
                ><Link :href="address({ page: history.page + 1 })">{{
                    $t('core:audit.page.next')
                }}</Link></Button
            >
        </nav>
    </div>
</template>
