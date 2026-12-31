<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

type Props = {
    className?: HTMLAttributes['class'];
    plain?: boolean;
};

defineProps<Props>();
</script>

<template>
    <svg
        xmlns="http://www.w3.org/2000/svg"
        viewBox="0 0 40 40"
        aria-hidden="true"
        :class="className"
        v-bind="$attrs"
    >
        <!-- Neutral mark (S-0986): no product or framework logo before sign-in. -->
        <rect x="4" y="4" width="14.5" height="18" rx="3" />
        <rect x="21.5" y="18" width="14.5" height="18" rx="3" />
        <!-- Two tones where there is room; one in small sizes, on paper and with forced colours. -->
        <g
            :class="
                plain
                    ? ''
                    : 'opacity-55 print:opacity-100 forced-colors:opacity-100'
            "
        >
            <rect x="21.5" y="4" width="14.5" height="11" rx="3" />
            <rect x="4" y="25" width="14.5" height="11" rx="3" />
        </g>
    </svg>
</template>
