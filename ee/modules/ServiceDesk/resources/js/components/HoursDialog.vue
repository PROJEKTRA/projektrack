<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import TargetsController from '@/actions/Modules/ServiceDesk/Http/TargetsController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import type { ServiceHours, Span } from '../types';
import SpanFields from './SpanFields.vue';

/** When the service works: the week, holidays and days of their own (S-1899). */
const props = defineProps<{
    hours: ServiceHours | null;
    regions: { value: string; label: string }[];
    timezones: { value: string; label: string }[];
    timezone: string;
}>();
const open = defineModel<boolean>('open', { required: true });

const office = (): Span[] => [{ from: '08:00', to: '16:00' }];
const form = useForm({
    name: '',
    timezone: '',
    region: 'none',
    company_days: false,
    week: [] as Span[][],
    days: [] as { date: string; name: string; spans: Span[] }[],
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
/** Also what is said of one time of a day stands with the day. */
const errorOf = (field: string): string | undefined =>
    Object.entries(errors.value).find(
        ([key]) => key === field || key.startsWith(`${field}.`),
    )?.[1];

watch(open, (now) => {
    if (now) {
        const h = props.hours;
        form.clearErrors();
        form.name = h?.name ?? '';
        form.timezone = h?.timezone ?? props.timezone;
        form.region = h?.region ?? 'none';
        form.company_days = h?.company_days ?? false;
        form.week =
            h?.week.map((d) => d.map((s) => ({ ...s }))) ??
            Array.from({ length: 7 }, (_, i) => (i < 5 ? office() : []));
        form.days =
            h?.days.map((d) => ({
                ...d,
                spans: d.spans.map((s) => ({ ...s })),
            })) ?? [];
    }
});

const then = { onSuccess: () => (open.value = false) };

function save(): void {
    if (props.hours) {
        form.put(TargetsController.updateHours.url(props.hours.id), then);
    } else {
        form.post(TargetsController.storeHours.url(), then);
    }
}

function remove(): void {
    if (
        props.hours &&
        window.confirm(
            t('servicedesk:targets.remove_confirm', { name: props.hours.name }),
        )
    ) {
        router.delete(TargetsController.destroyHours.url(props.hours.id), {
            ...then,
            onError: (e) => form.setError(e),
        });
    }
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="$t(`servicedesk:hours.${hours ? 'edit' : 'add'}`)"
        :description="$t('servicedesk:hours.hint')"
        :save="$t('servicedesk:save')"
        :processing="form.processing"
        wide
        @submit="save"
    >
        <TextField
            v-model="form.name"
            name="name"
            required
            :maxlength="80"
            :label="$t('servicedesk:targets.name')"
            :errors="errors"
        />
        <SelectField
            v-model="form.timezone"
            name="timezone"
            :label="$t('core:settings.profile.timezone_label')"
            :errors="errors"
            :options="timezones.map((z) => ({ value: z.value, text: z.label }))"
        />
        <fieldset class="space-y-2 sm:col-span-2" data-test="week">
            <legend class="text-sm font-medium">
                {{ $t('servicedesk:hours.week') }}
            </legend>
            <div
                v-for="(_, i) in form.week"
                :key="i"
                class="grid items-start gap-x-3 gap-y-1 sm:grid-cols-[8rem_1fr]"
            >
                <span class="pt-2 text-sm">{{
                    $t(`servicedesk:day.${i + 1}`)
                }}</span>
                <SpanFields
                    v-model="form.week[i]"
                    :day="$t(`servicedesk:day.${i + 1}`)"
                    :none="$t('servicedesk:hours.closed')"
                    :error="errorOf(`week.${i}`)"
                />
            </div>
            <InputError :message="errors.week" />
        </fieldset>
        <template v-if="regions.length > 0">
            <SelectField
                v-model="form.region"
                name="region"
                :label="$t('servicedesk:hours.region')"
                :errors="errors"
                :options="
                    regions.map((r) => ({ value: r.value, text: r.label }))
                "
            />
            <label class="flex min-h-10 items-center gap-2 self-end text-sm"
                ><input
                    v-model="form.company_days"
                    type="checkbox"
                    name="company_days"
                />{{ $t('servicedesk:hours.company_days') }}</label
            >
        </template>
        <fieldset class="space-y-3 sm:col-span-2" data-test="days">
            <legend class="text-sm font-medium">
                {{ $t('servicedesk:hours.days') }}
            </legend>
            <p class="text-sm text-muted-foreground">
                {{
                    $t(
                        `servicedesk:hours.${regions.length > 0 ? 'days_hint' : 'days_only'}`,
                    )
                }}
            </p>
            <div
                v-for="(d, i) in form.days"
                :key="i"
                class="grid gap-3 border-t pt-3 sm:grid-cols-2"
            >
                <TextField
                    v-model="d.date"
                    :name="`days.${i}.date`"
                    type="date"
                    required
                    :label="$t('servicedesk:hours.date')"
                    :errors="errors"
                />
                <TextField
                    v-model="d.name"
                    :name="`days.${i}.name`"
                    required
                    :maxlength="120"
                    :label="$t('servicedesk:targets.name')"
                    :errors="errors"
                />
                <SpanFields
                    v-model="d.spans"
                    :day="d.name"
                    :none="$t('servicedesk:hours.closed')"
                    :error="errorOf(`days.${i}.spans`)"
                />
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    class="justify-self-start"
                    @click="form.days.splice(i, 1)"
                    >{{ $t('servicedesk:hours.day_remove') }}</Button
                >
            </div>
            <Button
                type="button"
                size="sm"
                variant="outline"
                data-test="add-day"
                @click="form.days.push({ date: '', name: '', spans: [] })"
                >{{ $t('servicedesk:hours.day_add') }}</Button
            >
        </fieldset>
        <div v-if="hours" class="sm:col-span-2">
            <InputError :message="errors.hours" />
            <Button
                type="button"
                variant="ghost"
                data-test="remove-hours"
                @click="remove"
                >{{ $t('servicedesk:hours.remove') }}</Button
            >
        </div>
    </FormDialog>
</template>
