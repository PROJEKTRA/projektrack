<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import PlanController from '@/actions/Modules/Projects/Http/PlanController';
import FormDialog from '@/components/FormDialog.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { t } from '@/i18n/strings';
import type { PlanItem, PlanLink } from '@/lib/gantt';

const props = defineProps<{
    projectId: string;
    items: PlanItem[];
    /** The one to change, none for a new one. */
    link: PlanLink | null;
}>();
const open = defineModel<boolean>('open', { required: true });

const values = () => ({
    from: props.link?.from ?? '',
    to: props.link?.to ?? '',
    kind: props.link?.kind ?? 'FS',
    lag: String(props.link?.lag ?? 0),
});
const form = useForm(values());
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const choices = computed(() => [
    { value: '', text: t('projects:plan.choose') },
    ...props.items.map((i) => ({
        value: i.key,
        text: `${i.code} ${i.name}`.trim(),
    })),
]);

watch(open, (shown) => {
    if (shown) {
        form.defaults(values());
        form.reset();
        form.clearErrors();
    }
});

function submit(): void {
    form.post(PlanController.link.url(props.projectId), {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="$t('projects:plan.dependency')"
        :save="$t('projects:save')"
        :processing="form.processing"
        @submit="submit"
    >
        <SelectField
            v-model="form.from"
            name="from"
            :label="$t('projects:plan.first')"
            :errors="errors"
            :options="choices"
        />
        <SelectField
            v-model="form.to"
            name="to"
            :label="$t('projects:plan.second')"
            :errors="errors"
            :options="choices"
        />
        <SelectField
            v-model="form.kind"
            name="kind"
            :label="$t('projects:plan.kind')"
            :errors="errors"
            :options="
                ['FS', 'SS', 'FF', 'SF'].map((value) => ({
                    value,
                    text: t(`projects:plan.kind.${value.toLowerCase()}`),
                }))
            "
        />
        <TextField
            v-model="form.lag"
            name="lag"
            type="number"
            :label="$t('projects:plan.lag')"
            :errors="errors"
        />
    </FormDialog>
</template>
