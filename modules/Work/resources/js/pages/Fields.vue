<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ListPlus } from '@lucide/vue';
import { computed, ref } from 'vue';
import FieldController from '@/actions/Modules/Work/Http/FieldController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import EmptyState from '@/components/EmptyState.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import ChoiceList from '../components/ChoiceList.vue';
import type { Asked, Named } from '../types';

type Field = Asked & { active: boolean; project_ids: string[] | null };

defineProps<{
    fields: Field[];
    kinds: string[];
    types: Named[];
    projects: Named[];
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('work:title'), href: IssueController.index() },
            { title: t('work:fields.title'), href: FieldController.index() },
        ],
    }),
});

const open = ref(false);
const field = ref<Field | null>(null);
const form = useForm({
    name: '',
    kind: 'text',
    required: '0',
    active: '1',
    options: [] as { id: string | null; name: string; active: boolean }[],
    project_ids: [] as string[],
    type_ids: [] as string[],
});
const list = computed(() => ['select', 'multi_select'].includes(form.kind));
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function edit(x: Field | null): void {
    field.value = x;
    form.clearErrors();
    Object.assign(form, {
        name: x?.name ?? '',
        kind: x?.kind ?? 'text',
        required: x?.required ? '1' : '0',
        active: (x?.active ?? true) ? '1' : '0',
        options: (x?.options ?? []).map((o) => ({ ...o })),
        project_ids: [...(x?.project_ids ?? [])],
        type_ids: [...(x?.type_ids ?? [])],
    });
    open.value = true;
}

function save(): void {
    const request = form.transform((data) => ({
        ...data,
        options: list.value
            ? data.options.filter((o) => o.name.trim() !== '')
            : [],
    }));
    const done = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };

    if (field.value) {
        request.put(FieldController.update.url(field.value.id), done);
    } else {
        request.post(FieldController.store.url(), done);
    }
}

const names = (ids: string[] | null, all: Named[]) =>
    ids === null
        ? t('work:fields.everywhere')
        : all
              .filter((x) => ids.includes(x.id))
              .map((x) => x.name)
              .join(', ');
const yes = computed(() => [
    { value: '1', text: t('work:fields.yes') },
    { value: '0', text: t('work:fields.no') },
]);
</script>

<template>
    <Head :title="$t('work:fields.title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('work:fields.title')"
                :description="$t('work:fields.description')"
            />
            <Button data-test="new-field" @click="edit(null)">{{
                $t('work:fields.new')
            }}</Button>
        </div>
        <EmptyState
            v-if="fields.length === 0"
            :title="$t('work:fields.empty')"
            :description="$t('work:fields.empty_hint')"
            :icon="ListPlus"
        />
        <ul v-else class="divide-y rounded-lg border">
            <li
                v-for="x in fields"
                :key="x.id"
                class="flex flex-wrap items-center gap-x-4 gap-y-1 p-4"
            >
                <bdi class="font-medium">{{ x.name }}</bdi>
                <Badge variant="outline">{{
                    $t(`work:fields.kind_${x.kind}`)
                }}</Badge>
                <Badge v-if="x.required" variant="secondary">{{
                    $t('work:fields.required')
                }}</Badge>
                <Badge v-if="!x.active" variant="secondary">{{
                    $t('work:fields.off')
                }}</Badge>
                <span class="text-sm text-muted-foreground"
                    ><bdi>{{ names(x.type_ids, types) }}</bdi
                    >, <bdi>{{ names(x.project_ids, projects) }}</bdi></span
                >
                <Button
                    class="ms-auto"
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
        :title="field ? field.name : $t('work:fields.new')"
        :save="$t('core:common.save')"
        :processing="form.processing"
        @submit="save"
    >
        <TextField
            v-model="form.name"
            name="name"
            :label="$t('work:types.name')"
            :errors="errors"
            :maxlength="60"
            required
        />
        <SelectField
            v-if="!field"
            v-model="form.kind"
            name="kind"
            :label="$t('work:fields.kind')"
            :errors="errors"
            :options="
                kinds.map((k) => ({
                    value: k,
                    text: $t(`work:fields.kind_${k}`),
                }))
            "
        />
        <SelectField
            v-model="form.required"
            name="required"
            :label="$t('work:fields.required')"
            :errors="errors"
            :options="yes"
        />
        <SelectField
            v-model="form.active"
            name="active"
            :label="$t('work:fields.active')"
            :errors="errors"
            :options="yes"
        />
        <fieldset v-if="list" class="space-y-2 sm:col-span-2">
            <legend class="text-sm font-medium">
                {{ $t('work:fields.options') }}
            </legend>
            <div
                v-for="(o, i) in form.options"
                :key="i"
                class="flex items-end gap-2"
            >
                <TextField
                    v-model="o.name"
                    class="flex-1"
                    :name="`options.${i}.name`"
                    :label="$t('work:fields.option', { n: i + 1 })"
                    :errors="errors"
                    :maxlength="80"
                />
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    @click="
                        o.id
                            ? (o.active = !o.active)
                            : form.options.splice(i, 1)
                    "
                    >{{
                        o.active
                            ? $t('work:remove')
                            : $t('work:fields.option_back')
                    }}</Button
                >
            </div>
            <Button
                type="button"
                size="sm"
                variant="outline"
                @click="form.options.push({ id: null, name: '', active: true })"
                >{{ $t('work:fields.option_add') }}</Button
            >
            <InputError :message="errors.options" />
        </fieldset>
        <ChoiceList
            v-model="form.type_ids"
            name="type_ids"
            :label="$t('work:fields.for_types')"
            :hint="$t('work:fields.none_is_all')"
            :error="errors.type_ids"
            :options="types"
        />
        <ChoiceList
            v-model="form.project_ids"
            name="project_ids"
            :label="$t('work:fields.for_projects')"
            :hint="$t('work:fields.none_is_all')"
            :error="errors.project_ids"
            :options="projects"
        />
    </FormDialog>
</template>
