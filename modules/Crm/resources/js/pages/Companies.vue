<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import CompanyController from '@/actions/Modules/Crm/Http/CompanyController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import ScrollCue from '@/components/ScrollCue.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { t, useStrings } from '@/i18n/strings';
import { handedFile } from '@/lib/assistant';
import { countryName } from '@/lib/countries';
import CompanyDialog from '../components/CompanyDialog.vue';
import ImportDialog from '../components/ImportDialog.vue';
import type { CompanyFormMeta } from '../types';

type Row = {
    id: string;
    number: string;
    name: string;
    kind: string;
    city: string | null;
    country: string | null;
};

const props = defineProps<{
    companies: {
        data: Row[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    search: string;
    status: 'active' | 'archived';
    /** Clients whose tax status does not go with their country (S-1791). */
    misfits: number;
    /** Only those are listed. */
    check: boolean;
    /** Customers whose person in charge has left, and whether only those are listed (S-2002). */
    left: number;
    orphans: boolean;
    form: CompanyFormMeta;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('crm:title'), href: CompanyController.index() },
        ],
    }),
});

const { locale } = useStrings();
// Nothing was looked for: there are no clients yet.
const none = computed(
    () =>
        !props.search &&
        !props.check &&
        !props.orphans &&
        props.status === 'active',
);
const open = ref(false);
const importing = ref(false);
const search = ref(props.search);

// A list given to the assistant (S-1864) goes on here.
onMounted(() => {
    if (handedFile.value && props.form.can.create) {
        importing.value = true;
    }
});

function find(status: string): void {
    router.get(
        CompanyController.index.url(),
        { search: search.value || undefined, status },
        { preserveState: true, replace: true },
    );
}
</script>

<template>
    <Head :title="$t('crm:title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('crm:title')"
                about="client"
                :description="$t('crm:description')"
            />
            <div v-if="form.can.create" class="flex flex-wrap gap-2">
                <Button
                    variant="secondary"
                    class="min-h-10"
                    data-test="import-companies"
                    @click="importing = true"
                    >{{ $t('crm:import') }}</Button
                >
                <Button
                    class="min-h-10"
                    data-test="new-company"
                    @click="open = true"
                >
                    <Plus class="size-4" />
                    {{ $t('crm:new') }}
                </Button>
            </div>
        </div>

        <form
            class="flex flex-wrap gap-2"
            role="search"
            @submit.prevent="find(status)"
        >
            <Input
                v-model="search"
                type="search"
                class="max-w-sm"
                :placeholder="$t('crm:search')"
                :aria-label="$t('crm:search')"
            />
            <Button
                v-for="s in ['active', 'archived'] as const"
                :key="s"
                type="button"
                :variant="s === status ? 'secondary' : 'outline'"
                :aria-pressed="s === status"
                @click="find(s)"
            >
                {{ $t(`crm:show_${s}`) }}
            </Button>
        </form>

        <div
            v-if="misfits > 0"
            class="flex flex-wrap items-center gap-2 rounded-input border border-warning px-3 py-2 text-sm"
            data-test="tax-misfits"
        >
            <span>{{ $t('crm:tax_check.found', { count: misfits }) }}</span>
            <Button as-child variant="secondary" size="sm">
                <Link
                    :href="
                        CompanyController.index(
                            check ? {} : { query: { tax: 'check' } },
                        )
                    "
                    >{{
                        $t(check ? 'crm:tax_check.all' : 'crm:tax_check.show')
                    }}</Link
                >
            </Button>
        </div>

        <div
            v-if="left > 0"
            class="flex flex-wrap items-center gap-2 rounded-input border border-warning px-3 py-2 text-sm"
            data-test="owner-left"
        >
            <span>{{ $t('crm:owner.left', { count: left }) }}</span>
            <Button as-child variant="secondary" size="sm">
                <Link
                    :href="
                        CompanyController.index(
                            orphans ? {} : { query: { owner: 'left' } },
                        )
                    "
                    >{{
                        $t(orphans ? 'crm:tax_check.all' : 'crm:tax_check.show')
                    }}</Link
                >
            </Button>
        </div>

        <EmptyState
            v-if="companies.data.length === 0"
            :title="$t('crm:empty')"
            :description="none ? $t('core:what.client.is') : undefined"
        >
            <Button
                v-if="form.can.create && none"
                data-test="new-company-empty"
                @click="open = true"
                >{{ $t('crm:new') }}</Button
            >
        </EmptyState>
        <ScrollCue v-else>
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="column in ['number', 'name', 'kind', 'city']"
                            :key="column"
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t(`crm:field.${column}`) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="company in companies.data"
                        :key="company.id"
                        class="border-t"
                    >
                        <td class="px-4 py-3 whitespace-nowrap">
                            <bdi class="font-mono text-xs tabular-nums">{{
                                company.number
                            }}</bdi>
                        </td>
                        <td class="px-4 py-3 font-medium">
                            <Link
                                :href="CompanyController.show(company.id)"
                                class="inline-flex min-h-6 items-center text-link underline-offset-4 hover:underline pointer-coarse:min-h-10"
                                dir="auto"
                                >{{ company.name }}</Link
                            >
                        </td>
                        <td class="px-4 py-3">
                            {{ $t(`crm:kind.${company.kind}`) }}
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap">
                            <bdi>{{
                                [
                                    company.city,
                                    company.country &&
                                        countryName(company.country, locale),
                                ]
                                    .filter(Boolean)
                                    .join(', ')
                            }}</bdi>
                        </td>
                    </tr>
                </tbody>
            </table>
        </ScrollCue>

        <div
            v-if="companies.prev_page_url || companies.next_page_url"
            class="flex gap-2"
        >
            <Button v-if="companies.prev_page_url" as-child variant="secondary">
                <Link :href="companies.prev_page_url">{{
                    $t('crm:previous')
                }}</Link>
            </Button>
            <Button v-if="companies.next_page_url" as-child variant="secondary">
                <Link :href="companies.next_page_url">{{
                    $t('crm:next')
                }}</Link>
            </Button>
        </div>
    </div>

    <CompanyDialog v-model:open="open" :meta="form" />
    <ImportDialog
        v-if="form.can.create"
        v-model:open="importing"
        :meta="form"
    />
</template>
