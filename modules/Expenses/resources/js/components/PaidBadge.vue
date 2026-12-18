<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Banknote, Clock } from '@lucide/vue';
import { Badge } from '@/components/ui/badge';
import { formatDay } from '@/i18n/formats';

/** Whether an approved expense was paid back to the person: icon and text, never colour alone. */
defineProps<{
    /** The day it was paid back; empty while it is open. */
    on: string | null;
    /** The reference of the payment, if the payer wrote one. */
    reference?: string | null;
}>();
</script>

<template>
    <Badge
        v-if="on"
        variant="outline"
        class="text-success"
        data-test="paid-back"
    >
        <Banknote class="size-3" aria-hidden="true" />
        {{ $t('expenses:payment.paid') }}
        <bdi>{{ formatDay(on) }}</bdi>
        <bdi
            v-if="reference"
            class="max-w-48 truncate text-muted-foreground"
            :title="reference"
            data-test="paid-reference"
            >{{ reference }}</bdi
        >
    </Badge>
    <Badge
        v-else
        variant="outline"
        class="text-muted-foreground"
        data-test="payment-open"
    >
        <Clock class="size-3" aria-hidden="true" />
        {{ $t('expenses:payment.open') }}
    </Badge>
</template>
