<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { computed } from 'vue';
import type { BadgeVariants } from '@/components/ui/badge';
import { Badge } from '@/components/ui/badge';

/** The state of a release, an initiative, a goal or an idea in words. */
const props = defineProps<{ kind: string; state: string }>();

const variant = computed<BadgeVariants['variant']>(() =>
    ['released', 'reached', 'done'].includes(props.state)
        ? 'default'
        : ['dropped', 'not_reached', 'declined'].includes(props.state)
          ? 'outline'
          : 'secondary',
);
</script>

<template>
    <Badge :variant="variant">{{ $t(`product:${kind}.state.${state}`) }}</Badge>
</template>
