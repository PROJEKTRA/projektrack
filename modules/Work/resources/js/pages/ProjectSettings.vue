<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import SettingsController from '@/actions/Modules/Work/Http/SettingsController';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import ProjectTabs from '../components/ProjectTabs.vue';
import type { Named, Project } from '../types';

const props = defineProps<{
    project: Project;
    settings: {
        key: string;
        types: (Named & { enabled: boolean; workflow_id: string | null })[];
    };
    workflows: Named[];
}>();

defineOptions({
    layout: (page: { project: Project }) => ({
        breadcrumbs: [
            { title: t('work:title'), href: IssueController.index() },
            {
                title: page.project.name,
                href: SettingsController.project(page.project.id),
            },
        ],
    }),
});

// One choice for each type: not used, as in the company, or on a workflow of its own.
const form = useForm({
    key: props.settings.key,
    types: props.settings.types.map((x) => ({
        id: x.id,
        use: x.enabled ? (x.workflow_id ?? '') : 'off',
    })),
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function save(): void {
    form.transform((data) => ({
        key: data.key.toUpperCase(),
        types: data.types.map((x) => ({
            id: x.id,
            enabled: x.use !== 'off',
            workflow_id: x.use === 'off' || x.use === '' ? null : x.use,
        })),
    })).put(SettingsController.saveProject.url(props.project.id), {
        preserveScroll: true,
    });
}
</script>

<template>
    <Head :title="`${$t('work:tab.settings')}: ${project.name}`" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="project.name"
            :description="$t('work:settings.description')"
        />
        <ProjectTabs :project="project" current="settings" />
        <form class="pt-form max-w-xl space-y-4" @submit.prevent="save">
            <TextField
                v-model="form.key"
                name="key"
                :label="$t('work:settings.key')"
                :errors="errors"
                :maxlength="10"
                required
            />
            <p class="text-sm text-muted-foreground">
                {{ $t('work:settings.key_hint') }}
            </p>
            <SelectField
                v-for="(x, i) in form.types"
                :key="x.id"
                v-model="x.use"
                :name="`types.${i}.workflow_id`"
                :label="settings.types[i]?.name ?? ''"
                :errors="errors"
                :options="[
                    { value: '', text: $t('work:settings.company') },
                    { value: 'off', text: $t('work:settings.off') },
                    ...workflows.map((w) => ({
                        value: w.id,
                        text: $t('work:settings.workflow', { name: w.name }),
                    })),
                ]"
            />
            <Button type="submit" :disabled="form.processing">{{
                $t('core:common.save')
            }}</Button>
        </form>
    </div>
</template>
