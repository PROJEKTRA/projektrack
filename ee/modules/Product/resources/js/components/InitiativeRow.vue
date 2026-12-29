<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import InitiativeController from '@/actions/Modules/Product/Http/InitiativeController';
import { formatDay } from '@/i18n/formats';
import type { Initiative } from '../types';
import ProgressBar from './ProgressBar.vue';
import StateBadge from './StateBadge.vue';

/** An initiative in a list: name, days, projects and what is done. */
defineProps<{ productId: string; initiative: Initiative }>();
</script>

<template>
    <div
        class="relative grid gap-3 px-5 py-4 focus-within:ring-2 focus-within:ring-ring hover:bg-muted/40 md:grid-cols-[minmax(0,1fr)_16rem] md:items-center"
    >
        <div class="min-w-0 space-y-1">
            <div class="flex flex-wrap items-center gap-2">
                <Link
                    :href="
                        InitiativeController.initiative.url([
                            productId,
                            initiative.id,
                        ])
                    "
                    class="font-medium outline-hidden after:absolute after:inset-0"
                    ><bdi>{{ initiative.title }}</bdi></Link
                >
                <StateBadge kind="initiative" :state="initiative.state" />
            </div>
            <p class="flex flex-wrap gap-x-3 text-sm text-muted-foreground">
                <span v-if="initiative.starts_on || initiative.ends_on"
                    ><bdi>{{
                        initiative.starts_on
                            ? formatDay(initiative.starts_on)
                            : '?'
                    }}</bdi>
                    &middot;
                    <bdi>{{
                        initiative.ends_on ? formatDay(initiative.ends_on) : '?'
                    }}</bdi></span
                >
                <bdi v-if="initiative.projects.length">{{
                    initiative.projects.map((p) => p.name).join(', ')
                }}</bdi>
                <bdi v-if="initiative.goal">{{ initiative.goal.name }}</bdi>
                <bdi v-if="initiative.responsible">{{
                    initiative.responsible.name
                }}</bdi>
                <strong v-if="initiative.over" class="text-destructive">{{
                    $t('product:initiative.over')
                }}</strong>
            </p>
        </div>
        <ProgressBar :progress="initiative.progress" />
    </div>
</template>
