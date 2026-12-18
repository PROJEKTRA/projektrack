<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import WorkflowController from '@/actions/Modules/Workflow/Http/WorkflowController';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';

const props = defineProps<{
    workflows: {
        id: string;
        name: string;
        statuses: string[];
        version: number;
        in_use: boolean;
        own: boolean;
    }[];
    templates: string[];
    canDesign: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('workflow:title'), href: WorkflowController.index() },
        ],
    }),
});

const open = ref(false);
const form = useForm({ name: '', template: props.templates[0] ?? '' });
</script>

<template>
    <Head :title="$t('workflow:title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('workflow:title')"
                :description="$t('workflow:description')"
            />
            <Button
                v-if="canDesign"
                data-test="new-workflow"
                @click="open = true"
                >{{ $t('workflow:new') }}</Button
            >
        </div>
        <ul class="divide-y rounded-lg border">
            <li
                v-for="w in workflows"
                :key="w.id"
                class="flex items-start justify-between gap-4 p-4"
            >
                <div class="min-w-0 space-y-1">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <Link
                            class="font-medium text-primary underline-offset-4 hover:underline"
                            :href="WorkflowController.show.url(w.id)"
                            ><bdi>{{ w.name }}</bdi></Link
                        >
                        <Badge v-if="w.in_use" variant="secondary">{{
                            $t('workflow:in_use')
                        }}</Badge>
                    </div>
                    <p class="text-sm text-muted-foreground">
                        <bdi>{{ w.statuses.join(', ') }}</bdi>
                    </p>
                </div>
                <Button as-child class="shrink-0" size="sm" variant="outline"
                    ><Link
                        :href="WorkflowController.show.url(w.id)"
                        :data-test="`workflow-open-${w.id}`"
                        >{{
                            canDesign
                                ? $t('workflow:edit')
                                : $t('workflow:open')
                        }}</Link
                    ></Button
                >
            </li>
        </ul>
    </div>

    <FormDialog
        v-model:open="open"
        :title="$t('workflow:new')"
        :save="$t('workflow:new')"
        :processing="form.processing"
        @submit="form.post(WorkflowController.store.url())"
    >
        <TextField
            v-model="form.name"
            name="name"
            :label="$t('workflow:field.name')"
            :errors="form.errors"
            :maxlength="120"
            required
        />
        <SelectField
            v-model="form.template"
            name="template"
            :label="$t('workflow:field.template')"
            :errors="form.errors"
            :options="
                templates.map((x) => ({
                    value: x,
                    text: $t(`workflow:template.${x}`),
                }))
            "
        />
    </FormDialog>
</template>
