<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import RateController from '@/actions/Modules/Rates/Http/RateController';
import SurchargeController from '@/actions/Modules/Rates/Http/SurchargeController';
import WorkRoleController from '@/actions/Modules/Rates/Http/WorkRoleController';
import ModuleTabs from '@/components/ModuleTabs.vue';
import { t } from '@/i18n/strings';

defineProps<{ current: 'rates' | 'roles' | 'surcharges' | 'margin' }>();

const page = usePage();
const items = computed(() => {
    // Every rates page also asks for rates.view_sales (see the routes).
    const has = (permission: string) =>
        ['rates.view_sales', permission].every((needed) =>
            (page.props.auth?.permissions ?? []).includes(needed),
        );

    return [
        {
            key: 'rates',
            text: t('rates:title'),
            href: RateController.index(),
            show: has('rates.manage'),
        },
        {
            key: 'roles',
            text: t('rates:roles.title'),
            href: WorkRoleController.index(),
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
