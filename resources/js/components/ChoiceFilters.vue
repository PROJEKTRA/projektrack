<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed } from 'vue';
import SelectField from '@/components/SelectField.vue';
import { Button } from '@/components/ui/button';
import type { Address } from '@/types/savedViews';

/** Filters of a list that are only choices (S-1852): each works at once and stands in the address of the page. */
const props = defineProps<{
    url: string;
    /** What the list shows now, without what is usual. */
    filters: Address;
    fields: {
        name: string;
        label: string;
        options: { value: string; text: string }[];
    }[];
}>();

const used = computed(() => Object.keys(props.filters).length > 0);
const value = (name: string): string => {
    const now = props.filters[name];

    return typeof now === 'string' ? now : '';
};

function choose(name: string, to: string): void {
    const next = { ...props.filters, [name]: to };

    if (to === '') {
        delete next[name];
    }

    go(next);
}

function go(filters: Address): void {
    router.get(props.url, filters, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}
</script>

<template>
    <div class="flex flex-wrap items-end gap-3" data-test="choice-filters">
        <SelectField
            v-for="field in fields"
            :key="field.name"
            class="min-w-44 flex-1 sm:max-w-64"
            :model-value="value(field.name)"
            :name="`filter_${field.name}`"
            :label="field.label"
            :errors="{}"
            :options="field.options"
            @update:model-value="choose(field.name, String($event ?? ''))"
        />
        <Button
            v-if="used"
            variant="ghost"
            data-test="clear-filters"
            @click="go({})"
            >{{ $t('core:list.clear') }}</Button
        >
    </div>
</template>
