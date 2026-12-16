<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { computed } from 'vue';

// A colour that stays with one record, to find it again at a glance. It says nothing else.
const props = defineProps<{ of: string }>();
const COLOURS = ['bg-chart-1', 'bg-chart-2', 'bg-chart-4', 'bg-chart-6'];
const colour = computed(
    () =>
        COLOURS[
            [...props.of].reduce((sum, c) => sum + c.charCodeAt(0), 0) %
                COLOURS.length
        ],
);
</script>

<template>
    <span
        class="me-2 inline-block size-2.5 shrink-0 rounded-full"
        :class="colour"
        aria-hidden="true"
    ></span>
</template>
