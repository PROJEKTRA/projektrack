<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import StartController from '@/actions/App/Http/Controllers/Settings/StartController';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';

defineOptions({
    layout: () => ({
        title: t('core:start.title'),
        description: t('core:start.description'),
        branded: true,
    }),
});

const props = defineProps<{
    personName: string;
    locales: { value: string; label: string }[];
    timezones: { value: string; label: string }[];
    tenantTimezone: string;
}>();

// What the browser says is suggested; without a match the values of the company count.
const language = navigator.languages
    .map((tag) => tag.split('-')[0])
    .find((code) => props.locales.some((l) => l.value === code));
const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;

const form = useForm({
    name: props.personName,
    locale: language ?? '',
    timezone:
        zone !== props.tenantTimezone &&
        props.timezones.some((z) => z.value === zone)
            ? zone
            : '',
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const localeOptions = computed(() => [
    { value: '', text: t('core:settings.profile.locale_default') },
    ...props.locales.map((l) => ({ value: l.value, text: l.label })),
]);
const zoneOptions = computed(() => [
    {
        value: '',
        text: t('core:settings.profile.timezone_default', {
            timezone: props.tenantTimezone,
        }),
    },
    ...props.timezones.map((z) => ({ value: z.value, text: z.label })),
]);
</script>

<template>
    <Head :title="$t('core:start.title')" />

    <form
        class="grid gap-6"
        @submit.prevent="form.patch(StartController.update.url())"
    >
        <TextField
            v-model="form.name"
            name="name"
            autocomplete="name"
            :label="$t('core:settings.profile.name_label')"
            :errors="errors"
            required
        />
        <SelectField
            v-model="form.locale"
            name="locale"
            :label="$t('core:settings.profile.locale_label')"
            :errors="errors"
            :options="localeOptions"
        />
        <SelectField
            v-model="form.timezone"
            name="timezone"
            :label="$t('core:settings.profile.timezone_label')"
            :errors="errors"
            :options="zoneOptions"
        />
        <div class="grid gap-2">
            <Button
                type="submit"
                :disabled="form.processing"
                data-test="start-save"
                >{{ $t('core:start.save') }}</Button
            >
            <Button
                type="button"
                variant="ghost"
                :disabled="form.processing"
                data-test="start-skip"
                @click="form.post(StartController.skip.url())"
                >{{ $t('core:start.skip') }}</Button
            >
        </div>
    </form>
</template>
