<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { defineAsyncComponent } from 'vue';
import TextField from '@/components/TextField.vue';

/** A condition in the query language of the items. */
defineProps<{ items: string | null; label: string; error?: string }>();
const value = defineModel<string>({ required: true });

// Offered only while the module Tasks is on; loaded only then.
const TaskQuery = defineAsyncComponent(
    () => import('../../../../Work/resources/js/components/PqlInput.vue'),
);
</script>

<template>
    <TaskQuery
        v-if="items === 'work'"
        v-model="value"
        :label="label"
        :error="error"
    />
    <TextField
        v-else
        v-model="value"
        name="query"
        :label="label"
        :errors="{ query: error }"
        :maxlength="4000"
    />
</template>
