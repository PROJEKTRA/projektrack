<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import UtilizationController from '@/actions/Modules/Timesheets/Http/UtilizationController';
import TimesheetController from '@/actions/Modules/Timesheets/Http/TimesheetController';
import ModuleTabs from '@/components/ModuleTabs.vue';
import { t } from '@/i18n/strings';
import RecurringBookingController from '@/actions/Modules/Timesheets/Http/RecurringBookingController';
const props = defineProps<{
    current: 'week' | 'day' | 'calendar' | 'utilization' | 'recurring';
    /** The day looked at, so the next view shows the same time. */
    date?: string;
}>();

const page = usePage();

const items = computed(() => [
    {
        key: 'week',
        text: t('timesheets:day.week'),
        href: TimesheetController.index(
            props.date ? { query: { date: props.date } } : undefined,
        ),
        test: 'week-view',
    },
    {
        key: 'day',
        text: t('timesheets:day.open'),
        href: TimesheetController.day(
            props.date ? { query: { date: props.date } } : undefined,
        ),
        test: 'day-view',
    },
    {
        key: 'calendar',
        text: t('timesheets:calendar.open'),
        href: TimesheetController.calendar(
            props.date
                ? { query: { month: props.date.slice(0, 7) } }
                : undefined,
        ),
        test: 'calendar-view',
    },
    {
        key: 'utilization',
        text: t('timesheets:utilization.title'),
        href: UtilizationController.index(),
        test: 'utilization-view',
    },
    {
        key: 'recurring',
        text: t('timesheets:recurring.title'),
        href: RecurringBookingController.index(),
        show: (page.props.auth?.permissions ?? []).includes('timesheets.book'),
    },
]);
</script>

<template>
    <ModuleTabs
        :items="items"
        :current="current"
        :label="$t('timesheets:title')"
    />
</template>
