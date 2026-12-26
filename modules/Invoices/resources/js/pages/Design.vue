<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, X } from '@lucide/vue';
import { useMediaQuery } from '@vueuse/core';
import { computed, nextTick, ref } from 'vue';
import InvoiceController from '@/actions/Modules/Invoices/Http/InvoiceController';
import InvoiceDesignController from '@/actions/Modules/Invoices/Http/InvoiceDesignController';
import FileDrop from '@/components/FileDrop.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import PdfPreview from '@/components/PdfPreview.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import CustomerLooks from '../components/CustomerLooks.vue';
import DocumentLook from '../components/DocumentLook.vue';

type Field = {
    key: string | null;
    label: string;
    type: string;
    options: string[];
    print: boolean;
};

type DocumentType = 'invoices' | 'quotes' | 'reports';

type Look = {
    same: boolean;
    color: string | null;
    font: string | null;
    size: string | null;
    logo_position: string | null;
    logo_size: string | null;
};

type Version = {
    id: string;
    document?: DocumentType;
    replaced_at: string;
    by: string | null;
    options: { layout?: string; same?: boolean };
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
        payment_qr: string | null;
        columns: string[];
        intro: string | null;
        outro: string | null;
        header_line?: string | null;
        footer_line?: string | null;
        fields: Field[];
        documents?: Record<'quotes' | 'reports', Look>;
        looks?: InstanceType<typeof CustomerLooks>['$props']['looks'];
        versions: Version[];
    };
    choices: {
        layouts: string[];
        font: string[];
        size: string[];
        logo_position: string[];
        logo_size: string[];
        address_position: string[];
        payment_qr: string[];
        columns: string[];
        field_types: string[];
    };
    /** The uploaded payment code as a data address (S-1745). */
    qrImage?: string | null;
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
    payment_qr: props.design.payment_qr ?? '',
    columns: [...props.design.columns],
    intro: props.design.intro ?? '',
    outro: props.design.outro ?? '',
    header_line: props.design.header_line ?? '',
    footer_line: props.design.footer_line ?? '',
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
// The look alone: what the sample shows and a version keeps.
const look = () => ({
    layout: form.layout,
    color: form.color || null,
    font: form.font || null,
    size: form.size || null,
    logo_position: form.logo_position || null,
    logo_size: form.logo_size || null,
    address_position: form.address_position || null,
    payment_qr: form.payment_qr || null,
    columns: form.columns,
    intro: form.intro || null,
    outro: form.outro || null,
    header_line: form.header_line || null,
    footer_line: form.footer_line || null,
});
const payload = () => ({
    ...look(),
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
        'payment_qr',
        'intro',
        'outro',
        'header_line',
        'footer_line',
    ] as const) {
        if (form[key]) {
            query.set(key, form[key]);
        }
    }
    form.columns.forEach((column) => query.append('columns[]', column));

    return `${InvoiceController.sample.url()}?${query.toString()}`;
});

// Beside the form from 1024 px, below that width a second step (S-1704).
const wide = useMediaQuery('(min-width: 1024px)');
const second = ref(false);
const sampleBody = computed(look);

// The form is made anew from what was restored. The look of quotes and reports
// makes itself anew, so the page stays on the chosen document.
const restore = (url: string, document: DocumentType = 'invoices') =>
    router.post(url, document === 'invoices' ? {} : { document }, {
        preserveState: document !== 'invoices',
    });

// Which document the page sets the look of.
const target = ref<DocumentType | 'looks'>('invoices');
const types_of_documents = ['invoices', 'quotes', 'reports', 'looks'] as const;
const ofInvoices = computed(() => ({
    color: form.color,
    font: form.font,
    size: form.size,
    // Invoices follow the logo position with the custom layout only.
    logo_position: form.layout === 'custom' ? form.logo_position : '',
    logo_size: form.logo_size,
}));
const versionName = (version: Version) =>
    (version.document ?? 'invoices') === 'invoices'
        ? t(`invoices:settings.design_${version.options.layout}`)
        : t(
              `invoices:design.${version.options.same ? 'look_same' : 'look_own'}`,
          );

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
const paymentQrs = computed(() =>
    options(props.choices.payment_qr, (v) =>
        t(`invoices:design.payment_qr_${v || 'none'}`),
    ),
);
// The picture has its own action: the form of the design does not carry it.
const qr = useForm<{ image: File | null }>({ image: null });
const uploadQr = () =>
    qr.post(InvoiceDesignController.uploadQr.url(), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => qr.reset(),
    });
const removeQr = () =>
    qr.delete(InvoiceDesignController.removeQr.url(), {
        preserveScroll: true,
        preserveState: true,
    });
const types = computed(() =>
    props.choices.field_types.map((value) => ({
        value,
        text: t(`invoices:design.type_${value}`),
    })),
);
const columnName = (column: string) => t(`invoices:document.${column}`);

async function move(index: number, by: number, event: Event): Promise<void> {
    const pressed = event.currentTarget as HTMLButtonElement;
    const row = pressed.parentElement;
    const [column] = form.columns.splice(index, 1);
    form.columns.splice(index + by, 0, column);
    await nextTick();
    // The row may have been moved in the page, and at an end the arrow is off.
    (pressed.disabled
        ? row?.querySelector<HTMLButtonElement>('button:not(:disabled)')
        : pressed
    )?.focus();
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

    <div class="px-4 py-6">
        <div
            v-if="!wide && target === 'invoices'"
            class="mb-4 flex max-w-3xl gap-2"
        >
            <Button
                v-for="(name, i) in [
                    $t('invoices:design.step_edit'),
                    $t('core:preview.open'),
                ]"
                :key="i"
                type="button"
                class="min-h-10 flex-1"
                :variant="second === (i === 1) ? 'default' : 'secondary'"
                :aria-pressed="second === (i === 1)"
                data-test="dialog-step"
                @click="second = i === 1"
                >{{ name }}</Button
            >
        </div>
        <div class="lg:grid lg:grid-cols-2 lg:items-start lg:gap-6">
            <form
                class="@container max-w-3xl min-w-0 space-y-8"
                :class="second && 'max-lg:hidden'"
                @submit.prevent="target === 'invoices' && save()"
            >
                <Heading
                    :title="$t('invoices:design.title')"
                    :description="$t('invoices:design.description')"
                />

                <div
                    class="flex flex-wrap items-center gap-2"
                    role="group"
                    :aria-label="$t('invoices:design.for')"
                >
                    <span class="text-sm">{{ $t('invoices:design.for') }}</span>
                    <Button
                        v-for="type in types_of_documents"
                        :key="type"
                        type="button"
                        class="min-h-10"
                        :variant="target === type ? 'default' : 'secondary'"
                        :aria-pressed="target === type"
                        :data-test="`for-${type}`"
                        @click="target = type"
                        >{{ $t(`invoices:design.for_${type}`) }}</Button
                    >
                </div>

                <template v-if="design.documents">
                    <DocumentLook
                        v-for="type in ['quotes', 'reports'] as const"
                        v-show="target === type"
                        :key="type + JSON.stringify(design.documents[type])"
                        :type="type"
                        :look="design.documents[type]"
                        :invoice="ofInvoices"
                        :choices="choices"
                    />
                </template>

                <CustomerLooks
                    v-show="target === 'looks'"
                    :looks="design.looks ?? []"
                    :layouts="layoutNames"
                    :choices="choices"
                />

                <section v-show="target === 'invoices'" class="space-y-4">
                    <h2 class="font-semibold">
                        {{ $t('invoices:design.look') }}
                    </h2>
                    <div class="grid gap-4 @md:grid-cols-2">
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
                        <Label for="color">{{
                            $t('invoices:design.color')
                        }}</Label>
                        <div class="flex flex-wrap items-center gap-2">
                            <input
                                id="color"
                                type="color"
                                class="h-10 w-16 rounded-input border border-input"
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

                <section
                    v-if="form.layout === 'custom'"
                    v-show="target === 'invoices'"
                    class="space-y-4"
                >
                    <h2 class="font-semibold">
                        {{ $t('invoices:design.positions') }}
                    </h2>
                    <div class="grid gap-4 @md:grid-cols-2">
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

                <section v-show="target === 'invoices'" class="space-y-3">
                    <h2 class="font-semibold">
                        {{ $t('invoices:design.columns') }}
                    </h2>
                    <p class="text-sm text-muted-foreground">
                        {{ $t('invoices:design.columns_help') }}
                    </p>
                    <label class="flex min-h-10 items-center gap-2 text-sm">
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
                                    @click="move(index, -1, $event)"
                                    ><ArrowUp class="size-4"
                                /></Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    :disabled="
                                        index === form.columns.length - 1
                                    "
                                    :aria-label="
                                        $t('invoices:design.down', {
                                            name: columnName(column),
                                        })
                                    "
                                    @click="move(index, 1, $event)"
                                    ><ArrowDown class="size-4"
                                /></Button>
                            </span>
                        </li>
                    </ol>
                    <InputError :message="errors.columns" />
                </section>

                <section v-show="target === 'invoices'" class="space-y-3">
                    <SelectField
                        v-model="form.payment_qr"
                        name="payment_qr"
                        :label="$t('invoices:design.payment_qr')"
                        :options="paymentQrs"
                        :errors="errors"
                    />
                    <p class="text-sm text-muted-foreground">
                        {{ $t('invoices:design.payment_qr_help') }}
                    </p>
                    <div
                        v-if="form.payment_qr === 'own'"
                        class="space-y-3"
                        data-test="qr-own"
                    >
                        <img
                            v-if="qrImage"
                            :src="qrImage"
                            :alt="$t('invoices:design.payment_qr_current')"
                            class="size-40 rounded-md border border-input object-contain"
                            data-test="qr-current"
                        />
                        <FileDrop
                            v-model="qr.image"
                            name="image"
                            accept="image/png,image/jpeg"
                            :label="$t('invoices:design.payment_qr_image')"
                            :help="$t('invoices:design.payment_qr_image_help')"
                            :error="qr.errors.image"
                        />
                        <div class="flex flex-wrap gap-2">
                            <Button
                                type="button"
                                variant="secondary"
                                :disabled="!qr.image || qr.processing"
                                data-test="qr-upload"
                                @click="uploadQr"
                                >{{
                                    $t('invoices:design.payment_qr_upload')
                                }}</Button
                            >
                            <Button
                                v-if="qrImage"
                                type="button"
                                variant="ghost"
                                :disabled="qr.processing"
                                data-test="qr-remove"
                                @click="removeQr"
                                >{{
                                    $t('invoices:design.payment_qr_remove')
                                }}</Button
                            >
                        </div>
                    </div>
                </section>

                <section v-show="target === 'invoices'" class="space-y-4">
                    <h2 class="font-semibold">
                        {{ $t('invoices:design.texts') }}
                    </h2>
                    <p class="text-sm text-muted-foreground">
                        {{ $t('invoices:design.texts_help') }}
                    </p>
                    <div
                        v-for="name in ['intro', 'outro'] as const"
                        :key="name"
                        class="grid gap-1.5"
                    >
                        <Label :for="name">{{
                            $t(`invoices:design.${name}`)
                        }}</Label>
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
                    <p class="text-sm text-muted-foreground">
                        {{ $t('invoices:design.lines_help') }}
                    </p>
                    <div
                        v-for="name in ['header_line', 'footer_line'] as const"
                        :key="name"
                        class="grid gap-1.5"
                    >
                        <Label :for="name">{{
                            $t(`invoices:design.${name}`)
                        }}</Label>
                        <textarea
                            :id="name"
                            v-model="form[name]"
                            rows="4"
                            maxlength="200"
                            dir="auto"
                            class="block w-full rounded-input border border-input bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                        />
                        <InputError :message="errors[name]" />
                    </div>
                </section>

                <section v-show="target === 'invoices'" class="space-y-3">
                    <h2 class="font-semibold">
                        {{ $t('invoices:design.fields') }}
                    </h2>
                    <p class="text-sm text-muted-foreground">
                        {{ $t('invoices:design.fields_help') }}
                    </p>
                    <div
                        v-for="(field, index) in form.fields"
                        :key="index"
                        class="space-y-3 rounded-input border border-input p-3"
                        data-test="design-field"
                    >
                        <div class="grid gap-3 @md:grid-cols-2">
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
                        <div
                            v-if="field.type === 'select'"
                            class="grid gap-1.5"
                        >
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
                            <InputError
                                :message="errors[`fields.${index}.options`]"
                            />
                        </div>
                        <div
                            class="flex flex-wrap items-center justify-between gap-2"
                        >
                            <label
                                class="flex min-h-10 items-center gap-2 text-sm"
                            >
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

                <div
                    v-show="target === 'invoices'"
                    class="flex flex-wrap gap-2"
                >
                    <Button
                        :disabled="form.processing"
                        data-test="save-design"
                        >{{ $t('core:common.save') }}</Button
                    >
                    <Button as-child variant="secondary"
                        ><a
                            :href="previewUrl"
                            target="_blank"
                            data-test="preview-design"
                            >{{ $t('invoices:design.preview') }}</a
                        ></Button
                    >
                </div>

                <section
                    v-if="target !== 'looks'"
                    class="space-y-3"
                    data-test="design-history"
                >
                    <h2 class="font-semibold">
                        {{ $t('invoices:design.history') }}
                    </h2>
                    <p class="text-sm text-muted-foreground">
                        {{ $t('invoices:design.history_help') }}
                    </p>
                    <Button
                        type="button"
                        variant="secondary"
                        class="min-h-10"
                        data-test="restore-default"
                        @click="
                            restore(
                                InvoiceDesignController.restoreDefault.url(),
                                target,
                            )
                        "
                        >{{ $t('invoices:design.restore_default') }}</Button
                    >
                    <p v-if="!design.versions.length" class="text-sm">
                        {{ $t('invoices:design.history_none') }}
                    </p>
                    <ul v-else class="space-y-1">
                        <li
                            v-for="version in design.versions"
                            :key="version.id"
                            class="flex flex-wrap items-center justify-between gap-2 rounded-input border border-input px-3 py-1 text-sm"
                        >
                            <span class="min-w-0">
                                <bdi>{{
                                    formatDateTime(version.replaced_at)
                                }}</bdi>
                                <span v-if="version.by">
                                    · <bdi>{{ version.by }}</bdi></span
                                >
                                <span class="block text-muted-foreground"
                                    >{{
                                        $t(
                                            `invoices:design.for_${version.document ?? 'invoices'}`,
                                        )
                                    }}: {{ versionName(version) }}</span
                                >
                            </span>
                            <Button
                                type="button"
                                variant="ghost"
                                class="min-h-10"
                                :aria-label="
                                    $t('invoices:design.restore_label', {
                                        date: formatDateTime(
                                            version.replaced_at,
                                        ),
                                    })
                                "
                                :data-test="`restore-${version.id}`"
                                @click="
                                    restore(
                                        InvoiceDesignController.restore.url(
                                            version.id,
                                        ),
                                        version.document,
                                    )
                                "
                                >{{ $t('invoices:design.restore') }}</Button
                            >
                        </li>
                    </ul>
                </section>
            </form>
            <!-- A saved field or payment code is not in the posted look: it makes a new sample. -->
            <div
                v-if="(wide || second) && target === 'invoices'"
                class="h-[75dvh] min-w-0 lg:sticky lg:top-4 lg:h-[calc(100dvh-2rem)] lg:border-s"
                data-test="design-sample"
            >
                <PdfPreview
                    :key="JSON.stringify(design.fields) + (qrImage ?? '')"
                    :url="InvoiceController.liveSample.url()"
                    :body="sampleBody"
                    :name="$t('core:preview.open')"
                />
            </div>
        </div>
    </div>
</template>
