<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { legalLinks } from '@/lib/legalLinks';

/* The company's own legal notice, privacy and terms at the foot of a page (S-1884). */
const links = computed(() => legalLinks(usePage().props.brand?.links));
</script>

<template>
    <nav
        v-if="links.length > 0"
        :aria-label="$t('core:links.title')"
        data-test="legal-links"
    >
        <ul
            class="flex flex-wrap justify-center gap-x-4 gap-y-1 text-sm text-muted-foreground"
        >
            <li v-for="link in links" :key="link.label">
                <a
                    :href="link.href"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex min-h-6 items-center underline underline-offset-4 hover:text-foreground"
                    >{{ $t(link.label) }}</a
                >
            </li>
        </ul>
    </nav>
</template>
