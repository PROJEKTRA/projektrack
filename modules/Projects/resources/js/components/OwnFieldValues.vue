<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
// What stands in the own fields of a work package or a contract, for who may see it (S-1811, S-1812).
import { computed } from 'vue';
import { fieldText } from '../customFields';
import type { CustomField } from '../types';

const props = defineProps<{
    fields: CustomField[];
    values?: Record<string, string>;
}>();

const shown = computed(() => props.fields.filter((f) => props.values?.[f.id]));
</script>

<template>
    <dl
        v-if="shown.length > 0"
        class="flex basis-full flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground"
        data-test="own-field-values"
    >
        <div v-for="field in shown" :key="field.id" class="flex gap-1">
            <dt dir="auto">{{ field.name }}</dt>
            <dd dir="auto" class="text-foreground">
                {{ fieldText(field, values) }}
            </dd>
        </div>
    </dl>
</template>
