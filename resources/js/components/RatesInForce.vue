<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { formatDecimal } from '@/lib/decimal';

/*
 * The hourly rates in force for a client or a contract and where each comes from (S-1721). The
 * server sends them only to who manages sales rates.
 */
defineProps<{
    rates: {
        rows: {
            role: string;
            rate: string;
            currency: string;
            level: string;
        }[];
        add_url: string;
    };
}>();
</script>

<template>
    <section class="space-y-2" data-test="rates-in-force">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="font-semibold">{{ $t('rates:inforce.title') }}</h3>
            <Link
                :href="rates.add_url"
                class="inline-flex min-h-6 items-center text-sm underline underline-offset-4 pointer-coarse:min-h-10"
                data-test="add-rate"
                >{{ $t('rates:inforce.add') }}</Link
            >
        </div>
        <p v-if="!rates.rows.length" class="text-sm text-muted-foreground">
            {{ $t('rates:inforce.none') }}
        </p>
        <ul v-else class="divide-y rounded-lg border text-sm">
            <li
                v-for="r in rates.rows"
                :key="r.role"
                class="flex flex-wrap items-center justify-between gap-2 px-3 py-2"
            >
                <bdi>{{ r.role }}</bdi>
                <span class="flex items-center gap-3">
                    <bdi class="tabular-nums"
                        >{{ formatDecimal(r.rate, 2) }} {{ r.currency }}</bdi
                    >
                    <span class="text-muted-foreground">{{
                        $t(`rates:scope.${r.level}`)
                    }}</span>
                </span>
            </li>
        </ul>
    </section>
</template>
