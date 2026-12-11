<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import AbsenceController from '@/actions/Modules/Absences/Http/AbsenceController';
import AllowanceController from '@/actions/Modules/Absences/Http/AllowanceController';
import OvertimeController from '@/actions/Modules/Absences/Http/OvertimeController';
import WorkingTimeController from '@/actions/Modules/Absences/Http/WorkingTimeController';
import { Button } from '@/components/ui/button';

const props = defineProps<{
    tabs: {
        request: boolean;
        approve: boolean;
        manage: boolean;
        time?: boolean;
        overtime?: boolean;
    };
    current: 'own' | 'team' | 'time' | 'approvals' | 'manage' | 'overtime';
}>();

// Pages the user may open; the server checks every one again.
const items = computed(() =>
    [
        {
            key: 'own',
            show: props.tabs.request,
            href: AbsenceController.index(),
        },
        {
            key: 'team',
            show: props.tabs.request,
            href: AbsenceController.team(),
        },
        {
            key: 'time',
            show: props.tabs.time,
            href: WorkingTimeController.index(),
        },
        {
            key: 'approvals',
            show: props.tabs.approve,
            href: AbsenceController.approvals(),
        },
        {
            key: 'manage',
            show: props.tabs.manage,
            href: AllowanceController.index(),
        },
        {
            key: 'overtime',
            show: props.tabs.overtime ?? false,
            href: OvertimeController.index(),
        },
    ].filter((item) => item.show),
);
</script>

<template>
    <nav class="flex flex-wrap gap-2" :aria-label="$t('absences:tab.label')">
        <Button
            v-for="item in items"
            :key="item.key"
            as-child
            size="sm"
            :variant="item.key === current ? 'secondary' : 'ghost'"
            ><Link
                :href="item.href"
                :aria-current="item.key === current ? 'page' : undefined"
                :data-test="`tab-${item.key}`"
                >{{ $t(`absences:tab.${item.key}`) }}</Link
            ></Button
        >
    </nav>
</template>
