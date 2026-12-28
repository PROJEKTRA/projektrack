<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
// Looks with a name, for customers and single drafts (S-1853).
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import DocumentLookController from '@/actions/Modules/Invoices/Http/DocumentLookController';
import InvoiceController from '@/actions/Modules/Invoices/Http/InvoiceController';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import LookFields from './LookFields.vue';

const KEYS = [
    'color',
    'font',
    'size',
    'logo_position',
    'logo_size',
    'header_line',
    'footer_line',
] as const;

type Look = Record<(typeof KEYS)[number], string | null> & {
    id: string;
    name: string;
    customers: number;
    layout: string;
};

const props = defineProps<{
    looks: Look[];
    layouts: { value: string; text: string }[];
    choices: {
        font: string[];
        size: string[];
        logo_position: string[];
        logo_size: string[];
    };
}>();

/** The look in the form: its id, "new", or none. */
const editing = ref<string | null>(null);
const form = useForm({
    name: '',
    layout: 'classic',
    color: '',
    font: '',
    size: '',
    logo_position: '',
    logo_size: '',
    header_line: '',
    footer_line: '',
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function open(look: Look | null): void {
    form.clearErrors();
    form.name = look?.name ?? '';
    form.layout = look?.layout ?? 'classic';
    KEYS.forEach((key) => (form[key] = look?.[key] ?? ''));
    editing.value = look?.id ?? 'new';
}

function save(): void {
    // Enter reaches this also while the button is locked.
    if (form.processing) {
        return;
    }

    const target =
        editing.value === 'new'
            ? DocumentLookController.store()
            : DocumentLookController.update(editing.value ?? '');
    form.transform((data) => ({
        name: data.name,
        layout: data.layout,
        ...Object.fromEntries(KEYS.map((key) => [key, data[key] || null])),
    })).submit(target, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => (editing.value = null),
    });
}

function remove(look: Look): void {
    if (
        window.confirm(
            t('invoices:looks.confirm_delete', {
                name: look.name,
                count: look.customers,
            }),
        )
    ) {
        router.delete(DocumentLookController.destroy.url(look.id), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                if (editing.value === look.id) {
                    editing.value = null;
                }
            },
        });
    }
}

const sampleUrl = computed(() => {
    const query = new URLSearchParams({ layout: form.layout });
    KEYS.forEach((key) => form[key] && query.set(key, form[key]));

    return `${InvoiceController.sample.url()}?${query.toString()}`;
});
</script>

<template>
    <section class="space-y-4" data-test="customer-looks">
        <p class="text-sm text-muted-foreground">
            {{ $t('invoices:looks.help') }}
        </p>
        <ul v-if="props.looks.length" class="space-y-2">
            <li
                v-for="look in props.looks"
                :key="look.id"
                class="flex flex-wrap items-center justify-between gap-2 rounded-input border border-input px-3 py-1 text-sm"
            >
                <span class="min-w-0">
                    <bdi class="font-medium">{{ look.name }}</bdi>
                    <span class="block text-muted-foreground">{{
                        $t('invoices:looks.customers', {
                            count: look.customers,
                        })
                    }}</span>
                </span>
                <span class="flex gap-1">
                    <Button
                        type="button"
                        variant="ghost"
                        class="min-h-10"
                        :aria-label="
                            $t('invoices:looks.edit_name', { name: look.name })
                        "
                        :data-test="`look-edit-${look.id}`"
                        @click="open(look)"
                        >{{ $t('invoices:looks.edit') }}</Button
                    >
                    <Button
                        type="button"
                        variant="ghost"
                        class="min-h-10"
                        :aria-label="
                            $t('invoices:looks.delete_name', {
                                name: look.name,
                            })
                        "
                        :data-test="`look-delete-${look.id}`"
                        @click="remove(look)"
                        >{{ $t('invoices:looks.delete') }}</Button
                    >
                </span>
            </li>
        </ul>
        <Button
            v-if="editing === null"
            type="button"
            variant="secondary"
            class="min-h-10"
            data-test="look-new"
            @click="open(null)"
            >{{ $t('invoices:looks.new') }}</Button
        >
        <!-- The page is one form already, so this one is sent by its button. -->
        <div
            v-else
            class="space-y-4 rounded-input border border-input p-3"
            data-test="look-form"
            @keydown.enter="
                ($event.target as HTMLElement).tagName === 'INPUT' &&
                ($event.preventDefault(), save())
            "
        >
            <div class="grid gap-4 @md:grid-cols-2">
                <TextField
                    v-model="form.name"
                    name="look_name"
                    :label="$t('invoices:looks.name')"
                    :maxlength="60"
                    :errors="{ look_name: errors.name }"
                    required
                />
                <SelectField
                    v-model="form.layout"
                    name="look_layout"
                    :label="$t('invoices:design.layout')"
                    :options="layouts"
                    :errors="{ look_layout: errors.layout }"
                />
            </div>
            <LookFields
                id="customer"
                v-model="form"
                :errors="errors"
                :choices="choices"
            />
            <div class="flex flex-wrap gap-2">
                <Button
                    type="button"
                    class="min-h-10"
                    :disabled="form.processing"
                    data-test="look-save"
                    @click="save"
                    >{{ $t('core:common.save') }}</Button
                >
                <Button as-child variant="secondary" class="min-h-10"
                    ><a :href="sampleUrl" target="_blank">{{
                        $t('invoices:design.preview')
                    }}</a></Button
                >
                <Button
                    type="button"
                    variant="ghost"
                    class="min-h-10"
                    @click="editing = null"
                    >{{ $t('core:common.cancel') }}</Button
                >
            </div>
        </div>
    </section>
</template>
