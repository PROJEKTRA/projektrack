<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';

/**
 * Search, filters, order and export of a list (GS-05). The choices sit in the
 * address of the page, so a filtered list can be shared and bookmarked.
 */
const props = defineProps<{
    url: string;
    exportUrl: string;
    filters: Record<string, string>;
    statuses: { value: string; text: string }[];
    companies: { value: string; text: string }[];
    sorts: { value: string; text: string }[];
    /** Lists whose entries have a last day of validity. */
    validity?: boolean;
    /** The list has no entries: with no filter in use there is nothing to filter or to export. */
    empty?: boolean;
}>();

const current = (): Record<string, string> => ({
    q: '',
    status: '',
    company_id: '',
    from: '',
    to: '',
    valid_from: '',
    valid_to: '',
    sort: '',
    dir: '',
    ...props.filters,
});
const form = ref(current());
watch(
    () => props.filters,
    () => (form.value = current()),
);

const used = (values: Record<string, string>): Record<string, string> =>
    Object.fromEntries(Object.entries(values).filter(([, v]) => v !== ''));

function apply(): void {
    router.get(props.url, used(form.value), {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

/** Order and dates stay folded away until one of them is in use. */
const advanced = computed(() =>
    ['sort', 'dir', 'from', 'to', 'valid_from', 'valid_to'].some(
        (k) => (props.filters[k] ?? '') !== '',
    ),
);
const filtered = computed(() => Object.keys(used(props.filters)).length > 0);
const download = computed(
    () =>
        `${props.exportUrl}?${new URLSearchParams({ ...used(props.filters), format: 'csv' })}`,
);
const all = { value: '', text: t('core:list.all') };
</script>

<template>
    <form
        v-if="!empty || filtered"
        class="grid gap-3 rounded-card border bg-card p-4 sm:grid-cols-4"
        @submit.prevent="apply"
    >
        <TextField
            v-model="form.q"
            name="q"
            type="search"
            :maxlength="100"
            :label="$t('core:list.search')"
            :errors="{}"
        />
        <SelectField
            v-model="form.status"
            name="status"
            :label="$t('core:list.status')"
            :errors="{}"
            :options="[all, ...statuses]"
            @change="apply"
        />
        <SelectField
            v-model="form.company_id"
            name="company_id"
            :label="$t('core:list.customer')"
            :errors="{}"
            :options="[all, ...companies]"
            @change="apply"
        />
        <div class="flex flex-wrap items-end gap-2 sm:col-span-1">
            <Button type="submit" variant="secondary">{{
                $t('core:list.apply')
            }}</Button>
            <Button
                v-if="filtered"
                type="button"
                variant="ghost"
                data-test="clear-filters"
                @click="
                    form = {};
                    apply();
                "
                >{{ $t('core:list.clear') }}</Button
            >
            <Button as-child variant="ghost"
                ><a :href="download" data-test="export-list">{{
                    $t('core:list.export')
                }}</a></Button
            >
        </div>
        <details
            class="sm:col-span-4"
            :open="advanced"
            data-test="more-filters"
        >
            <summary
                class="cursor-pointer py-1 text-sm font-medium text-muted-foreground pointer-coarse:py-3"
            >
                {{ $t('core:list.more') }}
            </summary>
            <div class="mt-3 grid gap-3 sm:grid-cols-4">
                <SelectField
                    v-model="form.sort"
                    name="sort"
                    :label="$t('core:list.sort')"
                    :errors="{}"
                    :options="sorts"
                    @change="apply"
                />
                <SelectField
                    v-model="form.dir"
                    name="dir"
                    :label="$t('core:list.direction')"
                    :errors="{}"
                    :options="[
                        { value: '', text: $t('core:list.descending') },
                        { value: 'asc', text: $t('core:list.ascending') },
                    ]"
                    @change="apply"
                />
                <TextField
                    v-model="form.from"
                    name="from"
                    type="date"
                    :label="$t('core:list.from')"
                    :errors="{}"
                    @change="apply"
                />
                <TextField
                    v-model="form.to"
                    name="to"
                    type="date"
                    :label="$t('core:list.to')"
                    :errors="{}"
                    @change="apply"
                />
                <template v-if="validity">
                    <TextField
                        v-model="form.valid_from"
                        name="valid_from"
                        type="date"
                        :label="$t('core:list.valid_from')"
                        :errors="{}"
                        @change="apply"
                    />
                    <TextField
                        v-model="form.valid_to"
                        name="valid_to"
                        type="date"
                        :label="$t('core:list.valid_to')"
                        :errors="{}"
                        @change="apply"
                    />
                </template>
            </div>
        </details>
    </form>
</template>
