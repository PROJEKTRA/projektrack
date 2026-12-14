<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { computed } from 'vue';
import IncomingInvoiceController from '@/actions/Modules/EinvoiceInbound/Http/IncomingInvoiceController';
import MailboxController from '@/actions/Modules/EinvoiceInbound/Http/MailboxController';
import ModuleTabs from '@/components/ModuleTabs.vue';
import { t } from '@/i18n/strings';

const props = defineProps<{
    current: 'invoices' | 'mailbox';
    canManage: boolean;
}>();

const items = computed(() => [
    {
        key: 'invoices',
        text: t('einvoice_inbound:title'),
        href: IncomingInvoiceController.index.url(),
    },
    {
        key: 'mailbox',
        text: t('einvoice_inbound:mailbox.title'),
        href: MailboxController.show.url(),
        show: props.canManage,
    },
]);
</script>

<template>
    <ModuleTabs
        :items="items"
        :current="current"
        :label="$t('einvoice_inbound:title')"
    />
</template>
