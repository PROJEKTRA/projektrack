<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import ProductController from '@/actions/Modules/Product/Http/ProductController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextareaField from '@/components/TextareaField.vue';
import TextField from '@/components/TextField.vue';
import { t } from '@/i18n/strings';
import type { Errors, Named, Product } from '../types';
import CheckList from './CheckList.vue';

/** A new product with its projects, or the facts of one that is there. */
const props = defineProps<{
    product: Product | null;
    projects: Named[];
    people: Named[];
    colors: string[];
    measures: string[];
    needs: string[];
    /** Who is proposed as responsible for a new one. */
    self: string;
    /** Whether the person may change what people outside read. */
    share: boolean;
}>();
const open = defineModel<boolean>('open', { required: true });

const form = useForm({
    name: '',
    key: '',
    description: '',
    responsible_id: '',
    color: 'blue',
    measure: 'points',
    ready_needs: [] as string[],
    projects: [] as string[],
});
const errors = computed(() => form.errors as Errors);
const locked = computed(() => props.product?.outside === true && !props.share);

watch(open, (now) => {
    if (!now) {
        return;
    }

    form.clearErrors();
    proposed = '';
    form.name = props.product?.name ?? '';
    form.key = props.product?.key ?? '';
    form.description = props.product?.description ?? '';
    form.responsible_id = props.product
        ? (props.product.responsible?.id ?? '')
        : props.self;
    form.color = props.product?.color ?? props.colors[0] ?? 'blue';
    form.measure = props.product?.measure ?? 'points';
    form.ready_needs = [...(props.product?.ready_needs ?? [])];
    form.projects = [];
});

/** A short key from the first letters of the name while it is written, until somebody writes one. */
let proposed = '';
watch(
    () => form.name,
    (name) => {
        if (props.product || form.key !== proposed) {
            return;
        }

        form.key = proposed = name
            .normalize('NFD')
            .replace(/[^A-Za-z0-9]/g, '')
            .replace(/^\d+/, '')
            .slice(0, 3)
            .toUpperCase();
    },
);

function save(): void {
    const done = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };

    if (props.product) {
        form.put(ProductController.update.url(props.product.id), done);
    } else {
        form.post(ProductController.store.url(), done);
    }
}

const people = computed(() => [
    { value: '', text: t('product:nobody') },
    ...props.people.map((p) => ({ value: p.id, text: p.name })),
]);
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="product ? $t('product:edit') : $t('product:create')"
        :save="$t('core:common.save')"
        :processing="form.processing"
        @submit="save"
    >
        <InputError class="sm:col-span-2" :message="errors.product" />
        <p
            v-if="product?.outside"
            class="text-sm text-muted-foreground sm:col-span-2"
            data-test="outside"
        >
            {{ $t(share ? 'product:outside.live' : 'product:outside.locked') }}
        </p>
        <fieldset :disabled="locked" class="contents">
            <TextField
                v-model="form.name"
                name="name"
                :label="$t('product:field.name')"
                :errors="errors"
                :maxlength="120"
                required
            />
        </fieldset>
        <TextField
            v-model="form.key"
            name="key"
            :label="$t('product:field.key')"
            :hint="$t('product:field.key_hint')"
            :errors="errors"
            :maxlength="10"
            required
        />
        <SelectField
            v-model="form.responsible_id"
            name="responsible_id"
            :label="$t('product:field.responsible')"
            :errors="errors"
            :options="people"
        />
        <SelectField
            v-model="form.color"
            name="color"
            :label="$t('product:field.color')"
            :errors="errors"
            :options="
                colors.map((c) => ({
                    value: c,
                    text: $t(`product:color.${c}`),
                }))
            "
        />
        <SelectField
            v-model="form.measure"
            name="measure"
            :label="$t('product:field.measure')"
            :hint="$t('product:field.measure_hint')"
            :errors="errors"
            :options="
                measures.map((m) => ({
                    value: m,
                    text: $t(`product:measure.${m}`),
                }))
            "
        />
        <TextareaField
            v-model="form.description"
            class="sm:col-span-2"
            name="description"
            :label="$t('product:field.description')"
            :errors="errors"
            :rows="3"
            :maxlength="5000"
        />
        <CheckList
            v-model="form.ready_needs"
            class="sm:col-span-2"
            :label="$t('product:field.ready_needs')"
            :hint="$t('product:field.ready_needs_hint')"
            :options="
                needs.map((n) => ({
                    id: n,
                    name: $t(`product:ready.${n}`),
                }))
            "
        />
        <CheckList
            v-if="!product"
            v-model="form.projects"
            class="sm:col-span-2"
            :label="$t('product:field.projects')"
            :hint="$t('product:projects_hint')"
            :options="projects"
            :error="errors.projects"
        />
    </FormDialog>
</template>
