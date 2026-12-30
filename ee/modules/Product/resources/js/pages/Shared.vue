<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import SharedRoadmap from '../components/SharedRoadmap.vue';
import type { SharedPage } from '../types';

/** The roadmap behind a link (S-1937). */
defineProps<SharedPage>();

defineOptions({
    layout: (page: SharedPage) => ({
        title: page.title,
        description: page.seller,
        wide: true,
    }),
});
</script>

<template>
    <Head :title="title" />
    <SharedRoadmap :page="$props" />
</template>
