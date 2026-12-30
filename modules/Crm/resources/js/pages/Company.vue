<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Pencil } from '@lucide/vue';
import { computed, defineAsyncComponent, ref } from 'vue';
import type { Component } from 'vue';
import CompanyController from '@/actions/Modules/Crm/Http/CompanyController';
import CompanyLogoController from '@/actions/Modules/Crm/Http/CompanyLogoController';
import HistoryController from '@/actions/Modules/Crm/Http/HistoryController';
import ProspectController from '@/actions/Modules/Crm/Http/ProspectController';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/i18n/formats';
import { t, useStrings } from '@/i18n/strings';
import { countryName } from '@/lib/countries';
import { languageName } from '@/lib/names';
import Certificates from '../components/Certificates.vue';
import type { Certificate } from '../components/Certificates.vue';
import CompanyDialog from '../components/CompanyDialog.vue';
import PhoneNumber from '../components/PhoneNumber.vue';
import VatCheck from '../components/VatCheck.vue';
import type { VatCheckData } from '../components/VatCheck.vue';
import type { AddressData, CompanyData, CompanyFormMeta } from '../types';
import ClientRounding from '@/components/ClientRounding.vue';
import LookChoice from '@/components/LookChoice.vue';
import RatesInForce from '@/components/RatesInForce.vue';

const props = defineProps<{
    company: CompanyData;
    form: CompanyFormMeta;
    logoUrl: string | null;
    /** Set for a prospect whose data is erased when nothing happens. */
    prospectEndsOn: string | null;
    /** Only for companies in the United States. */
    certificates: Certificate[] | null;
    states: Record<string, string>;
    /** The VAT number at the public register; null when there is nothing to check (S-1799). */
    vatCheck?: VatCheckData | null;
    /** The hourly rates in force for this client, for who manages them (S-1721). */
    rates?: InstanceType<typeof RatesInForce>['$props']['rates'] | null;
    /** The rounding of billed time of this client, for who may set it (S-1836). */
    rounding?: InstanceType<typeof ClientRounding>['$props']['rounding'] | null;
    /** The look of the documents of this client, for who makes invoices (S-1853). */
    look?: InstanceType<typeof LookChoice>['$props']['look'] | null;
    /** What the service desk adds (S-1893): accounts of the contacts in the portal. */
    panel?:
        (Record<string, unknown> & { archive_warning: string | null }) | null;
}>();

defineOptions({
    layout: (page: { company: CompanyData }) => ({
        breadcrumbs: [
            { title: t('crm:title'), href: CompanyController.index() },
            {
                title: page.company.name,
                href: CompanyController.show(page.company.id),
            },
        ],
    }),
});

// Part of the Business Edition, so the file may be missing.
const [loadPortal] = Object.values(
    import.meta.glob<{ default: Component }>(
        '../../../../../ee/modules/ServiceDesk/resources/js/components/PortalCard.vue',
    ),
);
const PortalCard = loadPortal ? defineAsyncComponent(loadPortal) : null;

const open = ref(false);

const logoError = ref<string | null>(null);

function pickLogo(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    if (!file) {
        return;
    }
    logoError.value = null;
    router.post(
        CompanyLogoController.store.url(props.company.id),
        { logo: file },
        {
            forceFormData: true,
            preserveScroll: true,
            onError: (errors) => {
                logoError.value = errors.logo ?? null;
            },
            onFinish: () => {
                input.value = '';
            },
        },
    );
}

function removeLogo(): void {
    router.delete(CompanyLogoController.destroy.url(props.company.id), {
        preserveScroll: true,
    });
}

function keepProspect(): void {
    router.post(
        ProspectController.keep.url(props.company.id),
        {},
        { preserveScroll: true },
    );
}

function eraseProspect(): void {
    if (window.confirm(t('crm:prospect.erase_confirm'))) {
        router.delete(ProspectController.destroy.url(props.company.id));
    }
}

const { locale } = useStrings();

function lines(address: AddressData | null): string[] {
    return address
        ? [
              address.line1,
              address.line2,
              [address.postal_code, address.city].filter(Boolean).join(' '),
              [
                  address.region,
                  address.country_code &&
                      countryName(address.country_code, locale.value),
              ]
                  .filter(Boolean)
                  .join(', '),
          ].filter((line): line is string => Boolean(line))
        : [];
}

const facts = computed(() => {
    const c = props.company;

    return [
        ['legal_name', c.legal_name],
        ['document_locale', languageName(c.document_locale, locale.value)],
        ['currency', c.currency],
        ['payment_days', String(c.payment_days)],
        ['einvoice_format', t(`crm:einvoice.${c.einvoice_format}`)],
        ['leitweg_id', c.leitweg_id],
        ['delivery_channel', t(`crm:channel.${c.delivery_channel}`)],
        ['tax_status', c.tax && t(`crm:tax.${c.tax.tax_status}`)],
        ['tax_country', c.tax && countryName(c.tax.country_code, locale.value)],
        ['vat_id', c.tax?.vat_id],
        ['tax_number', c.tax?.tax_number],
    ].filter(([, value]) => value) as [string, string][];
});
</script>

<template>
    <Head :title="company.name" />

    <div class="space-y-8 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="flex items-start gap-4">
                <div v-if="logoUrl || form.can.manage" class="grid gap-1">
                    <img
                        v-if="logoUrl"
                        :src="logoUrl"
                        :alt="$t('crm:logo.alt', { name: company.name })"
                        class="size-16 rounded-md border object-contain"
                        data-test="company-logo"
                    />
                    <template v-if="form.can.manage">
                        <label
                            class="cursor-pointer text-sm underline"
                            data-test="company-logo-upload"
                        >
                            {{
                                logoUrl
                                    ? $t('crm:logo.replace')
                                    : $t('crm:logo.add')
                            }}
                            <input
                                type="file"
                                accept="image/png,image/jpeg,image/webp"
                                class="sr-only"
                                @change="pickLogo"
                            />
                        </label>
                        <button
                            v-if="logoUrl"
                            type="button"
                            class="text-start text-sm underline"
                            data-test="company-logo-remove"
                            @click="removeLogo"
                        >
                            {{ $t('crm:logo.remove') }}
                        </button>
                        <p class="max-w-40 text-xs text-muted-foreground">
                            {{ $t('crm:logo.help') }}
                        </p>
                        <p
                            v-if="logoError"
                            class="max-w-40 text-xs text-destructive"
                            role="alert"
                        >
                            {{ logoError }}
                        </p>
                    </template>
                </div>
                <div>
                    <Heading
                        :title="company.name"
                        :about="
                            company.kind === 'supplier'
                                ? undefined
                                : company.kind === 'prospect'
                                  ? 'prospect'
                                  : 'client'
                        "
                        :description="company.number"
                    />
                    <div class="flex gap-2">
                        <Badge variant="secondary">{{
                            $t(`crm:kind.${company.kind}`)
                        }}</Badge>
                        <Badge
                            v-if="company.status === 'archived'"
                            variant="outline"
                            >{{ $t('crm:status.archived') }}</Badge
                        >
                    </div>
                    <p
                        v-if="company.account_owner_id"
                        class="mt-2 text-sm"
                        data-test="account-owner"
                    >
                        {{ $t('crm:field.account_owner') }}:
                        <bdi>{{
                            company.account_owner ?? $t('crm:owner.nobody')
                        }}</bdi>
                    </p>
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button as-child variant="secondary" data-test="history"
                    ><Link :href="HistoryController.show(company.id)">{{
                        $t('crm:history.title')
                    }}</Link></Button
                >
                <Button
                    v-if="form.can.manage"
                    data-test="edit-company"
                    @click="open = true"
                >
                    <Pencil class="size-4" />
                    {{ $t('crm:edit') }}
                </Button>
            </div>
        </div>

        <div
            v-if="prospectEndsOn"
            class="flex flex-wrap items-center gap-3 rounded-lg border p-3 text-sm"
            data-test="prospect-ends"
        >
            <p class="grow">
                {{
                    $t('crm:prospect.ends', {
                        date: formatDay(prospectEndsOn),
                    })
                }}
            </p>
            <template v-if="form.can.manage">
                <Button size="sm" variant="secondary" @click="keepProspect">{{
                    $t('crm:prospect.keep')
                }}</Button>
                <Button size="sm" variant="outline" @click="eraseProspect">{{
                    $t('crm:prospect.erase')
                }}</Button>
            </template>
        </div>

        <div class="grid gap-8 lg:grid-cols-2">
            <section>
                <h2 class="mb-2 font-medium">
                    {{ $t('crm:section.billing') }}
                </h2>
                <p v-for="line in lines(company.address)" :key="line">
                    <bdi>{{ line }}</bdi>
                </p>
                <p v-if="!company.address" class="text-muted-foreground">
                    {{ $t('crm:none') }}
                </p>
            </section>
            <section>
                <h2 class="mb-2 font-medium">
                    {{ $t('crm:section.invoicing') }}
                </h2>
                <dl class="grid grid-cols-2 gap-2 text-sm">
                    <template v-for="[key, value] in facts" :key="key">
                        <dt class="text-muted-foreground">
                            {{ $t(`crm:field.${key}`) }}
                        </dt>
                        <dd>
                            <bdi>{{ value }}</bdi>
                        </dd>
                    </template>
                </dl>
            </section>
            <section>
                <h2 class="mb-2 font-medium">
                    {{ $t('crm:section.contacts') }}
                </h2>
                <p
                    v-if="company.contacts.length === 0"
                    class="text-muted-foreground"
                >
                    {{ $t('crm:none') }}
                </p>
                <ul class="space-y-3 text-sm">
                    <li v-for="contact in company.contacts" :key="contact.id">
                        <span class="font-medium"
                            ><bdi>{{
                                [contact.first_name, contact.last_name]
                                    .filter(Boolean)
                                    .join(' ')
                            }}</bdi></span
                        >
                        <Badge
                            v-if="contact.invoice_recipient"
                            variant="outline"
                            class="ms-2"
                            >{{ $t('crm:field.invoice_recipient') }}</Badge
                        >
                        <p
                            v-if="contact.position || contact.email"
                            class="text-muted-foreground"
                        >
                            <bdi>{{
                                [contact.position, contact.email]
                                    .filter(Boolean)
                                    .join(', ')
                            }}</bdi>
                        </p>
                        <p v-if="contact.phone" class="text-muted-foreground">
                            <PhoneNumber
                                :typed="contact.phone"
                                :country="
                                    company.address?.country_code ??
                                    company.tax?.country_code
                                "
                            />
                        </p>
                    </li>
                </ul>
            </section>
            <section>
                <h2 class="mb-2 font-medium">{{ $t('crm:section.sites') }}</h2>
                <p
                    v-if="company.sites.length === 0"
                    class="text-muted-foreground"
                >
                    {{ $t('crm:none') }}
                </p>
                <ul class="space-y-3 text-sm">
                    <li v-for="site in company.sites" :key="site.id">
                        <span class="font-medium"
                            ><bdi>{{ site.name }}</bdi></span
                        >
                        <p class="text-muted-foreground">
                            <bdi>{{ lines(site.address).join(', ') }}</bdi>
                        </p>
                    </li>
                </ul>
            </section>
            <Certificates
                v-if="certificates"
                :company="company.id"
                :certificates="certificates"
                :states="states"
                :manage="form.can.tax"
            />
            <VatCheck
                v-if="vatCheck"
                :company="company.id"
                :check="vatCheck"
                :manage="form.can.tax"
            />
            <RatesInForce v-if="rates" :rates="rates" />
            <ClientRounding v-if="rounding" :rounding="rounding" />
            <LookChoice v-if="look" :look="look" />
            <PortalCard v-if="panel && PortalCard" :panel="panel" />
        </div>
    </div>

    <CompanyDialog
        v-model:open="open"
        :meta="form"
        :company="company"
        :archive-warning="panel?.archive_warning"
    />
</template>
