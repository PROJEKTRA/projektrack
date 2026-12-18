<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import type { InertiaLinkProps } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { Button } from '@/components/ui/button';

/*
 * The year of a page with a step to the year before and after: the same
 * control on every page of the absences, with the year shown in the middle.
 */
defineProps<{
    year: number;
    href: (year: number) => NonNullable<InertiaLinkProps['href']>;
}>();
</script>

<template>
    <div class="flex items-center gap-1" data-test="year-switch">
        <Button as-child size="icon" variant="outline"
            ><Link
                :href="href(year - 1)"
                :aria-label="`${$t('absences:previous')}: ${year - 1}`"
                data-test="year-before"
                ><ChevronLeft class="rtl:rotate-180" aria-hidden="true" /></Link
        ></Button>
        <span
            class="min-w-14 text-center font-medium tabular-nums"
            aria-current="date"
            data-test="year-shown"
            >{{ year }}</span
        >
        <Button as-child size="icon" variant="outline"
            ><Link
                :href="href(year + 1)"
                :aria-label="`${$t('absences:next')}: ${year + 1}`"
                data-test="year-after"
                ><ChevronRight
                    class="rtl:rotate-180"
                    aria-hidden="true" /></Link
        ></Button>
    </div>
</template>
