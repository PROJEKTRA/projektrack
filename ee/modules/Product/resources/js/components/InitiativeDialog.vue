<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import InitiativeController from '@/actions/Modules/Product/Http/InitiativeController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextareaField from '@/components/TextareaField.vue';
import TextField from '@/components/TextField.vue';
import { t } from '@/i18n/strings';
import type { Errors, Initiative, Named } from '../types';
import { HORIZONS } from '../types';

const props = defineProps<{
    productId: string;
    initiative: Initiative | null;
    people: Named[];
    goals: Named[];
    /** Whether the person may change what people outside read. */
    share: boolean;
}>();
const open = defineModel<boolean>('open', { required: true });

const form = useForm({
    title: '',
    description: '',
    goal_id: '',
    responsible_id: '',
    state: 'planned',
    starts_on: '',
    ends_on: '',
    horizon: 'later',
});
const errors = computed(() => form.errors as Errors);
const locked = computed(
    () => props.initiative?.outside === true && !props.share,
);

watch(
    open,
    (now) => {
        if (now) {
            const i = props.initiative;
            form.clearErrors();
            form.title = i?.title ?? '';
            form.description = i?.description ?? '';
            form.goal_id = i?.goal?.id ?? '';
            form.responsible_id = i?.responsible?.id ?? '';
            form.state = i?.state ?? 'planned';
            form.starts_on = i?.starts_on ?? '';
            form.ends_on = i?.ends_on ?? '';
            form.horizon = i?.horizon ?? 'later';
        }
    },
    { immediate: true },
);

function save(): void {
    const done = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };

    if (props.initiative) {
        form.put(
            InitiativeController.update.url([
                props.productId,
                props.initiative.id,
            ]),
            done,
        );
    } else {
        form.post(InitiativeController.store.url(props.productId), done);
    }
}

const people = computed(() => {
    const now = props.initiative?.responsible;

    return [
        { value: '', text: t('product:nobody') },
        // Who has left meanwhile stays until somebody else is named.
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
        :title="
            initiative
                ? $t('product:initiative.edit')
                : $t('product:initiative.create')
        "
        :save="$t('core:common.save')"
        :processing="form.processing"
        @submit="save"
    >
        <InputError class="sm:col-span-2" :message="errors.product" />
        <p
            v-if="initiative?.outside"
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
        </fieldset>
        <SelectField
            v-model="form.responsible_id"
            name="responsible_id"
            :label="$t('product:field.responsible')"
            :errors="errors"
            :options="people"
        />
        <fieldset :disabled="locked" class="contents">
            <SelectField
                v-model="form.horizon"
                name="horizon"
                :label="$t('product:field.horizon')"
                :errors="errors"
                :options="
                    HORIZONS.map((h) => ({
                        value: h,
                        text: $t(`product:horizon.${h}`),
                    }))
                "
            />
            <SelectField
                v-model="form.goal_id"
                name="goal_id"
                :label="$t('product:field.goal_id')"
                :errors="errors"
                :options="[
                    { value: '', text: $t('product:goal.without') },
                    ...goals.map((g) => ({ value: g.id, text: g.name })),
                ]"
            />
            <SelectField
                v-model="form.state"
                name="state"
                :label="$t('product:field.state')"
                :errors="errors"
                :options="
                    ['planned', 'in_progress', 'done', 'dropped'].map((s) => ({
                        value: s,
                        text: $t(`product:initiative.state.${s}`),
                    }))
                "
            />
        </fieldset>
        <TextareaField
            v-model="form.description"
            class="sm:col-span-2"
            name="description"
            :label="$t('product:field.description')"
            :errors="errors"
            :rows="4"
            :maxlength="16000"
        />
    </FormDialog>
</template>
