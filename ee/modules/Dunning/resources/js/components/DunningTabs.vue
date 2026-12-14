<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { computed } from 'vue';
import DunningController from '@/actions/Modules/Dunning/Http/DunningController';
import ModuleTabs from '@/components/ModuleTabs.vue';
import { t } from '@/i18n/strings';

const props = defineProps<{
    current: 'notices' | 'levels';
    canManage: boolean;
}>();

const items = computed(() => [
    {
        key: 'notices',
        text: t('dunning:title'),
        href: DunningController.index.url(),
    },
    {
        key: 'levels',
        text: t('dunning:levels.title'),
        href: DunningController.levels.url(),
        show: props.canManage,
    },
]);
</script>

<template>
    <ModuleTabs
        :items="items"
        :current="current"
        :label="$t('dunning:title')"
    />
</template>
