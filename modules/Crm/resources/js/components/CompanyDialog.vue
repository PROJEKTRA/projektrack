<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Plus, Trash2 } from '@lucide/vue';
import { computed, watch } from 'vue';
import CompanyController from '@/actions/Modules/Crm/Http/CompanyController';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { t, useStrings } from '@/i18n/strings';
import { languageName } from '@/lib/names';
import AddressFields from './AddressFields.vue';
import TaxCase from './TaxCase.vue';
import CountryField from '@/components/CountryField.vue';
import CurrencyField from '@/components/CurrencyField.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import type {
    AddressData,
    CompanyData,
    CompanyFormMeta,
    ContactData,
    SiteData,
} from '../types';

const props = defineProps<{
    meta: CompanyFormMeta;
    company?: CompanyData;
    /** What else archiving the customer does; asked before it is saved. */
    archiveWarning?: string | null;
}>();
const { locale } = useStrings();
const open = defineModel<boolean>('open', { required: true });

type SiteForm = SiteData & { address: AddressData };

function emptyAddress(): AddressData {
    return {
        line1: '',
        line2: null,
        postal_code: null,
        city: '',
        region: null,
        country_code: props.meta.defaults.country,
    };
}

function emptyContact(): ContactData {
    return {
        first_name: null,
        last_name: '',
        email: null,
        phone: null,
        position: null,
        invoice_recipient: true,
    };
}

function values() {
    const c = props.company;

    return {
        name: c?.name ?? '',
        legal_name: c?.legal_name ?? null,
        kind: c?.kind ?? 'customer',
        status: c?.status ?? 'active',
        document_locale: c?.document_locale ?? props.meta.defaults.locale,
        currency: c?.currency ?? props.meta.defaults.currency,
        payment_days: c?.payment_days ?? props.meta.defaults.payment_days,
        einvoice_format: c?.einvoice_format ?? 'pdf',
        delivery_channel: c?.delivery_channel ?? 'email',
        leitweg_id: c?.leitweg_id ?? null,
        account_owner_id: c?.account_owner_id ?? '',
        tax: {
            ...(c?.tax ?? {
                tax_status: 'domestic',
                country_code: props.meta.defaults.country,
                vat_id: null,
                tax_number: null,
            }),
            valid_from: null as string | null,
        },
        address: { ...(c?.address ?? emptyAddress()) },
        contacts: (c?.contacts ?? (c ? [] : [emptyContact()])).map(
            (contact) => ({ ...contact }),
        ),
        sites: (c?.sites ?? []).map((site): SiteForm => ({
            ...site,
            address: { ...(site.address ?? emptyAddress()) },
        })),
    };
}

const form = useForm(values());

watch(open, (shown) => {
    if (shown) {
        form.defaults(values());
        form.reset();
        form.clearErrors();
    }
});

const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function options(prefix: string, list: string[]) {
    return list.map((value) => ({ value, text: t(`crm:${prefix}.${value}`) }));
}

function submit(): void {
    if (
        props.archiveWarning &&
        form.status === 'archived' &&
        props.company?.status !== 'archived' &&
        !window.confirm(props.archiveWarning)
    ) {
        return;
    }
    const request = form.transform(({ tax, contacts, ...rest }) => ({
        ...rest,
        account_owner_id: rest.account_owner_id || null,
        // Parts the user may not change are not sent at all.
        ...(props.meta.can.tax ? { tax } : {}),
        ...(props.meta.can.contacts
            ? // The optional first contact of a new customer may stay empty.
              {
                  contacts: contacts.filter(
                      (c) =>
                          props.company ||
                          c.last_name ||
                          c.first_name ||
                          c.email,
                  ),
              }
            : {}),
    }));
    const then = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };

    if (props.company) {
        request.put(CompanyController.update.url(props.company.id), then);
    } else {
        request.post(CompanyController.store.url(), then);
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="flex max-h-[90dvh] flex-col gap-0 overflow-hidden p-0 sm:max-w-3xl"
        >
            <form class="flex min-h-0 flex-col" @submit.prevent="submit">
                <DialogHeader class="border-b py-4 ps-6 pe-12">
                    <DialogTitle>{{
                        $t(company ? 'crm:edit_title' : 'crm:new')
                    }}</DialogTitle>
                    <DialogDescription>{{
                        $t('crm:dialog_description')
                    }}</DialogDescription>
                </DialogHeader>

                <div class="min-h-0 space-y-8 overflow-y-auto px-6 py-5">
                    <fieldset class="space-y-4">
                        <legend class="mb-2 font-medium">
                            {{ $t('crm:section.company') }}
                        </legend>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <TextField
                                v-model="form.name"
                                name="name"
                                :label="$t('crm:field.name')"
                                :errors="errors"
                                required
                            />
                            <TextField
                                v-model="form.legal_name"
                                name="legal_name"
                                :label="$t('crm:field.legal_name')"
                                :errors="errors"
                            />
                            <SelectField
                                v-model="form.kind"
                                name="kind"
                                :label="$t('crm:field.kind')"
                                :errors="errors"
                                :options="options('kind', meta.kinds)"
                            />
                            <SelectField
                                v-if="company"
                                v-model="form.status"
                                name="status"
                                :label="$t('crm:field.status')"
                                :errors="errors"
                                :options="
                                    options('status', ['active', 'archived'])
                                "
                            />
                            <SelectField
                                v-model="form.account_owner_id"
                                name="account_owner_id"
                                :label="$t('crm:field.account_owner')"
                                :hint="$t('crm:hint.account_owner')"
                                :errors="errors"
                                :options="[
                                    {
                                        // Who has left stays noted until somebody else is chosen.
                                        value:
                                            (!company?.account_owner &&
                                                company?.account_owner_id) ||
                                            '',
                                        text: $t('crm:owner.nobody'),
                                    },
                                    ...meta.people.map((p) => ({
                                        value: p.id,
                                        text: p.name,
                                    })),
                                ]"
                            />
                        </div>
                    </fieldset>

                    <fieldset class="space-y-4">
                        <legend class="mb-2 font-medium">
                            {{ $t('crm:section.billing') }}
                        </legend>
                        <AddressFields
                            v-model="form.address"
                            prefix="address"
                            :errors="errors"
                        />
                    </fieldset>

                    <fieldset v-if="meta.can.tax" class="space-y-4">
                        <legend class="mb-2 font-medium">
                            {{ $t('crm:section.tax') }}
                        </legend>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <SelectField
                                v-model="form.tax.tax_status"
                                name="tax.tax_status"
                                :label="$t('crm:field.tax_status')"
                                :hint="$t('crm:hint.tax_status')"
                                :errors="errors"
                                :options="options('tax', meta.taxStatuses)"
                            />
                            <CountryField
                                v-model="form.tax.country_code"
                                name="tax.country_code"
                                :label="$t('crm:field.tax_country')"
                                :errors="errors"
                            />
                            <TextField
                                v-model="form.tax.vat_id"
                                name="tax.vat_id"
                                :label="$t('crm:field.vat_id')"
                                :hint="$t('crm:hint.vat_id')"
                                :errors="errors"
                            />
                            <TextField
                                v-model="form.tax.tax_number"
                                name="tax.tax_number"
                                :label="$t('crm:field.tax_number')"
                                :hint="$t('crm:hint.tax_number')"
                                :errors="errors"
                            />
                            <TextField
                                v-if="company"
                                v-model="form.tax.valid_from"
                                name="tax.valid_from"
                                type="date"
                                :label="$t('crm:field.tax_valid_from')"
                                :errors="errors"
                            />
                        </div>
                        <TaxCase
                            :tax="form.tax"
                            :address="form.address"
                            :company-id="company?.id"
                            @status="form.tax.tax_status = $event"
                            @country="form.tax.country_code = $event"
                        />
                    </fieldset>

                    <fieldset class="space-y-4">
                        <legend class="mb-2 font-medium">
                            {{ $t('crm:section.invoicing') }}
                        </legend>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <SelectField
                                v-model="form.document_locale"
                                name="document_locale"
                                :label="$t('crm:field.document_locale')"
                                :errors="errors"
                                :options="
                                    meta.locales.map((l) => ({
                                        value: l.code,
                                        text: languageName(l.code, locale),
                                    }))
                                "
                            />
                            <CurrencyField
                                v-model="form.currency"
                                name="currency"
                                :label="$t('crm:field.currency')"
                                :errors="errors"
                            />
                            <TextField
                                v-model="form.payment_days"
                                name="payment_days"
                                :label="$t('crm:field.payment_days')"
                                :errors="errors"
                                type="number"
                                required
                            />
                            <SelectField
                                v-model="form.einvoice_format"
                                name="einvoice_format"
                                :label="$t('crm:field.einvoice_format')"
                                :hint="$t('crm:hint.einvoice_format')"
                                :errors="errors"
                                :options="
                                    options('einvoice', meta.einvoiceFormats)
                                "
                            />
                            <TextField
                                v-if="
                                    form.tax.tax_status === 'public_sector' ||
                                    form.einvoice_format.startsWith('xrechnung')
                                "
                                v-model="form.leitweg_id"
                                name="leitweg_id"
                                :label="$t('crm:field.leitweg_id')"
                                :hint="$t('crm:hint.leitweg_id')"
                                :errors="errors"
                            />
                            <SelectField
                                v-if="meta.can.tax"
                                v-model="form.delivery_channel"
                                name="delivery_channel"
                                :label="$t('crm:field.delivery_channel')"
                                :hint="$t('crm:hint.delivery_channel')"
                                :errors="errors"
                                :options="options('channel', meta.channels)"
                            />
                        </div>
                    </fieldset>

                    <fieldset v-if="meta.can.contacts" class="space-y-4">
                        <legend class="mb-2 font-medium">
                            {{ $t('crm:section.contacts') }}
                        </legend>
                        <div
                            v-for="(contact, i) in form.contacts"
                            :key="contact.id ?? i"
                            class="space-y-4 rounded-lg border p-4"
                        >
                            <div class="grid gap-4 sm:grid-cols-2">
                                <TextField
                                    v-model="contact.first_name"
                                    :name="`contacts.${i}.first_name`"
                                    :label="$t('crm:field.first_name')"
                                    :errors="errors"
                                />
                                <TextField
                                    v-model="contact.last_name"
                                    :name="`contacts.${i}.last_name`"
                                    :label="$t('crm:field.last_name')"
                                    :errors="errors"
                                />
                                <TextField
                                    v-model="contact.email"
                                    :name="`contacts.${i}.email`"
                                    :label="$t('crm:field.email')"
                                    :errors="errors"
                                    type="email"
                                />
                                <TextField
                                    v-model="contact.phone"
                                    :name="`contacts.${i}.phone`"
                                    :label="$t('crm:field.phone')"
                                    :errors="errors"
                                />
                                <TextField
                                    v-model="contact.position"
                                    :name="`contacts.${i}.position`"
                                    :label="$t('crm:field.position')"
                                    :errors="errors"
                                />
                            </div>
                            <div
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <label class="flex items-center gap-2 text-sm">
                                    <input
                                        v-model="contact.invoice_recipient"
                                        type="checkbox"
                                    />
                                    {{ $t('crm:field.invoice_recipient') }}
                                </label>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    @click="form.contacts.splice(i, 1)"
                                >
                                    <Trash2 class="size-4" />
                                    {{ $t('crm:remove') }}
                                </Button>
                            </div>
                        </div>
                        <Button
                            type="button"
                            variant="secondary"
                            size="sm"
                            @click="form.contacts.push(emptyContact())"
                        >
                            <Plus class="size-4" />
                            {{ $t('crm:add_contact') }}
                        </Button>
                    </fieldset>

                    <fieldset class="space-y-4">
                        <legend class="mb-2 font-medium">
                            {{ $t('crm:section.sites') }}
                        </legend>
                        <div
                            v-for="(site, i) in form.sites"
                            :key="site.id ?? i"
                            class="space-y-4 rounded-lg border p-4"
                        >
                            <TextField
                                v-model="site.name"
                                :name="`sites.${i}.name`"
                                :label="$t('crm:field.site_name')"
                                :errors="errors"
                                required
                            />
                            <AddressFields
                                v-model="site.address"
                                :prefix="`sites.${i}.address`"
                                :errors="errors"
                            />
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                @click="form.sites.splice(i, 1)"
                            >
                                <Trash2 class="size-4" />
                                {{ $t('crm:remove') }}
                            </Button>
                        </div>
                        <Button
                            type="button"
                            variant="secondary"
                            size="sm"
                            @click="
                                form.sites.push({
                                    name: '',
                                    address: emptyAddress(),
                                })
                            "
                        >
                            <Plus class="size-4" />
                            {{ $t('crm:add_site') }}
                        </Button>
                    </fieldset>
                </div>

                <DialogFooter class="gap-2 border-t px-6 py-4">
                    <DialogClose as-child>
                        <Button type="button" variant="secondary">{{
                            $t('core:common.cancel')
                        }}</Button>
                    </DialogClose>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-test="save-company"
                        >{{ $t('crm:save') }}</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
