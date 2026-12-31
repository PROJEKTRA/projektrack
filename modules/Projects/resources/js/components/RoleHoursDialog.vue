<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Plus, X } from '@lucide/vue';
import { computed, watch } from 'vue';
import RoleQuotaController from '@/actions/Modules/Projects/Http/RoleQuotaController';
import FormDialog from '@/components/FormDialog.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import { hoursUnread, readHours } from '../money';
import type { ContractData } from '../types';

const props = defineProps<{
    projectId: string;
    contract: ContractData | null;
    jobRoles: { id: string; name: string }[];
}>();
const open = defineModel<boolean>('open', { required: true });

type Row = { job_role_id: string; period: string; minutes: string };
const form = useForm<{ quotas: Row[] }>({ quotas: [] });
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

watch(open, (shown) => {
    if (shown) {
        form.quotas = (props.contract?.quotas ?? []).map((q) => ({
            job_role_id: q.job_role_id ?? '',
            period: q.period,
            minutes: formatHours(q.minutes),
        }));
        form.clearErrors();

        if (form.quotas.length === 0) {
            add();
        }
    }
});

function add(): void {
    form.quotas.push({ job_role_id: '', period: 'month', minutes: '' });
}

// A role that is no longer offered keeps its hours.
const roles = computed(() => [
    { value: '', text: t('projects:quota.whole') },
    ...props.jobRoles.map((r) => ({ value: r.id, text: r.name })),
    ...(props.contract?.quotas ?? [])
        .filter(
            (q, i, all) =>
                all.findIndex((o) => o.job_role_id === q.job_role_id) === i,
        )
        .flatMap((q) =>
            q.job_role_id === null ||
            props.jobRoles.some((r) => r.id === q.job_role_id)
                ? []
                : [{ value: q.job_role_id, text: q.role }],
        ),
]);
// The whole contract for its whole term is its budget of hours.
const periods = (role: string) =>
    ['month', 'quarter', ...(role === '' ? [] : ['term'])].map((value) => ({
        value,
        text: t(`projects:quota.each_${value}`),
    }));

function submit(): void {
    if (!props.contract) {
        return;
    }

    // What cannot be read stays in the dialog as an error and is never sent as minutes.
    const unread = form.quotas.flatMap((q, i) =>
        q.minutes.trim() !== '' && readHours(q.minutes) === null
            ? [[`quotas.${i}.minutes`, hoursUnread()]]
            : [],
    );
    form.clearErrors();

    if (unread.length > 0) {
        form.setError(Object.fromEntries(unread));

        return;
    }

    form.transform(({ quotas }) => ({
        // A row nobody filled in is none.
        quotas: quotas
            .filter((q) => q.job_role_id !== '' || q.minutes !== '')
            .map((q) => ({
                ...q,
                job_role_id: q.job_role_id || null,
                minutes: readHours(q.minutes),
            })),
    })).put(
        RoleQuotaController.update.url([props.projectId, props.contract.id]),
        {
            preserveScroll: true,
            onSuccess: () => (open.value = false),
        },
    );
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="$t('projects:quota.title')"
        :description="$t('projects:quota.hint')"
        :save="$t('projects:save')"
        :processing="form.processing"
        @submit="submit"
    >
        <fieldset
            v-for="(row, i) in form.quotas"
            :key="i"
            class="grid items-start gap-3 rounded-md border p-3 sm:col-span-2 sm:grid-cols-[2fr_1fr_1.5fr_auto]"
            :data-test="`quota-${i}`"
        >
            <SelectField
                v-model="row.job_role_id"
                :name="`quotas.${i}.job_role_id`"
                :label="$t('projects:quota.role')"
                :errors="errors"
                :options="roles"
                @update:model-value="
                    row.period === 'term' && (row.period = 'month')
                "
            />
            <TextField
                v-model="row.minutes"
                :name="`quotas.${i}.minutes`"
                :label="$t('projects:quota.hours')"
                :errors="errors"
            />
            <SelectField
                v-model="row.period"
                :name="`quotas.${i}.period`"
                :label="$t('projects:quota.period')"
                :errors="errors"
                :options="periods(row.job_role_id)"
            />
            <Button
                type="button"
                variant="ghost"
                size="icon"
                class="sm:mt-6"
                :aria-label="$t('projects:remove')"
                @click="form.quotas.splice(i, 1)"
                ><X class="size-4"
            /></Button>
        </fieldset>
        <p
            v-if="errors.quotas"
            class="text-sm text-destructive sm:col-span-2"
            role="alert"
        >
            {{ errors.quotas }}
        </p>
        <Button
            type="button"
            variant="secondary"
            class="justify-self-start"
            data-test="add-quota"
            @click="add"
            ><Plus class="size-4" />{{ $t('projects:quota.add') }}</Button
        >
    </FormDialog>
</template>
