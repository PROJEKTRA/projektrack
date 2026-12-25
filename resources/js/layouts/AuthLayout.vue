<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import AuthLayout from '@/layouts/auth/AuthSimpleLayout.vue';

const {
    title = '',
    description = '',
    branded = false,
    linked = true,
} = defineProps<{
    title?: string;
    description?: string;
    /** The mark and name of the brand instead of the neutral glyph: only for pages after sign-in. */
    branded?: boolean;
    linked?: boolean;
}>();
</script>

<template>
    <AuthLayout
        :title="title"
        :description="description"
        :branded="branded"
        :linked="linked"
    >
        <slot />
    </AuthLayout>
</template>
