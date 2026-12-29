<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { formatDateTime } from '@/i18n/formats';
import { formatHours } from '@/lib/hours';
import type { NextClock } from '../types';

/** How far a clock is, in words: missed, standing still, or the time left (S-1900). */
defineProps<{ clock: NextClock }>();
</script>

<template>
    <span
        v-if="clock.missed_at"
        class="font-medium text-destructive"
        data-test="missed"
        >{{
            $t('servicedesk:clock.missed', {
                at: formatDateTime(clock.missed_at),
            })
        }}</span
    >
    <span v-else-if="clock.state === 'paused'">{{
        $t('servicedesk:clock.paused')
    }}</span>
    <template v-else-if="clock.left_minutes !== null && clock.due_at">
        <span class="font-medium tabular-nums">{{
            $t('servicedesk:clock.left', {
                time: formatHours(clock.left_minutes),
            })
        }}</span>
        <span class="block text-muted-foreground">{{
            $t('servicedesk:clock.due', { at: formatDateTime(clock.due_at) })
        }}</span>
    </template>
</template>
