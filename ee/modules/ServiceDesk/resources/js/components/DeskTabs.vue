<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { computed } from 'vue';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import SettingsController from '@/actions/Modules/ServiceDesk/Http/SettingsController';
import TargetsController from '@/actions/Modules/ServiceDesk/Http/TargetsController';
import ModuleTabs from '@/components/ModuleTabs.vue';
import { t } from '@/i18n/strings';

const props = defineProps<{
    current: 'requests' | 'kinds' | 'targets' | 'settings';
    requests: boolean;
    kinds: boolean;
    targets: boolean;
    settings: boolean;
}>();

const items = computed(() => [
    {
        key: 'requests',
        text: t('servicedesk:requests'),
        href: DeskController.index.url(),
        show: props.requests,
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
