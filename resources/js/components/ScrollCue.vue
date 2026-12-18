<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue';

/*
 * A table (or any wide content) that scrolls inside its own box. An edge fade
 * shows on the side where more waits, so a cut-off column reads as "scroll".
 * `reveal` is a selector of an element to bring into view on load.
 */
const props = defineProps<{ reveal?: string }>();

const box = useTemplateRef('box');
const fadeStart = ref(false);
const fadeEnd = ref(false);

function measure(): void {
    const el = box.value;

    if (el) {
        const position = Math.abs(el.scrollLeft);
        fadeStart.value = position > 1;
        fadeEnd.value = position < el.scrollWidth - el.clientWidth - 1;
    }
}

onMounted(() => {
    if (props.reveal) {
        box.value
            ?.querySelector(props.reveal)
            ?.scrollIntoView?.({ block: 'nearest', inline: 'center' });
    }

    measure();
    window.addEventListener('resize', measure);
});
onBeforeUnmount(() => window.removeEventListener('resize', measure));
</script>

<template>
    <div class="relative rounded-lg border">
        <div
            ref="box"
            class="overflow-x-auto rounded-[inherit]"
            @scroll.passive="measure"
        >
            <slot />
        </div>
        <span
            v-if="fadeStart"
            class="pointer-events-none absolute inset-y-0 start-0 w-8 rounded-s-[inherit] bg-linear-to-l from-transparent to-background rtl:bg-linear-to-r"
            aria-hidden="true"
            data-test="scroll-fade-start"
        ></span>
        <span
            v-if="fadeEnd"
            class="pointer-events-none absolute inset-y-0 end-0 w-8 rounded-e-[inherit] bg-linear-to-r from-transparent to-background rtl:bg-linear-to-l"
            aria-hidden="true"
            data-test="scroll-fade-end"
        ></span>
    </div>
</template>
