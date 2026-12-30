<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextareaField from '@/components/TextareaField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';

/** A request entered for a customer while they are on the phone (S-1972). */
type Named = { id: string; name: string };

const props = defineProps<{
    companies: Named[];
    kinds: Named[];
    /** The customer whose contacts are offered. */
    company: string | null;
    contacts: Named[];
    channels: string[];
    /** Local time of the person. */
    now: string;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('servicedesk:module_name'),
                href: DeskController.index(),
            },
            { title: t('servicedesk:enter.title'), href: '#' },
        ],
    }),
});

const form = useForm({
    company_id: props.company ?? '',
    contact_id: '',
    requester_name: '',
    request_type_id: '',
    subject: '',
    body: '',
    channel: props.channels[0],
    called_at: props.now,
    receipt: true,
    // Sent twice over a slow line is still one request.
    key: crypto.randomUUID(),
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const named = (list: Named[], none: string) => [
    { value: '', text: none },
    ...list.map((x) => ({ value: x.id, text: x.name })),
];

watch(
    () => form.company_id,
    (company) => {
        form.contact_id = '';
        router.reload({ only: ['contacts', 'company'], data: { company } });
    },
);
</script>

<template>
    <Head :title="$t('servicedesk:enter.title')" />

    <div class="max-w-3xl space-y-6 px-4 py-6">
        <Heading
            :title="$t('servicedesk:enter.title')"
            :description="$t('servicedesk:enter.hint')"
        />
        <form
            class="grid gap-5 sm:grid-cols-2"
            data-test="enter-form"
            @submit.prevent="form.post(DeskController.store.url())"
        >
            <SelectField
                v-model="form.company_id"
                name="company_id"
                required
                :label="$t('servicedesk:field.company')"
                :hint="$t('core:what.vs.task_request')"
                :errors="errors"
                :options="named(companies, t('servicedesk:portal.choose'))"
            />
            <SelectField
                v-model="form.contact_id"
                name="contact_id"
                :label="$t('servicedesk:enter.contact')"
                :errors="errors"
                :options="named(contacts, t('servicedesk:enter.no_contact'))"
            />
            <TextField
                v-if="form.contact_id === ''"
                v-model="form.requester_name"
                class="sm:col-span-2"
                name="requester_name"
                required
                :maxlength="150"
                :label="$t('servicedesk:enter.name')"
                :errors="errors"
            />
            <SelectField
                v-if="kinds.length > 0"
                v-model="form.request_type_id"
                class="sm:col-span-2"
                name="request_type_id"
                :label="$t('servicedesk:field.kind')"
                :errors="errors"
                :options="named(kinds, t('servicedesk:enter.no_kind'))"
            />
            <TextField
                v-model="form.subject"
                class="sm:col-span-2"
                name="subject"
                required
                :maxlength="200"
                :label="$t('servicedesk:portal.subject')"
                :errors="errors"
            />
            <TextareaField
                v-model="form.body"
                class="sm:col-span-2"
                name="body"
                :rows="6"
                :maxlength="10000"
                :label="$t('servicedesk:enter.text')"
                :errors="errors"
            />
            <SelectField
                v-model="form.channel"
                name="channel"
                :label="$t('servicedesk:enter.channel')"
                :errors="errors"
                :options="
                    channels.map((c) => ({
                        value: c,
                        text: $t(`servicedesk:enter.way.${c}`),
                    }))
                "
            />
            <TextField
                v-model="form.called_at"
                name="called_at"
                type="datetime-local"
                required
                :label="$t('servicedesk:enter.time')"
                :errors="errors"
            />
            <label
                v-if="form.contact_id !== ''"
                class="flex items-center gap-2 text-sm sm:col-span-2"
                ><input
                    v-model="form.receipt"
                    type="checkbox"
                    name="receipt"
                />{{ $t('servicedesk:enter.receipt') }}</label
            >
            <p class="text-sm text-muted-foreground sm:col-span-2">
                {{ $t('servicedesk:enter.seen') }}
            </p>
            <div class="sm:col-span-2">
                <Button
                    type="submit"
                    :disabled="form.processing"
                    data-test="enter"
                    >{{ $t('servicedesk:enter.save') }}</Button
                >
            </div>
        </form>
    </div>
</template>
