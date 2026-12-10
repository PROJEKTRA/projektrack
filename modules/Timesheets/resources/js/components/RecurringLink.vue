<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import RecurringBookingController from '@/actions/Modules/Timesheets/Http/RecurringBookingController';
import { Button } from '@/components/ui/button';

/** Link to the recurring bookings with the number of days that wait for an answer. */
defineProps<{ proposals: number }>();
</script>

<template>
    <Button as-child :variant="proposals > 0 ? 'secondary' : 'ghost'"
        ><Link
            :href="RecurringBookingController.index()"
            data-test="recurring"
            >{{
                proposals > 0
                    ? $t('timesheets:recurring.waiting', { count: proposals })
                    : $t('timesheets:recurring.title')
            }}</Link
        ></Button
    >
</template>
