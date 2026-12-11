<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import PlanController from '@/actions/Modules/Projects/Http/PlanController';
import FormDialog from '@/components/FormDialog.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import type { PlanItem } from '@/lib/gantt';
import type { MilestoneData, Option } from '../types';

const props = defineProps<{
    projectId: string;
    /** The one to change, none for a new one. */
    item: PlanItem | null;
    data: MilestoneData | null;
    packages: Option[];
}>();
const open = defineModel<boolean>('open', { required: true });

const values = () => ({
    name: props.data?.name ?? '',
    due_date: props.item?.end ?? '',
    work_package_id: props.data?.work_package_id ?? '',
    billing_relevant: props.data?.billing_relevant ?? false,
    reached: props.data?.status === 'reached',
});
const form = useForm(values());
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

watch(open, (shown) => {
    if (shown) {
        form.defaults(values());
        form.reset();
        form.clearErrors();
    }
});

const then = { preserveScroll: true, onSuccess: () => (open.value = false) };

function submit(): void {
    const request = form.transform(({ reached, ...data }) => ({
        ...data,
        work_package_id: data.work_package_id || null,
        status: reached ? 'reached' : 'open',
    }));

    if (props.item) {
        request.put(
            PlanController.updateMilestone.url([
                props.projectId,
                props.item.id,
            ]),
            then,
        );
    } else {
        request.post(PlanController.storeMilestone.url(props.projectId), then);
    }
}

function remove(): void {
    if (props.item) {
        router.delete(
            PlanController.destroyMilestone.url([
                props.projectId,
                props.item.id,
            ]),
            then,
        );
    }
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="
            $t(
                item
                    ? 'projects:plan.edit_milestone'
                    : 'projects:plan.milestone',
            )
        "
        :save="$t('projects:save')"
        :processing="form.processing"
        @submit="submit"
    >
        <TextField
            v-model="form.name"
            name="name"
            :label="$t('projects:field.name')"
            :errors="errors"
            :maxlength="191"
            required
        />
        <TextField
            v-model="form.due_date"
            name="due_date"
            type="date"
            :label="$t('projects:plan.day')"
            :errors="errors"
            required
        />
        <SelectField
            v-model="form.work_package_id"
            name="work_package_id"
            :label="$t('projects:field.parent')"
            :errors="errors"
            :options="packages"
        />
        <label class="flex items-center gap-2 self-end pb-2 text-sm">
            <input v-model="form.billing_relevant" type="checkbox" />
            {{ $t('projects:plan.billing') }}
        </label>
        <label class="flex items-center gap-2 text-sm">
            <input v-model="form.reached" type="checkbox" />
            {{ $t('projects:plan.reached') }}
        </label>
        <Button
            v-if="item"
            type="button"
            variant="outline"
            class="justify-self-start"
            data-test="delete-milestone"
            @click="remove"
            >{{ $t('projects:plan.delete') }}</Button
        >
    </FormDialog>
</template>
