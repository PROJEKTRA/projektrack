<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { formatMonth } from '@/i18n/formats';

defineProps<{
    month: string;
    previous: string;
    next: string;
    /** The address of a month. */
    to: (month: string) => string;
}>();
</script>

<template>
    <div class="flex items-center gap-2">
        <Button as-child size="icon" variant="ghost"
            ><Link :href="to(previous)" :aria-label="$t('expenses:previous')"
                ><ChevronLeft class="size-4 rtl:rotate-180" /></Link
        ></Button>
        <bdi class="min-w-20 text-center tabular-nums" data-test="month">{{
            formatMonth(month)
        }}</bdi>
        <Button as-child size="icon" variant="ghost"
            ><Link :href="to(next)" :aria-label="$t('expenses:next')"
                ><ChevronRight class="size-4 rtl:rotate-180" /></Link
        ></Button>
    </div>
</template>
