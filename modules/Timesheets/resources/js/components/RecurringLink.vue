<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import RecurringBookingController from '@/actions/Modules/Timesheets/Http/RecurringBookingController';
import { Button } from '@/components/ui/button';

/** Days of recurring bookings that wait for an answer; the tab leads there otherwise. */
defineProps<{ proposals: number }>();
</script>

<template>
    <Button v-if="proposals > 0" as-child variant="secondary"
        ><Link
            :href="RecurringBookingController.index()"
            data-test="recurring"
            >{{
                $t('timesheets:recurring.waiting', { count: proposals })
            }}</Link
        ></Button
    >
</template>
