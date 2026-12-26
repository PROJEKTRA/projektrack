<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, ListPlus, X } from '@lucide/vue';
import { computed } from 'vue';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import ProjectFieldController from '@/actions/Modules/Projects/Http/ProjectFieldController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import ModuleTabs from '@/components/ModuleTabs.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { t } from '@/i18n/strings';
import type { CustomField } from '../types';

const props = defineProps<{
    fields: CustomField[];
    types: string[];
    /** There are restricted fields this person may not see (S-1797). */
    hidden: boolean;
    max: number;
    /** What the fields belong to: projects, work packages or contracts (S-1811, S-1812). */
    object: string;
    objects: string[];
}>();

const NAMES: Record<string, string> = {
    project: 'projects:title',
    work_package: 'projects:section.wbs',
    contract: 'projects:section.contracts',
};
const tabs = computed(() =>
    props.objects.map((key) => ({
        key,
        text: t(NAMES[key]),
        href: ProjectFieldController.edit({
            query: key === 'project' ? {} : { object: key },
        }),
    })),
);

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('projects:title'), href: ProjectController.index() },
            {
                title: t('projects:fields.title'),
                href: ProjectFieldController.edit(),
            },
        ],
    }),
});

// Choices are edited as lines of text.
const form = useForm({
    fields: props.fields.map((f) => ({ ...f, options: f.options.join('\n') })),
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const types = computed(() =>
    props.types.map((value) => ({
        value,
        text: t(`projects:fields.type_${value}`),
    })),
);

const lines = (text: string) =>
    text
        .split('\n')
        .map((line) => line.trim())
        .filter(Boolean);

function save(): void {
    form.transform((data) => ({
        object: props.object,
        fields: data.fields.map((f) => ({
            ...f,
            id: f.id || null,
            options: f.type === 'select' ? lines(f.options) : [],
        })),
    })).put(ProjectFieldController.update.url(), {
        preserveScroll: true,
        // Saved: built anew from what the server has. A new field would go out without its id again,
        // and the server would take it for another one and delete the first with its values.
        preserveState: 'errors',
    });
}

function move(index: number, by: number): void {
    const [field] = form.fields.splice(index, 1);
    form.fields.splice(index + by, 0, field);
}

const add = () =>
    form.fields.push({
        id: '',
        name: '',
        type: 'text',
        options: '',
        required: false,
        restricted: false,
        in_list: false,
    });
</script>

<template>
    <Head :title="$t('projects:fields.title')" />

    <form class="max-w-3xl space-y-6 px-4 py-6" @submit.prevent="save">
        <Heading
            :title="$t('projects:fields.title')"
            :description="
                $t(
                    object === 'project'
                        ? 'projects:fields.description'
                        : `projects:fields.description_${object}`,
                )
            "
        />
        <ModuleTabs
            :items="tabs"
            :current="object"
            :label="$t('projects:fields.for')"
        />
        <p class="text-sm text-muted-foreground">
            {{ $t('projects:fields.help', { max }) }}
        </p>
        <p
            v-if="hidden"
            class="rounded-input border px-3 py-2 text-sm"
            data-test="hidden-fields"
        >
            {{ $t('projects:fields.hidden') }}
        </p>
        <InputError :message="errors.fields" />

        <div
            v-for="(field, index) in form.fields"
            :key="field.id || index"
            class="space-y-3 rounded-input border border-input p-3"
            data-test="project-field"
        >
            <div class="grid gap-3 sm:grid-cols-2">
                <TextField
                    v-model="field.name"
                    :name="`fields.${index}.name`"
                    :label="$t('projects:fields.name')"
                    :maxlength="60"
                    :errors="errors"
                    required
                />
                <SelectField
                    v-model="field.type"
                    :name="`fields.${index}.type`"
                    :label="$t('projects:fields.type')"
                    :options="types"
                    :errors="errors"
                />
            </div>
            <div v-if="field.type === 'select'" class="grid gap-1.5">
                <Label :for="`options-${index}`">{{
                    $t('projects:fields.options')
                }}</Label>
                <textarea
                    :id="`options-${index}`"
                    v-model="field.options"
                    rows="3"
                    dir="auto"
                    class="block w-full rounded-input border border-input bg-transparent px-3 py-2 text-sm"
                />
                <InputError :message="errors[`fields.${index}.options`]" />
            </div>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap gap-x-4 gap-y-2 text-sm">
                    <label class="flex items-center gap-2">
                        <input v-model="field.required" type="checkbox" />
                        {{ $t('projects:fields.required') }}
                    </label>
                    <label class="flex items-center gap-2">
                        <input v-model="field.restricted" type="checkbox" />
                        {{ $t('projects:fields.restricted') }}
                    </label>
                    <label
                        v-if="object === 'project'"
                        class="flex items-center gap-2"
                    >
                        <input v-model="field.in_list" type="checkbox" />
                        {{ $t('projects:fields.in_list') }}
                    </label>
                </div>
                <div class="flex gap-1">
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        :disabled="index === 0"
                        :aria-label="$t('projects:move_up')"
                        @click="move(index, -1)"
                        ><ArrowUp class="size-4"
                    /></Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        :disabled="index === form.fields.length - 1"
                        :aria-label="$t('projects:move_down')"
                        @click="move(index, 1)"
                        ><ArrowDown class="size-4"
                    /></Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        :aria-label="
                            $t('projects:fields.remove', { name: field.name })
                        "
                        @click="form.fields.splice(index, 1)"
                        ><X class="size-4"
                    /></Button>
                </div>
            </div>
        </div>

        <EmptyState
            v-if="form.fields.length === 0"
            :icon="ListPlus"
            :title="$t('projects:fields.empty')"
            :description="$t('projects:fields.empty_description')"
        >
            <Button
                type="button"
                :variant="form.isDirty ? 'secondary' : 'default'"
                data-test="add-field"
                @click="add"
                >{{ $t('projects:fields.add') }}</Button
            >
        </EmptyState>

        <div class="flex flex-wrap gap-2">
            <Button
                v-if="form.fields.length > 0 && form.fields.length < max"
                type="button"
                variant="secondary"
                data-test="add-field"
                @click="add"
                >{{ $t('projects:fields.add') }}</Button
            >
            <Button
                v-if="form.fields.length > 0 || form.isDirty"
                :disabled="form.processing"
                data-test="save-fields"
                >{{ $t('core:common.save') }}</Button
            >
        </div>
    </form>
</template>
