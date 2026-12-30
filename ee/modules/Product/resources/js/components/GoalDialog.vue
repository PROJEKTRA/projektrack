<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import GoalController from '@/actions/Modules/Product/Http/GoalController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextareaField from '@/components/TextareaField.vue';
import TextField from '@/components/TextField.vue';
import { t } from '@/i18n/strings';
import type { Errors, Goal, Named } from '../types';

const props = defineProps<{
    productId: string;
    goal: Goal | null;
    /** All goals of the product, to choose the one above. */
    goals: Goal[];
    people: Named[];
    /** Whether the person may change what people outside read. */
    share: boolean;
}>();
const open = defineModel<boolean>('open', { required: true });

const form = useForm({
    title: '',
    reason: '',
    parent_id: '',
    responsible_id: '',
    starts_on: '',
    ends_on: '',
});
const errors = computed(() => form.errors as Errors);
const locked = computed(() => props.goal?.outside === true && !props.share);

watch(open, (now) => {
    if (now) {
        const g = props.goal;
        form.clearErrors();
        form.title = g?.title ?? '';
        form.reason = g?.reason ?? '';
        form.parent_id = g?.parent_id ?? '';
        form.responsible_id = g?.responsible?.id ?? '';
        form.starts_on = g?.starts_on ?? '';
        form.ends_on = g?.ends_on ?? '';
    }
});

function save(): void {
    const done = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };

    if (props.goal) {
        form.put(
            GoalController.update.url([props.productId, props.goal.id]),
            done,
        );
    } else {
        form.post(GoalController.store.url(props.productId), done);
    }
}

const above = computed(() => [
    { value: '', text: t('product:goal.first_level') },
    ...props.goals
        .filter((g) => g.parent_id === null && g.id !== props.goal?.id)
        .map((g) => ({ value: g.id, text: g.title })),
]);
const people = computed(() => {
    const now = props.goal?.responsible;

    return [
        { value: '', text: t('product:nobody') },
        ...(now && !props.people.some((p) => p.id === now.id)
            ? [now, ...props.people]
            : props.people
        ).map((p) => ({ value: p.id, text: p.name })),
    ];
});
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="goal ? $t('product:goal.edit') : $t('product:goal.create')"
        :save="$t('core:common.save')"
        :processing="form.processing"
        @submit="save"
    >
        <InputError class="sm:col-span-2" :message="errors.product" />
        <p
            v-if="goal?.outside"
            class="text-sm text-muted-foreground sm:col-span-2"
            data-test="outside"
        >
            {{ $t(share ? 'product:outside.live' : 'product:outside.locked') }}
        </p>
        <fieldset :disabled="locked" class="contents">
            <TextField
                v-model="form.title"
                class="sm:col-span-2"
                name="title"
                :label="$t('product:field.title')"
                :errors="errors"
                :maxlength="255"
                required
            />
        </fieldset>
        <TextareaField
            v-model="form.reason"
            class="sm:col-span-2"
            name="reason"
            :label="$t('product:field.reason')"
            :errors="errors"
            :rows="3"
            :maxlength="5000"
        />
        <TextField
            v-model="form.starts_on"
            name="starts_on"
            type="date"
            :label="$t('product:field.starts_on')"
            :errors="errors"
        />
        <TextField
            v-model="form.ends_on"
            name="ends_on"
            type="date"
            :label="$t('product:field.ends_on')"
            :errors="errors"
        />
        <SelectField
            v-model="form.responsible_id"
            name="responsible_id"
            :label="$t('product:field.responsible')"
            :errors="errors"
            :options="people"
        />
        <SelectField
            v-model="form.parent_id"
            name="parent_id"
            :label="$t('product:field.parent_id')"
            :errors="errors"
            :options="above"
        />
    </FormDialog>
</template>
