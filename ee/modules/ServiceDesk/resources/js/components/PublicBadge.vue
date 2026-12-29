<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';

/** Where a request stands, in the words customers read. */
const props = defineProps<{ status: string }>();

const variant = computed(
    () =>
        (
            ({ waiting: 'default', solved: 'outline' }) as Record<
                string,
                'default' | 'outline'
            >
        )[props.status] ?? 'secondary',
);
</script>

<template>
    <Badge :variant="variant" data-test="public-status">{{
        $t(`servicedesk:portal.status.${status}`)
    }}</Badge>
</template>
