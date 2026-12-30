<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { ref, watch } from 'vue';
import IdeaController from '@/actions/Modules/Product/Http/IdeaController';
import SelectField from '@/components/SelectField.vue';
import { t } from '@/i18n/strings';
import { requestJson } from '@/lib/requestJson';
import type { Errors, Named } from '../types';

/** A customer, and who of them asked. */
const props = defineProps<{
    productId: string;
    customers: Named[];
    errors: Errors;
}>();
const company = defineModel<string>('company', { required: true });
const contact = defineModel<string>('contact', { required: true });
const contacts = ref<Named[]>([]);

watch(
    company,
    async (id) => {
        contact.value = '';
        contacts.value = [];

        if (id) {
            const answer = await requestJson<{ contacts: Named[] }>(
                'GET',
                IdeaController.contacts.url(props.productId, {
                    query: { company_id: id },
                }),
            );

            if (answer.ok && company.value === id) {
                contacts.value = answer.data.contacts;
            }
        }
    },
    { immediate: true },
);
</script>

<template>
    <SelectField
        v-model="company"
        name="company_id"
        :label="$t('product:field.company_id')"
        :errors="errors"
        :options="[
            { value: '', text: t('product:nobody') },
            ...customers.map((c) => ({ value: c.id, text: c.name })),
        ]"
    />
    <SelectField
        v-if="contacts.length"
        v-model="contact"
        name="contact_id"
        :label="$t('product:field.contact_id')"
        :errors="errors"
        :options="[
            { value: '', text: t('product:nobody') },
            ...contacts.map((c) => ({ value: c.id, text: c.name })),
        ]"
    />
</template>
