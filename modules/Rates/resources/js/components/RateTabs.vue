<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import RateController from '@/actions/Modules/Rates/Http/RateController';
import SurchargeController from '@/actions/Modules/Rates/Http/SurchargeController';
import ModuleTabs from '@/components/ModuleTabs.vue';
import { t } from '@/i18n/strings';

defineProps<{ current: 'rates' | 'surcharges' | 'margin' }>();

const page = usePage();
const items = computed(() => {
    const has = (permission: string) =>
        (page.props.auth?.permissions ?? []).includes(permission);

    return [
        {
            key: 'rates',
            text: t('rates:title'),
            href: RateController.index(),
            show: has('rates.manage'),
        },
        {
            key: 'surcharges',
            text: t('rates:surcharge.title'),
            href: SurchargeController.index(),
            show: has('rates.manage'),
        },
        {
            key: 'margin',
            text: t('rates:margin.title'),
            href: RateController.margin(),
            show: has('rates.view_cost'),
        },
    ];
});
</script>

<template>
    <ModuleTabs :items="items" :current="current" :label="$t('rates:title')" />
</template>
