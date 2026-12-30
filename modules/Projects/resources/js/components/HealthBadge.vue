<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { CircleAlert, CircleCheck, TriangleAlert } from '@lucide/vue';
import { Badge } from '@/components/ui/badge';

defineProps<{
    health: 'green' | 'amber' | 'red';
    /** Something else than the budget made it so. */
    other?: boolean;
}>();

/** A state has its colour and its icon, never the colour alone. */
const looks = {
    green: { icon: CircleCheck, colour: 'bg-success-subtle text-success' },
    amber: { icon: TriangleAlert, colour: 'bg-warning-subtle text-warning' },
    red: {
        icon: CircleAlert,
        colour: 'bg-danger-subtle text-danger',
    },
} as const;
</script>

<template>
    <Badge
        variant="outline"
        class="border-transparent"
        :class="looks[health].colour"
    >
        <component :is="looks[health].icon" aria-hidden="true" />
        {{
            $t(
                `projects:health.${health}${other && health !== 'green' ? '_other' : ''}`,
            )
        }}
    </Badge>
</template>
