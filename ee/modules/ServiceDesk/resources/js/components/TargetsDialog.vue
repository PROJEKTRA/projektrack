<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import TargetsController from '@/actions/Modules/ServiceDesk/Http/TargetsController';
import FormDialog from '@/components/FormDialog.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import { parseMinutes } from '../minutes';
import type { ServiceHours, TargetSet } from '../types';

/** Within what time the company answers and solves, by priority (S-1899). */
const props = defineProps<{
    set: TargetSet | null;
    hours: ServiceHours[];
    priorities: string[];
    companies: { id: string; name: string }[];
    contracts: { id: string; name: string }[];
}>();
const open = defineModel<boolean>('open', { required: true });

const KINDS = ['reply', 'solve'] as const;
const form = useForm({
    for: 'all',
    for_id: '',
    service_hours_id: '',
    warn_percent: '75',
    nobody_minutes: '',
    targets: {} as Record<string, { reply: string; solve: string }>,
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const text = (minutes: number | null | undefined): string =>
    minutes ? formatHours(minutes) : '';

watch(open, (now) => {
    if (now) {
        const s = props.set;
        form.clearErrors();
        form.for = s?.for ?? 'all';
        form.for_id = s?.for_id ?? '';
        form.service_hours_id = s?.service_hours_id ?? props.hours[0]?.id ?? '';
        form.warn_percent = String(s?.warn_percent ?? 75);
        form.nobody_minutes = text(s?.nobody_minutes);
        form.targets = Object.fromEntries(
            props.priorities.map((p) => [
                p,
                {
                    reply: text(s?.targets[p]?.reply),
                    solve: text(s?.targets[p]?.solve),
                },
            ]),
        );
    }
});

const minutes = (typed: string): number | string | null =>
    typed.trim() === '' ? null : (parseMinutes(typed) ?? typed);

const whom = computed(() =>
    form.for === 'company' ? props.companies : props.contracts,
);
const then = { onSuccess: () => (open.value = false) };

function save(): void {
    form.transform((data) => ({
        ...data,
        for_id: data.for === 'all' ? null : data.for_id,
        // What is no time goes as it is typed: the server says so at its field.
        nobody_minutes: minutes(data.nobody_minutes),
        targets: Object.fromEntries(
            Object.entries(data.targets).map(([p, v]) => [
                p,
                Object.fromEntries(KINDS.map((k) => [k, minutes(v[k])])),
            ]),
        ),
    }));

    if (props.set) {
        form.put(TargetsController.update.url(props.set.id), then);
    } else {
        form.post(TargetsController.store.url(), then);
    }
}

function remove(): void {
    if (
        props.set &&
        window.confirm(
            t('servicedesk:targets.remove_confirm', {
                name: props.set.name ?? t('servicedesk:targets.for.all'),
            }),
        )
    ) {
        router.delete(TargetsController.destroy.url(props.set.id), then);
    }
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="$t(`servicedesk:targets.${set ? 'edit' : 'add'}`)"
        :description="$t('servicedesk:targets.hint')"
        :save="$t('servicedesk:save')"
        :processing="form.processing"
        @submit="save"
    >
        <template v-if="!set">
            <SelectField
                v-model="form.for"
                name="for"
                :label="$t('servicedesk:targets.for.label')"
                :errors="errors"
                :options="
                    ['all', 'company', 'contract'].map((v) => ({
                        value: v,
                        text: $t(`servicedesk:targets.for.${v}`),
                    }))
                "
                @change="form.for_id = ''"
            />
            <SelectField
                v-if="form.for !== 'all'"
                v-model="form.for_id"
                name="for_id"
                required
                :label="$t(`servicedesk:targets.for.${form.for}`)"
                :errors="errors"
                :options="[
                    { value: '', text: $t('servicedesk:portal.choose') },
                    ...whom.map((w) => ({ value: w.id, text: w.name })),
                ]"
            />
        </template>
        <SelectField
            v-model="form.service_hours_id"
            name="service_hours_id"
            :label="$t('servicedesk:hours.title')"
            :errors="errors"
            :options="hours.map((h) => ({ value: h.id, text: h.name }))"
        />
        <TextField
            v-model="form.warn_percent"
            name="warn_percent"
            inputmode="numeric"
            required
            :label="$t('servicedesk:targets.warn')"
            :errors="errors"
        />
        <p class="text-sm text-muted-foreground sm:col-span-2">
            {{ $t('servicedesk:targets.times_hint') }}
        </p>
        <fieldset
            v-for="p in priorities"
            :key="p"
            class="grid gap-3 sm:col-span-2 sm:grid-cols-2"
        >
            <legend class="mb-1 text-sm font-medium">
                {{ $t(`work:priority.${p}`) }}
            </legend>
            <template v-if="form.targets[p]">
                <TextField
                    v-for="k in KINDS"
                    :key="k"
                    v-model="form.targets[p][k]"
                    :name="`targets.${p}.${k}`"
                    :maxlength="9"
                    :label="$t(`servicedesk:clock.${k}`)"
                    :errors="errors"
                />
            </template>
        </fieldset>
        <TextField
            v-model="form.nobody_minutes"
            name="nobody_minutes"
            :maxlength="9"
            :label="$t('servicedesk:targets.nobody')"
            :errors="errors"
        />
        <p class="text-sm text-muted-foreground sm:col-span-2">
            {{ $t('servicedesk:targets.nobody_hint') }}
        </p>
        <div v-if="set" class="sm:col-span-2">
            <Button
                type="button"
                variant="ghost"
                data-test="remove-targets"
                @click="remove"
                >{{ $t('servicedesk:targets.remove') }}</Button
            >
        </div>
    </FormDialog>
</template>
