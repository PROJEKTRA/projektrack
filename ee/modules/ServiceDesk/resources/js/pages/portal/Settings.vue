<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import PortalController from '@/actions/Modules/ServiceDesk/Http/PortalController';
import SelectField from '@/components/SelectField.vue';
import { Button } from '@/components/ui/button';

/** The language of the person, and which mails they get (S-1974, S-1975). */
const props = defineProps<{
    locale: string | null;
    locales: { value: string; label: string }[];
    kinds: string[];
    mails: string[];
}>();

const form = useForm({
    locale: props.locale ?? props.locales[0]?.value ?? '',
    mails: [...props.mails],
});
</script>

<template>
    <Head :title="$t('servicedesk:portal.nav.settings')" />

    <h1 class="text-xl font-semibold">
        {{ $t('servicedesk:portal.nav.settings') }}
    </h1>
    <form
        class="max-w-md space-y-6"
        @submit.prevent="form.put(PortalController.saveSettings.url())"
    >
        <SelectField
            v-model="form.locale"
            name="locale"
            :label="$t('servicedesk:portal.language')"
            :errors="form.errors"
            :options="locales.map((l) => ({ value: l.value, text: l.label }))"
        />
        <fieldset class="space-y-2">
            <legend class="text-sm font-medium">
                {{ $t('servicedesk:portal.mails') }}
            </legend>
            <label
                v-for="k in kinds"
                :key="k"
                class="flex items-center gap-2 text-sm"
                ><input v-model="form.mails" type="checkbox" :value="k" />{{
                    $t(`servicedesk:portal.mail_kind.${k}`)
                }}</label
            >
        </fieldset>
        <Button type="submit" :disabled="form.processing">{{
            $t('servicedesk:portal.save')
        }}</Button>
    </form>
</template>
