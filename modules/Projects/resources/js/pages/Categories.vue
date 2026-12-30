<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, X } from '@lucide/vue';
import { computed } from 'vue';
import CategoryController from '@/actions/Modules/Projects/Http/CategoryController';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';

/** The kinds of service of the company and the tax class invoices give them (S-1829). */
const props = defineProps<{
    categories: {
        key: string;
        name: string | null;
        names: Record<string, string>;
        hidden: boolean;
        rate_class: string;
        /** The name that ships; null for a category of the company. */
        text: string | null;
    }[];
    /** Tax classes the country of the company knows. */
    classes: string[];
    languages: { value: string; label: string }[];
    max: number;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('projects:title'), href: ProjectController.index() },
            {
                title: t('projects:categories.title'),
                href: CategoryController.edit(),
            },
        ],
    }),
});

const names = (own: Record<string, string>) =>
    Object.fromEntries(
        props.languages.map((l) => [l.value, own[l.value] ?? '']),
    );
const form = useForm({
    categories: props.categories.map((c) => ({
        ...c,
        name: c.name ?? '',
        names: names(c.names),
    })),
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const classes = computed(() =>
    props.classes.map((value) => ({
        value,
        text: t(`projects:categories.class_${value}`),
    })),
);

function save(): void {
    form.transform((data) => ({
        categories: data.categories.map((c) => ({
            key: c.key || null,
            name: c.name || null,
            names: c.names,
            hidden: c.hidden,
            rate_class: c.rate_class,
        })),
    })).put(CategoryController.update.url(), {
        preserveScroll: true,
        // Built anew after saving: a new category must not go out without its key again.
        preserveState: 'errors',
    });
}

function move(index: number, by: number): void {
    const [row] = form.categories.splice(index, 1);
    form.categories.splice(index + by, 0, row);
}

const add = () =>
    form.categories.push({
        key: '',
        name: '',
        names: names({}),
        hidden: false,
        rate_class: 'standard',
        text: null,
    });
</script>

<template>
    <Head :title="$t('projects:categories.title')" />

    <form class="max-w-3xl space-y-6 px-4 py-6" @submit.prevent="save">
        <Heading
            :title="$t('projects:categories.title')"
            :description="$t('projects:categories.description')"
        />
        <p v-if="classes.length > 1" class="text-sm text-muted-foreground">
            {{ $t('projects:categories.tax_help') }}
        </p>
        <InputError :message="errors.categories" />

        <div
            v-for="(row, index) in form.categories"
            :key="row.key || index"
            class="space-y-3 rounded-input border border-input p-3"
            data-test="service-category"
        >
            <div class="grid gap-3 sm:grid-cols-2">
                <TextField
                    v-model="row.name"
                    :name="`categories.${index}.name`"
                    :label="$t('projects:categories.name')"
                    :hint="
                        row.text === null
                            ? undefined
                            : $t('projects:categories.name_hint', {
                                  name: row.text,
                              })
                    "
                    :placeholder="row.text ?? undefined"
                    :maxlength="60"
                    :errors="errors"
                    :required="row.text === null"
                />
                <SelectField
                    v-if="classes.length > 1"
                    v-model="row.rate_class"
                    :name="`categories.${index}.rate_class`"
                    :label="$t('projects:categories.class')"
                    :options="classes"
                    :errors="errors"
                />
            </div>
            <details>
                <summary class="cursor-pointer text-sm">
                    {{ $t('projects:categories.names') }}
                </summary>
                <div class="mt-3 grid gap-3 sm:grid-cols-2">
                    <TextField
                        v-for="language in languages"
                        :key="language.value"
                        v-model="row.names[language.value]"
                        :name="`categories.${index}.names.${language.value}`"
                        :label="language.label"
                        :maxlength="60"
                        :errors="errors"
                    />
                </div>
            </details>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <label class="flex items-center gap-2 text-sm">
                    <input v-model="row.hidden" type="checkbox" />
                    {{ $t('projects:categories.hidden') }}
                </label>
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
                        :disabled="index === form.categories.length - 1"
                        :aria-label="$t('projects:move_down')"
                        @click="move(index, 1)"
                        ><ArrowDown class="size-4"
                    /></Button>
                    <Button
                        v-if="row.text === null"
                        type="button"
                        variant="ghost"
                        size="icon"
                        :aria-label="
                            $t('projects:categories.remove', { name: row.name })
                        "
                        @click="form.categories.splice(index, 1)"
                        ><X class="size-4"
                    /></Button>
                </div>
            </div>
        </div>

        <div class="flex flex-wrap gap-2">
            <Button
                v-if="form.categories.length < max"
                type="button"
                variant="secondary"
                data-test="add-category"
                @click="add"
                >{{ $t('projects:categories.add') }}</Button
            >
            <Button :disabled="form.processing" data-test="save-categories">{{
                $t('core:common.save')
            }}</Button>
        </div>
    </form>
</template>
