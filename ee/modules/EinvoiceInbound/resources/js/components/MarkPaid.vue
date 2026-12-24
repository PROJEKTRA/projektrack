<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import IncomingInvoiceController from '@/actions/Modules/EinvoiceInbound/Http/IncomingInvoiceController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';

/** Marks invoices paid that the bank here does not see, one or several at once (S-1754). */
const props = defineProps<{ ids: string[]; today: string }>();
const emit = defineEmits<{ paid: [] }>();

const open = ref(false);
const form = useForm({
    ids: [] as string[],
    paid_on: props.today,
    note: '',
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const refused = computed(
    () =>
        Object.entries(errors.value).find(([key]) =>
            key.startsWith('ids'),
        )?.[1],
);

function start(): void {
    form.clearErrors();
    open.value = true;
}

function save(): void {
    form.ids = props.ids;
    form.post(IncomingInvoiceController.markPaid.url(), {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
            form.note = '';
            emit('paid');
        },
    });
}
</script>

<template>
    <Button
        type="button"
        variant="secondary"
        class="min-h-10"
        :disabled="ids.length === 0"
        data-test="mark-paid"
        @click="start"
        >{{ $t('einvoice_inbound:pay.title') }}</Button
    >

    <FormDialog
        v-model:open="open"
        :title="$t('einvoice_inbound:pay.title')"
        :description="$t('einvoice_inbound:pay.help')"
        :save="$t('einvoice_inbound:pay.save', { count: ids.length })"
        :processing="form.processing"
        @submit="save"
    >
        <TextField
            v-model="form.paid_on"
            name="paid_on"
            type="date"
            :label="$t('einvoice_inbound:pay.day')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.note"
            name="note"
            :maxlength="120"
            :label="$t('einvoice_inbound:pay.note')"
            :errors="errors"
        />
        <InputError class="sm:col-span-2" :message="refused" />
    </FormDialog>
</template>
