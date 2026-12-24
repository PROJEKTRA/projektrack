<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import IncomingInvoiceController from '@/actions/Modules/EinvoiceInbound/Http/IncomingInvoiceController';
import CurrencyField from '@/components/CurrencyField.vue';
import FileDrop from '@/components/FileDrop.vue';
import FormDialog from '@/components/FormDialog.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t, useStrings } from '@/i18n/strings';
import { countryChoices } from '@/lib/countries';
import { parseMinor } from '@/lib/money';

/** An invoice on paper or in a plain PDF, typed in by a person (S-1748). */
const props = defineProps<{ currency: string }>();

const AMOUNTS = ['net_minor', 'tax_minor', 'gross_minor'] as const;

const open = ref(false);
const form = useForm({
    supplier: '',
    number: '',
    country: '',
    issue_date: '',
    due_date: '',
    currency: props.currency,
    net_minor: '',
    tax_minor: '',
    gross_minor: '',
    file: null as File | null,
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const { locale } = useStrings();
const countries = computed(() => [
    { value: '', text: t('einvoice_inbound:manual.country_auto') },
    ...countryChoices(locale.value).map(({ code, name }) => ({
        value: code,
        text: name,
    })),
]);

// The warning was about this supplier and number: for others the server is asked again.
watch(
    () => [form.supplier, form.number],
    () => form.clearErrors('twin' as never),
);

function save(): void {
    const confirmed = errors.value.twin !== undefined;
    const minor = AMOUNTS.map((name) => parseMinor(form[name], form.currency));
    form.clearErrors();

    // Text that cannot be read stays as an error and is never sent.
    if (minor.includes(null)) {
        AMOUNTS.filter((_, i) => minor[i] === null).forEach((name) =>
            form.setError(name, t('einvoice_inbound:manual.unreadable')),
        );

        return;
    }

    form.transform((data) => ({
        ...data,
        ...Object.fromEntries(AMOUNTS.map((name, i) => [name, minor[i]])),
        confirmed,
    })).post(IncomingInvoiceController.enter.url(), { preserveScroll: true });
}
</script>

<template>
    <Button
        type="button"
        variant="secondary"
        class="min-h-10"
        data-test="manual-open"
        @click="open = true"
        >{{ $t('einvoice_inbound:manual.open') }}</Button
    >

    <FormDialog
        v-model:open="open"
        :title="$t('einvoice_inbound:manual.title')"
        :description="$t('einvoice_inbound:manual.help')"
        :save="
            errors.twin
                ? $t('einvoice_inbound:manual.save_anyway')
                : $t('einvoice_inbound:manual.save')
        "
        :processing="form.processing"
        @submit="save"
    >
        <TextField
            v-model="form.supplier"
            name="supplier"
            :maxlength="191"
            :label="$t('einvoice_inbound:field.supplier')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.number"
            name="number"
            :maxlength="100"
            :label="$t('einvoice_inbound:field.number')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.issue_date"
            name="issue_date"
            type="date"
            :label="$t('einvoice_inbound:field.issue_date')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.due_date"
            name="due_date"
            type="date"
            :label="$t('einvoice_inbound:field.due_date')"
            :errors="errors"
        />
        <CurrencyField
            v-model="form.currency"
            name="currency"
            :label="$t('einvoice_inbound:field.currency')"
            :errors="errors"
        />
        <TextField
            v-model="form.net_minor"
            name="net_minor"
            inputmode="decimal"
            :label="$t('einvoice_inbound:field.net')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.tax_minor"
            name="tax_minor"
            inputmode="decimal"
            :label="$t('einvoice_inbound:field.tax')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.gross_minor"
            name="gross_minor"
            inputmode="decimal"
            :label="$t('einvoice_inbound:field.gross')"
            :errors="errors"
            required
        />
        <div class="grid gap-1.5 sm:col-span-2">
            <SelectField
                v-model="form.country"
                name="country"
                :label="$t('einvoice_inbound:manual.country')"
                :errors="errors"
                :options="countries"
            />
            <p class="text-sm text-muted-foreground">
                {{ $t('einvoice_inbound:manual.country_help') }}
            </p>
        </div>
        <FileDrop
            v-model="form.file"
            class="sm:col-span-2"
            name="file"
            accept=".pdf,.png,.jpg,.jpeg,.webp"
            :label="$t('einvoice_inbound:manual.file')"
            :help="$t('einvoice_inbound:manual.file_help')"
            :error="errors.file"
        />
        <p
            v-if="errors.twin"
            role="alert"
            class="text-sm font-medium text-danger sm:col-span-2"
            data-test="manual-twin"
        >
            {{ errors.twin }}
        </p>
    </FormDialog>
</template>
