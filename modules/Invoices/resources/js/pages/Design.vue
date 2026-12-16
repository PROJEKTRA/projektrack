<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, X } from '@lucide/vue';
import { computed } from 'vue';
import InvoiceController from '@/actions/Modules/Invoices/Http/InvoiceController';
import InvoiceDesignController from '@/actions/Modules/Invoices/Http/InvoiceDesignController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { t } from '@/i18n/strings';

type Field = {
    key: string | null;
    label: string;
    type: string;
    options: string[];
    print: boolean;
};

const props = defineProps<{
    design: {
        layout: string;
        color: string | null;
        font: string | null;
        size: string | null;
        logo_position: string | null;
        logo_size: string | null;
        address_position: string | null;
        columns: string[];
        intro: string | null;
        outro: string | null;
        fields: Field[];
    };
    choices: {
        layouts: string[];
        font: string[];
        size: string[];
        logo_position: string[];
        logo_size: string[];
        address_position: string[];
        columns: string[];
        field_types: string[];
    };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('invoices:title'), href: InvoiceController.index() },
            {
                title: t('invoices:design.title'),
                href: InvoiceDesignController.edit(),
            },
        ],
    }),
});

const form = useForm({
    layout: props.design.layout,
    color: props.design.color ?? '',
    font: props.design.font ?? '',
    size: props.design.size ?? '',
    logo_position: props.design.logo_position ?? '',
    logo_size: props.design.logo_size ?? '',
    address_position: props.design.address_position ?? '',
    columns: [...props.design.columns],
    intro: props.design.intro ?? '',
    outro: props.design.outro ?? '',
    // Choices are edited as lines of text.
    fields: props.design.fields.map((f) => ({
        ...f,
        options: f.options.join('\n'),
    })),
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

const lines = (text: string) =>
    text
        .split('\n')
        .map((line) => line.trim())
        .filter(Boolean);
const payload = () => ({
    layout: form.layout,
    color: form.color || null,
    font: form.font || null,
    size: form.size || null,
    logo_position: form.logo_position || null,
    logo_size: form.logo_size || null,
    address_position: form.address_position || null,
    columns: form.columns,
    intro: form.intro || null,
    outro: form.outro || null,
    fields: form.fields.map((f) => ({
        key: f.key,
        label: f.label,
        type: f.type,
        options: f.type === 'select' ? lines(f.options) : [],
        print: f.print,
    })),
});

function save(): void {
    form.transform(payload).put(InvoiceDesignController.update.url(), {
        preserveScroll: true,
    });
}

/** The sample with the choices on the screen, before they are saved. */
const previewUrl = computed(() => {
    const query = new URLSearchParams({ layout: form.layout });
    for (const key of [
        'color',
        'font',
        'size',
        'logo_position',
        'logo_size',
        'address_position',
        'intro',
        'outro',
    ] as const) {
        if (form[key]) {
            query.set(key, form[key]);
        }
    }
    form.columns.forEach((column) => query.append('columns[]', column));

    return `${InvoiceController.sample.url()}?${query.toString()}`;
});

const layoutNames = computed(() =>
    props.choices.layouts.map((value) => ({
        value,
        text: t(`invoices:settings.design_${value}`),
    })),
);
const options = (values: string[], name: (value: string) => string) => [
    { value: '', text: name('') },
    ...values.map((value) => ({ value, text: name(value) })),
];
const fonts = computed(() =>
    options(props.choices.font, (v) =>
        t(`invoices:design.font_${v || 'sans'}`),
    ),
);
const sizes = computed(() =>
    options(props.choices.size, (v) => t(`invoices:design.${v || 'medium'}`)),
);
const logoSizes = computed(() =>
    options(props.choices.logo_size, (v) =>
        t(`invoices:design.${v || 'medium'}`),
    ),
);
const logoPositions = computed(() =>
    options(props.choices.logo_position, (v) =>
        t(`invoices:design.at_${v || 'start'}`),
    ),
);
const addressPositions = computed(() =>
    options(props.choices.address_position, (v) =>
        t(`invoices:design.at_${v || 'start'}`),
    ),
);
const types = computed(() =>
    props.choices.field_types.map((value) => ({
        value,
        text: t(`invoices:design.type_${value}`),
    })),
);
const columnName = (column: string) => t(`invoices:document.${column}`);

function move(index: number, by: number): void {
    const [column] = form.columns.splice(index, 1);
    form.columns.splice(index + by, 0, column);
}

const showPosition = computed({
    get: () => form.columns.includes('position'),
    set: (on: boolean) => {
        form.columns = on
            ? ['position', ...form.columns]
            : form.columns.filter((column) => column !== 'position');
    },
});

const addField = () =>
    form.fields.push({
        key: null,
        label: '',
        type: 'text',
        options: '',
        print: true,
    });
</script>

<template>
    <Head :title="$t('invoices:design.title')" />

    <form class="pt-form max-w-3xl space-y-8 px-4 py-6" @submit.prevent="save">
        <Heading
            :title="$t('invoices:design.title')"
            :description="$t('invoices:design.description')"
        />

        <section class="space-y-4">
            <h2 class="font-semibold">{{ $t('invoices:design.look') }}</h2>
            <div class="grid gap-4 sm:grid-cols-2">
                <SelectField
                    v-model="form.layout"
                    name="layout"
                    :label="$t('invoices:design.layout')"
                    :options="layoutNames"
                    :errors="errors"
                />
                <SelectField
                    v-model="form.font"
                    name="font"
                    :label="$t('invoices:design.font')"
                    :options="fonts"
                    :errors="errors"
                />
                <SelectField
                    v-model="form.size"
                    name="size"
                    :label="$t('invoices:design.size')"
                    :options="sizes"
                    :errors="errors"
                />
                <SelectField
                    v-model="form.logo_size"
                    name="logo_size"
                    :label="$t('invoices:design.logo_size')"
                    :options="logoSizes"
                    :errors="errors"
                />
            </div>
            <div class="grid gap-1.5">
                <Label for="color">{{ $t('invoices:design.color') }}</Label>
                <div class="flex flex-wrap items-center gap-2">
                    <input
                        id="color"
                        type="color"
                        class="h-9 w-16 rounded-input border border-input"
                        :value="form.color || '#0e285c'"
                        data-test="design-color"
                        @input="
                            form.color = (
                                $event.target as HTMLInputElement
                            ).value
                        "
                    />
                    <bdi v-if="form.color" class="text-sm">{{
                        form.color
                    }}</bdi>
                    <Button
                        v-if="form.color"
                        type="button"
                        variant="ghost"
                        size="sm"
                        @click="form.color = ''"
                        >{{ $t('invoices:design.color_reset') }}</Button
                    >
                </div>
                <p class="text-sm text-muted-foreground">
                    {{ $t('invoices:design.color_help') }}
                </p>
                <InputError :message="errors.color" />
            </div>
        </section>

        <section v-if="form.layout === 'custom'" class="space-y-4">
            <h2 class="font-semibold">{{ $t('invoices:design.positions') }}</h2>
            <div class="grid gap-4 sm:grid-cols-2">
                <SelectField
                    v-model="form.logo_position"
                    name="logo_position"
                    :label="$t('invoices:design.logo_position')"
                    :options="logoPositions"
                    :errors="errors"
                />
                <SelectField
                    v-model="form.address_position"
                    name="address_position"
                    :label="$t('invoices:design.address_position')"
                    :options="addressPositions"
                    :errors="errors"
                />
            </div>
        </section>

        <section class="space-y-3">
            <h2 class="font-semibold">{{ $t('invoices:design.columns') }}</h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('invoices:design.columns_help') }}
            </p>
            <label class="flex items-center gap-2 text-sm">
                <input v-model="showPosition" type="checkbox" />
                {{ $t('invoices:design.show_position') }}
            </label>
            <ol class="space-y-1">
                <li
                    v-for="(column, index) in form.columns"
                    :key="column"
                    class="flex items-center justify-between gap-2 rounded-input border border-input px-3 py-1 text-sm"
                >
                    <span>{{ columnName(column) }}</span>
                    <span class="flex gap-1">
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            :disabled="index === 0"
                            :aria-label="
                                $t('invoices:design.up', {
                                    name: columnName(column),
                                })
                            "
                            :data-test="`column-up-${column}`"
                            @click="move(index, -1)"
                            ><ArrowUp class="size-4"
                        /></Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            :disabled="index === form.columns.length - 1"
                            :aria-label="
                                $t('invoices:design.down', {
                                    name: columnName(column),
                                })
                            "
                            @click="move(index, 1)"
                            ><ArrowDown class="size-4"
                        /></Button>
                    </span>
                </li>
            </ol>
            <InputError :message="errors.columns" />
        </section>

        <section class="space-y-4">
            <h2 class="font-semibold">{{ $t('invoices:design.texts') }}</h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('invoices:design.texts_help') }}
            </p>
            <div
                v-for="name in ['intro', 'outro'] as const"
                :key="name"
                class="grid gap-1.5"
            >
                <Label :for="name">{{ $t(`invoices:design.${name}`) }}</Label>
                <textarea
                    :id="name"
                    v-model="form[name]"
                    rows="3"
                    maxlength="1000"
                    dir="auto"
                    class="block w-full rounded-input border border-input bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                />
                <InputError :message="errors[name]" />
            </div>
        </section>

        <section class="space-y-3">
            <h2 class="font-semibold">{{ $t('invoices:design.fields') }}</h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('invoices:design.fields_help') }}
            </p>
            <div
                v-for="(field, index) in form.fields"
                :key="index"
                class="space-y-3 rounded-input border border-input p-3"
                data-test="design-field"
            >
                <div class="grid gap-3 sm:grid-cols-2">
                    <TextField
                        v-model="field.label"
                        :name="`fields.${index}.label`"
                        :label="$t('invoices:design.label')"
                        :maxlength="60"
                        :errors="errors"
                        required
                    />
                    <SelectField
                        v-model="field.type"
                        :name="`fields.${index}.type`"
                        :label="$t('invoices:design.type')"
                        :options="types"
                        :errors="errors"
                    />
                </div>
                <div v-if="field.type === 'select'" class="grid gap-1.5">
                    <Label :for="`options-${index}`">{{
                        $t('invoices:design.options')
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
                    <label class="flex items-center gap-2 text-sm">
                        <input v-model="field.print" type="checkbox" />
                        {{ $t('invoices:design.print') }}
                    </label>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        :aria-label="
                            $t('invoices:design.remove_field', {
                                name: field.label,
                            })
                        "
                        @click="form.fields.splice(index, 1)"
                        ><X class="size-4"
                    /></Button>
                </div>
            </div>
            <Button
                v-if="form.fields.length < 10"
                type="button"
                variant="secondary"
                data-test="add-field"
                @click="addField"
                >{{ $t('invoices:design.add_field') }}</Button
            >
        </section>

        <div class="flex flex-wrap gap-2">
            <Button :disabled="form.processing" data-test="save-design">{{
                $t('core:common.save')
            }}</Button>
            <Button as-child variant="secondary"
                ><a
                    :href="previewUrl"
                    target="_blank"
                    data-test="preview-design"
                    >{{ $t('invoices:design.preview') }}</a
                ></Button
            >
        </div>
    </form>
</template>
