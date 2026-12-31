<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { computed } from 'vue';
import RevenueController from '@/actions/Modules/Controlling/Http/RevenueController';
import RevenueForecastController from '@/actions/Modules/Controlling/Http/RevenueForecastController';
import ModuleTabs from '@/components/ModuleTabs.vue';
import { t } from '@/i18n/strings';

defineProps<{ current: 'revenue' | 'forecast' }>();

const items = computed(() => [
    {
        key: 'revenue',
        text: t('controlling:revenue.title'),
        href: RevenueController.index(),
    },
    {
        key: 'forecast',
        test: 'forecast',
        text: t('controlling:forecast.title'),
        href: RevenueForecastController.index(),
    },
]);
</script>

<template>
    <ModuleTabs
        :items="items"
        :current="current"
        :label="$t('controlling:revenue.title')"
    />
</template>
