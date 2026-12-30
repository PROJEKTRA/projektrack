<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { onBeforeUnmount, watchEffect } from 'vue';
import AboutThing from '@/components/AboutThing.vue';
import { helpThing } from '@/lib/help';
import type { Thing } from '@/lib/what';

type Props = {
    title: string;
    description?: string;
    variant?: 'default' | 'small';
    /** The page title is the h1; where a page has its own, the area above it is not. */
    as?: 'h1' | 'h2';
    /** What the page is about: a question mark beside the title says what that is (S-2116). */
    about?: Thing;
};

const props = withDefaults(defineProps<Props>(), {
    variant: 'default',
    description: undefined,
    as: undefined,
    about: undefined,
});

watchEffect(() => {
    if (props.about) {
        helpThing.value = props.about;
    }
});
onBeforeUnmount(() => {
    // The next page may have said already what it is about.
    if (helpThing.value === props.about) {
        helpThing.value = null;
    }
});
</script>

<template>
    <header :class="variant === 'small' ? '' : 'mb-6 space-y-0.5'">
        <component
            :is="as ?? (variant === 'small' ? 'h2' : 'h1')"
            :class="[
                variant === 'small'
                    ? 'mb-0.5 text-base font-medium'
                    : 'text-3xl font-normal tracking-tight',
                // In one line with the question mark, also when a long title breaks.
                { inline: about },
            ]"
        >
            {{ title }}
        </component>
        <AboutThing
            v-if="about"
            :thing="about"
            class="relative -top-1.5 ms-1.5 align-middle"
        />
        <!-- A title in a line keeps no distance below it: every page has the same height. -->
        <p
            v-if="description"
            :class="[
                'text-sm text-muted-foreground',
                { 'mt-0.5': about && variant !== 'small' },
            ]"
        >
            {{ description }}
        </p>
    </header>
</template>
