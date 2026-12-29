<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { computed } from 'vue';
import SelectField from '@/components/SelectField.vue';
import { t } from '@/i18n/strings';

/** A project of the customer, and one of its packages: the package decides the contract the time goes to. */
export type PlaceProject = {
    id: string;
    name: string;
    packages: { id: string; name: string }[];
};

const props = defineProps<{
    projects: PlaceProject[];
    errors: Record<string, string | undefined>;
    /** The first line of the list of projects. */
    none: string;
}>();
const project = defineModel<string>('project', { required: true });
const item = defineModel<string>('package', { required: true });

const packages = computed(
    () => props.projects.find((p) => p.id === project.value)?.packages ?? [],
);
</script>

<template>
    <SelectField
        v-model="project"
        name="project_id"
        :label="$t('servicedesk:field.project')"
        :errors="errors"
        :options="[
            { value: '', text: none },
            ...projects.map((p) => ({ value: p.id, text: p.name })),
        ]"
        @update:model-value="item = ''"
    />
    <SelectField
        v-model="item"
        name="work_package_id"
        :label="$t('servicedesk:field.package')"
        :errors="errors"
        :options="[
            { value: '', text: t('servicedesk:no_package') },
            ...packages.map((p) => ({ value: p.id, text: p.name })),
        ]"
    />
</template>
