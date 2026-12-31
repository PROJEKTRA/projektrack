<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import WorkPackageController from '@/actions/Modules/Projects/Http/WorkPackageController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import { formatMinor } from '@/lib/money';
import OwnFields from './OwnFields.vue';
import { fieldValues } from '../customFields';
import { memberChoices } from '../people';
import { readPlan } from '../plan';
import type { CustomField, PackageData, ProjectDetails } from '../types';

const props = defineProps<{
    project: ProjectDetails;
    workPackage: PackageData | null;
    categories: { value: string; text: string; hidden: boolean }[];
    /** Work roles of the rates module; the field is hidden without them (S-1710). */
    jobRoles: { id: string; name: string }[];
    /** Whether the user may see and set the planned cost (S-0942). */
    cost: boolean;
    /** Own fields of the company on work packages (S-1811). */
    fields?: CustomField[];
}>();
const open = defineModel<boolean>('open', { required: true });

function values() {
    const p = props.workPackage;

    return {
        name: p?.name ?? '',
        parent_id: '',
        status: p?.status ?? 'open',
        contract_id: p?.contract_id ?? '',
        planned_minutes:
            p?.planned_minutes == null ? '' : formatHours(p.planned_minutes),
        planned_cost_minor:
            p?.planned_cost_minor == null
                ? ''
                : formatMinor(p.planned_cost_minor, props.project.currency),
        percent_complete: String(p?.percent_complete ?? 0),
        start_date: p?.start_date ?? null,
        end_date: p?.end_date ?? null,
        billable: p?.billable ?? true,
        service_category: p?.service_category ?? '',
        owner_id: p?.owner_id ?? '',
        assignee_ids: [...(p?.assignee_ids ?? [])],
        role_ids: [...(p?.role_ids ?? [])],
        fields: fieldValues(props.fields, p?.fields),
    };
}

const form = useForm(values());
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

// Owner and assignees are members of the project (S-0942); the server checks again.
const people = computed(() => {
    const now = new Date();
    const today = [
        now.getFullYear(),
        String(now.getMonth() + 1).padStart(2, '0'),
        String(now.getDate()).padStart(2, '0'),
    ].join('-');

    return memberChoices(props.project.members, today);
});
// A package with others below takes its percent from them (S-1828).
const hasBelow = computed(() =>
    props.project.work_packages?.some(
        (p) => p.parent_id === props.workPackage?.id,
    ),
);
const assigneeError = computed(
    () =>
        errors.value.assignee_ids ??
        Object.entries(errors.value).find(([key]) =>
            key.startsWith('assignee_ids.'),
        )?.[1],
);

watch(open, (shown) => {
    if (shown) {
        form.defaults(values());
        form.reset();
        form.clearErrors();
    }
});

function submit(): void {
    // Text that cannot be read stays in the dialog as an error and is never sent.
    const plan = readPlan(
        form.planned_minutes,
        form.planned_cost_minor,
        props.project.currency,
        props.cost,
    );
    form.clearErrors('planned_minutes', 'planned_cost_minor');

    if (Object.keys(plan.errors).length > 0) {
        form.setError(plan.errors);

        return;
    }

    // The planned cost is sent only by those who may see cost.
    const request = form.transform(
        // eslint-disable-next-line @typescript-eslint/no-unused-vars
        ({ planned_cost_minor, role_ids, percent_complete, ...data }) => ({
            ...data,
            ...(props.workPackage && !hasBelow.value
                ? { percent_complete: percent_complete.trim() || '0' }
                : {}),
            // Without work roles to choose from the dialog leaves the roles of the package as they are.
            ...(props.jobRoles.length > 0 ? { role_ids } : {}),
            parent_id: data.parent_id || null,
            contract_id: data.contract_id || null,
            service_category: data.service_category || null,
            owner_id: data.owner_id || null,
            ...plan.values,
        }),
    );
    const then = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };

    if (props.workPackage) {
        request.put(
            WorkPackageController.update.url([
                props.project.id,
                props.workPackage.id,
            ]),
            then,
        );
    } else {
        request.post(WorkPackageController.store.url(props.project.id), then);
    }
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="
            $t(workPackage ? 'projects:edit_package' : 'projects:new_package')
        "
        :save="$t('projects:save')"
        :processing="form.processing"
        @submit="submit"
    >
        <TextField
            v-model="form.name"
            name="name"
            :label="$t('projects:field.name')"
            :hint="
                $page.props.modules?.includes('work')
                    ? $t('core:what.vs.package_task')
                    : undefined
            "
            :errors="errors"
            required
        />
        <SelectField
            v-if="!workPackage"
            v-model="form.parent_id"
            name="parent_id"
            :label="$t('projects:field.parent')"
            :errors="errors"
            :options="[
                { value: '', text: t('projects:top_level') },
                ...project.work_packages.map((p) => ({
                    value: p.id,
                    text: `${p.wbs_code} ${p.name}`,
                })),
            ]"
        />
        <SelectField
            v-else
            v-model="form.status"
            name="status"
            :label="$t('projects:field.status')"
            :errors="errors"
            :options="
                ['open', 'closed'].map((value) => ({
                    value,
                    text: t(`projects:status.${value}`),
                }))
            "
        />
        <template v-if="workPackage">
            <p v-if="hasBelow" class="self-end pb-2 text-sm">
                {{
                    $t('projects:percent_below', {
                        n: workPackage.percent_complete,
                    })
                }}
            </p>
            <div v-else class="grid content-start gap-1.5">
                <TextField
                    v-model="form.percent_complete"
                    name="percent_complete"
                    inputmode="numeric"
                    :label="$t('projects:field.percent_complete')"
                    :errors="errors"
                />
                <Button
                    v-if="
                        form.status === 'closed' &&
                        form.percent_complete !== '100'
                    "
                    type="button"
                    size="sm"
                    variant="outline"
                    class="justify-self-start"
                    data-test="percent-done"
                    @click="form.percent_complete = '100'"
                    >{{ $t('projects:percent_done') }}</Button
                >
            </div>
        </template>
        <SelectField
            v-model="form.contract_id"
            name="contract_id"
            :label="$t('projects:field.contract')"
            :errors="errors"
            :options="[
                { value: '', text: t('projects:no_contract') },
                ...project.contracts.map((c) => ({
                    value: c.id,
                    text: c.number,
                })),
            ]"
        />
        <SelectField
            v-model="form.service_category"
            name="service_category"
            :label="$t('projects:field.category')"
            :errors="errors"
            :options="[
                { value: '', text: t('projects:no_category') },
                ...categories.filter(
                    (c) =>
                        !c.hidden || c.value === workPackage?.service_category,
                ),
            ]"
        />
        <TextField
            v-model="form.planned_minutes"
            name="planned_minutes"
            :label="$t('projects:field.planned_hours')"
            :errors="errors"
        />
        <div v-if="cost" class="grid content-start gap-1.5">
            <TextField
                v-model="form.planned_cost_minor"
                name="planned_cost_minor"
                inputmode="decimal"
                :label="
                    $t('projects:field.planned_cost', {
                        currency: project.currency,
                    })
                "
                :errors="errors"
            />
            <p class="text-sm text-muted-foreground">
                {{ $t('projects:field.planned_cost_help') }}
            </p>
        </div>
        <label class="flex items-center gap-2 self-end pb-2 text-sm">
            <input v-model="form.billable" type="checkbox" />
            {{ $t('projects:field.billable') }}
        </label>
        <TextField
            v-model="form.start_date"
            name="start_date"
            type="date"
            :label="$t('projects:field.start_date')"
            :errors="errors"
        />
        <TextField
            v-model="form.end_date"
            name="end_date"
            type="date"
            :label="$t('projects:field.end_date')"
            :errors="errors"
        />
        <SelectField
            v-model="form.owner_id"
            name="owner_id"
            :label="$t('projects:field.owner')"
            :errors="errors"
            :options="[{ value: '', text: t('projects:no_owner') }, ...people]"
        />
        <OwnFields
            v-model="form.fields"
            :fields="fields ?? []"
            :errors="errors"
        />
        <fieldset
            v-if="jobRoles.length > 0"
            class="grid content-start gap-1.5"
            data-test="package-roles"
        >
            <legend class="mb-1.5 text-sm font-medium">
                {{ $t('projects:field.roles') }}
            </legend>
            <p class="text-sm text-muted-foreground">
                {{ $t('projects:field.roles_help') }}
            </p>
            <label
                v-for="role in jobRoles"
                :key="role.id"
                class="flex items-center gap-2 text-sm"
            >
                <input
                    v-model="form.role_ids"
                    type="checkbox"
                    :value="role.id"
                    name="role_ids[]"
                />
                <bdi>{{ role.name }}</bdi>
            </label>
            <InputError :message="errors.role_ids" />
        </fieldset>
        <fieldset class="grid content-start gap-1.5" data-test="assignees">
            <legend class="mb-1.5 text-sm font-medium">
                {{ $t('projects:field.assignees') }}
            </legend>
            <p v-if="people.length === 0" class="text-sm text-muted-foreground">
                {{ $t('projects:none') }}
            </p>
            <label
                v-for="person in people"
                :key="person.value"
                class="flex items-center gap-2 text-sm"
            >
                <input
                    v-model="form.assignee_ids"
                    type="checkbox"
                    :value="person.value"
                    name="assignee_ids[]"
                />
                <bdi>{{ person.text }}</bdi>
            </label>
            <InputError :message="assigneeError" />
        </fieldset>
    </FormDialog>
</template>
