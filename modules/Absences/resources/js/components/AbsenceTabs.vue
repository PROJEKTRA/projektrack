<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed } from 'vue';
import AbsenceController from '@/actions/Modules/Absences/Http/AbsenceController';
import AllowanceController from '@/actions/Modules/Absences/Http/AllowanceController';
import OvertimeController from '@/actions/Modules/Absences/Http/OvertimeController';
import WorkingTimeController from '@/actions/Modules/Absences/Http/WorkingTimeController';
import ModuleTabs from '@/components/ModuleTabs.vue';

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

// Pages the user may open; the server checks every one again. The page
// shown always has its tab, so there is a current one to mark.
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
    ].filter((item) => item.show || item.key === props.current),
);
</script>

<template>
    <ModuleTabs
        :items="
            items.map((item) => ({
                ...item,
                text: $t(`absences:tab.${item.key}`),
                show: true,
            }))
        "
        :current="current"
        :label="$t('absences:tab.label')"
    />
</template>
