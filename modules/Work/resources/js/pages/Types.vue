<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import SettingsController from '@/actions/Modules/Work/Http/SettingsController';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import type { Named } from '../types';

type Type = Named & { level: number; workflow_id: string; active: boolean };

const props = defineProps<{ types: Type[]; workflows: Named[] }>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('work:title'), href: IssueController.index() },
            { title: t('work:types.title'), href: SettingsController.types() },
        ],
    }),
});

const open = ref(false);
const type = ref<Type | null>(null);
const form = useForm({ name: '', level: '0', workflow_id: '', active: '1' });
const workflow = (id: string) =>
    props.workflows.find((w) => w.id === id)?.name ?? '';

function edit(x: Type | null): void {
    type.value = x;
    form.clearErrors();
    form.name = x?.name ?? '';
    form.level = String(x?.level ?? 0);
    form.workflow_id = x?.workflow_id ?? props.workflows[0]?.id ?? '';
    form.active = (x?.active ?? true) ? '1' : '0';
    open.value = true;
}

function save(): void {
    const done = { onSuccess: () => (open.value = false) };

    if (type.value) {
        form.put(SettingsController.updateType.url(type.value.id), done);
    } else {
        form.post(SettingsController.storeType.url(), done);
    }
}
</script>

<template>
    <Head :title="$t('work:types.title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('work:types.title')"
                :description="$t('work:types.description')"
            />
            <Button data-test="new-type" @click="edit(null)">{{
                $t('work:types.new')
            }}</Button>
        </div>
        <ul class="divide-y rounded-lg border">
            <li
                v-for="x in types"
                :key="x.id"
                class="flex items-start justify-between gap-4 p-4"
            >
                <div class="min-w-0 space-y-1">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <bdi class="font-medium">{{ x.name }}</bdi>
                        <Badge v-if="!x.active" variant="secondary">{{
                            $t('work:types.off')
                        }}</Badge>
                        <span class="text-sm text-muted-foreground">{{
                            $t(`work:types.level_${x.level + 1}`)
                        }}</span>
                    </div>
                    <p class="text-sm text-muted-foreground">
                        <bdi>{{ workflow(x.workflow_id) }}</bdi>
                    </p>
                </div>
                <Button
                    class="shrink-0"
                    size="sm"
                    variant="outline"
                    @click="edit(x)"
                    >{{ $t('work:edit_short') }}</Button
                >
            </li>
        </ul>
    </div>

    <FormDialog
        v-model:open="open"
        :title="type ? type.name : $t('work:types.new')"
        :description="type ? $t('work:types.change_hint') : undefined"
        :save="$t('core:common.save')"
        :processing="form.processing"
        @submit="save"
    >
        <TextField
            v-model="form.name"
            name="name"
            :label="$t('work:types.name')"
            :errors="form.errors"
            :maxlength="60"
            required
        />
        <SelectField
            v-model="form.level"
            name="level"
            :label="$t('work:types.level')"
            :errors="form.errors"
            :options="
                ['1', '0', '-1'].map((l) => ({
                    value: l,
                    text: $t(`work:types.level_${Number(l) + 1}`),
                }))
            "
        />
        <SelectField
            v-model="form.workflow_id"
            name="workflow_id"
            :label="$t('work:types.workflow')"
            :errors="form.errors"
            :options="workflows.map((w) => ({ value: w.id, text: w.name }))"
        />
        <SelectField
            v-model="form.active"
            name="active"
            :label="$t('work:types.use')"
            :errors="form.errors"
            :options="[
                { value: '1', text: $t('work:types.on') },
                { value: '0', text: $t('work:types.off') },
            ]"
        />
    </FormDialog>
</template>
