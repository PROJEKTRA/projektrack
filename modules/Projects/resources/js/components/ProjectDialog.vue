<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import TemplateController from '@/actions/Modules/Projects/Http/TemplateController';
import CurrencyField from '@/components/CurrencyField.vue';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { t } from '@/i18n/strings';
import { formatHours, parseHours } from '@/lib/hours';
import type {
    Option,
    ProjectDetails,
    ProjectFormMeta,
    TemplateCard,
} from '../types';

const props = defineProps<{
    meta: ProjectFormMeta;
    project?: ProjectDetails;
    /** What a new project is made from. */
    template?: TemplateCard;
    /** The project a new one takes its plan and tasks from (S-1804). */
    copyOf?: ProjectDetails;
    /** Who can be chosen for the places of the template. */
    people?: Option[];
}>();
const open = defineModel<boolean>('open', { required: true });

/** Each place of the template on its own: a role asked for twice is two of them. */
const places = computed(() =>
    (props.people?.length ? (props.template?.team ?? []) : []).flatMap(
        ({ role, name, count }) =>
            Array.from({ length: count }, (_, i) => ({
                role,
                label: count > 1 ? `${name} ${i + 1}` : name,
            })),
    ),
);

function values() {
    const p = props.project;
    const from = props.copyOf;

    return {
        name:
            p?.name ??
            (from ? t('projects:copy_name', { name: from.name }) : ''),
        company_id:
            p?.company_id ??
            from?.company_id ??
            props.meta.companies[0]?.value ??
            '',
        status: p?.status ?? 'active',
        billing_model:
            p?.billing_model ??
            from?.billing_model ??
            props.template?.billing_model ??
            'time_and_material',
        start_date: p?.start_date ?? null,
        end_date: p?.end_date ?? null,
        budget_minutes:
            p?.budget_minutes == null ? '' : formatHours(p.budget_minutes),
        budget_minor:
            p?.budget_minor == null ? '' : (p.budget_minor / 100).toFixed(2),
        currency: p?.currency ?? from?.currency ?? props.meta.currency,
        amber_percent: p?.amber_percent ?? 90,
        // Own fields (BL-052): what stands in them, text as typed.
        fields: Object.fromEntries(
            (props.meta.fields ?? []).map((f) => [
                f.id,
                p?.fields?.[f.id] ?? '',
            ]),
        ),
        // One entry for each person the template asks for; empty stays open.
        team: places.value.map(() => ''),
    };
}

const form = useForm(values());
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

/** The places that stay open are left out, so a refusal names no field of its own. */
const teamError = computed(
    () =>
        Object.entries(errors.value).find(([key]) =>
            key.startsWith('team'),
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
    const request = form.transform(
        ({ budget_minutes, budget_minor, status, fields, team, ...rest }) => ({
            ...rest,
            fields,
            ...(places.value.length > 0
                ? {
                      team: team.flatMap((user_id, i) =>
                          user_id === ''
                              ? []
                              : [
                                    {
                                        user_id,
                                        project_role_id: places.value[i].role,
                                    },
                                ],
                      ),
                  }
                : {}),
            ...(props.project ? { status } : {}),
            // An unreadable value is sent as it is, so the server refuses it.
            // The hour budget of an existing project only from those who may see it,
            // the money budget too: the server refuses it otherwise (BL-124).
            ...(!props.project || props.meta.can.money
                ? {
                      budget_minutes:
                          budget_minutes === ''
                              ? null
                              : (parseHours(budget_minutes) ?? budget_minutes),
                  }
                : {}),
            ...(props.meta.can.money
                ? { budget_minor: minor(budget_minor) }
                : {}),
        }),
    );
    const then = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };

    if (props.project) {
        request.put(ProjectController.update.url(props.project.id), then);
    } else {
        request.post(
            props.copyOf
                ? TemplateController.copy.url(props.copyOf.id)
                : props.template
                  ? TemplateController.start.url(props.template.key)
                  : ProjectController.store.url(),
            then,
        );
    }
}

function minor(text: string): number | string | null {
    const match = /^(\d{1,10})(?:[.,](\d{1,2}))?$/.exec(text.trim());

    return text === ''
        ? null
        : match
          ? Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0'))
          : text;
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="
            $t(
                project
                    ? 'projects:edit_title'
                    : copyOf
                      ? 'projects:copy'
                      : 'projects:new',
            )
        "
        :description="
            project
                ? undefined
                : $t(
                      copyOf
                          ? 'projects:copy_hint'
                          : 'projects:dialog_description',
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
            required
        />
        <SelectField
            v-model="form.company_id"
            name="company_id"
            :label="$t('projects:field.company')"
            :errors="errors"
            :options="meta.companies"
        />
        <SelectField
            v-model="form.billing_model"
            name="billing_model"
            :label="$t('projects:field.billing_model')"
            :errors="errors"
            :options="
                meta.billingModels.map((value) => ({
                    value,
                    text: t(`projects:billing.${value}`),
                }))
            "
        />
        <SelectField
            v-if="project"
            v-model="form.status"
            name="status"
            :label="$t('projects:field.status')"
            :errors="errors"
            :options="
                meta.statuses.map((value) => ({
                    value,
                    text: t(`projects:status.${value}`),
                }))
            "
        />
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
        <TextField
            v-if="!project || meta.can.money"
            v-model="form.budget_minutes"
            name="budget_minutes"
            :label="$t('projects:field.budget_hours')"
            :errors="errors"
        />
        <TextField
            v-if="meta.can.money"
            v-model="form.budget_minor"
            name="budget_minor"
            :label="$t('projects:field.budget')"
            :errors="errors"
        />
        <CurrencyField
            v-model="form.currency"
            name="currency"
            :label="$t('projects:field.currency')"
            :errors="errors"
        />
        <TextField
            v-model="form.amber_percent"
            name="amber_percent"
            type="number"
            :label="$t('projects:field.amber_percent')"
            :errors="errors"
            required
        />
        <template v-for="field in meta.fields ?? []" :key="field.id">
            <SelectField
                v-if="field.type === 'select'"
                v-model="form.fields[field.id]"
                :name="`fields.${field.id}`"
                :label="field.name"
                :errors="errors"
                :options="[
                    { value: '', text: t('projects:choose') },
                    ...field.options.map((value) => ({
                        value,
                        text: value,
                    })),
                ]"
            />
            <TextField
                v-else
                v-model="form.fields[field.id]"
                :name="`fields.${field.id}`"
                :type="field.type === 'date' ? 'date' : 'text'"
                :label="field.name"
                :maxlength="255"
                :errors="errors"
                :required="field.required"
            />
        </template>
        <InputError class="sm:col-span-2" :message="errors.fields" />
        <fieldset v-if="places.length > 0" class="space-y-4">
            <legend class="font-medium">{{ $t('projects:team.title') }}</legend>
            <p class="text-sm text-muted-foreground">
                {{ $t('projects:team.hint') }}
            </p>
            <SelectField
                v-for="(place, i) in places"
                :key="`${place.role}-${i}`"
                v-model="form.team[i]"
                :name="`team.${i}`"
                :label="place.label"
                :errors="errors"
                :options="[
                    { value: '', text: t('projects:team.open') },
                    ...(people ?? []),
                ]"
            />
            <InputError :message="teamError" />
        </fieldset>
    </FormDialog>
</template>
