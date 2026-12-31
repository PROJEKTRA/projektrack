<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import MailboxesController from '@/actions/Modules/ServiceDesk/Http/MailboxesController';
import MailsController from '@/actions/Modules/ServiceDesk/Http/MailsController';
import RatingReportController from '@/actions/Modules/ServiceDesk/Http/RatingReportController';
import SettingsController from '@/actions/Modules/ServiceDesk/Http/SettingsController';
import TargetReportController from '@/actions/Modules/ServiceDesk/Http/TargetReportController';
import TargetsController from '@/actions/Modules/ServiceDesk/Http/TargetsController';
import ModuleTabs from '@/components/ModuleTabs.vue';
import { t } from '@/i18n/strings';

const props = defineProps<{
    current:
        | 'requests'
        | 'mails'
        | 'report'
        | 'satisfaction'
        | 'kinds'
        | 'targets'
        | 'mailboxes'
        | 'settings';
    requests: boolean;
    kinds: boolean;
    targets: boolean;
    settings: boolean;
}>();

// Mails and mailboxes: each page of the module shows them alike.
const page = usePage();
const may = (right: string): boolean =>
    page.props.auth.permissions.includes(right);

const items = computed(() => [
    {
        key: 'requests',
        text: t('servicedesk:requests'),
        href: DeskController.index.url(),
        show: props.requests,
    },
    {
        key: 'mails',
        text: t('servicedesk:mail.title'),
        href: MailsController.index.url(),
        show: may('servicedesk.agent'),
    },
    {
        key: 'report',
        text: t('servicedesk:report.title'),
        href: TargetReportController.index.url(),
        show: may('servicedesk.reports.view'),
    },
    {
        key: 'satisfaction',
        text: t('servicedesk:satisfaction.title'),
        href: RatingReportController.index.url(),
        show: may('servicedesk.reports.view'),
    },
    {
        key: 'kinds',
        text: t('servicedesk:kinds.title'),
        href: SettingsController.types.url(),
        show: props.kinds,
    },
    {
        key: 'targets',
        text: t('servicedesk:targets.title'),
        href: TargetsController.index.url(),
        show: props.targets,
    },
    {
        key: 'mailboxes',
        text: t('servicedesk:mailbox.title'),
        href: MailboxesController.index.url(),
        show: may('servicedesk.mailboxes.manage'),
    },
    {
        key: 'settings',
        text: t('servicedesk:settings.title'),
        href: SettingsController.edit.url(),
        show: props.settings,
    },
]);
</script>

<template>
    <ModuleTabs
        :items="items"
        :current="current"
        :label="$t('servicedesk:module_name')"
    />
</template>
