<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { FileText, Landmark, Receipt } from '@lucide/vue';

/*
 * The daily jobs as large buttons (S-1742). The server sends only what the person may do in
 * modules that are on; with nothing to offer nothing is drawn.
 */
defineProps<{
    actions: { label: string; href: string; icon: string }[];
}>();

const ICONS: Record<string, typeof FileText> = {
    invoice: FileText,
    receipt: Receipt,
    bank: Landmark,
};
</script>

<template>
    <nav
        v-if="actions.length"
        :aria-label="$t('core:dashboard.quick_actions')"
        data-test="quick-actions"
    >
        <ul class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <li v-for="action in actions" :key="action.label">
                <Link
                    :href="action.href"
                    class="flex min-h-14 items-center gap-3 rounded-card border bg-card p-4 text-sm font-medium ring-ring outline-hidden transition-colors hover:bg-accent focus-visible:ring-[3px]"
                    :data-test="`quick-${action.label}`"
                >
                    <span
                        class="grid size-11 shrink-0 place-items-center rounded-full bg-accent text-accent-foreground"
                        aria-hidden="true"
                    >
                        <component :is="ICONS[action.icon] ?? FileText" />
                    </span>
                    {{ $t(action.label) }}
                </Link>
            </li>
        </ul>
    </nav>
</template>
