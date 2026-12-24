<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import BankController from '@/actions/Modules/Bank/Http/BankController';
import CashController from '@/actions/Modules/Bank/Http/CashController';
import ModuleTabs from '@/components/ModuleTabs.vue';

defineProps<{ current: 'accounts' | 'cash' }>();
</script>

<template>
    <ModuleTabs
        :items="[
            {
                key: 'accounts',
                text: $t('bank:cash.tab_accounts'),
                href: BankController.index(),
            },
            {
                key: 'cash',
                text: $t('bank:cash.title'),
                href: CashController.index(),
            },
        ]"
        :current="current"
        :label="$t('bank:cash.tabs')"
    />
</template>
