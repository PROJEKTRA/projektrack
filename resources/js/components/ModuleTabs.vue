<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import type { InertiaLinkProps } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue';

/*
 * The views of a module as tabs (BL-094), the same in every module. The
 * server checks every page again; `show` only hides what would be refused.
 */
const props = defineProps<{
    items: {
        key: string;
        text: string;
        href: NonNullable<InertiaLinkProps['href']>;
        show?: boolean;
        test?: string;
    }[];
    current: string;
    label: string;
}>();

const visible = computed(() =>
    props.items.filter((item) => item.show !== false),
);

// On a narrow screen the row scrolls: start with the current view in sight.
const nav = useTemplateRef('nav');
// An edge fade shows that more tabs wait behind the edge of the row.
const fadeStart = ref(false);
const fadeEnd = ref(false);

function measure(): void {
    const el = nav.value;

    if (el) {
        const position = Math.abs(el.scrollLeft);
        fadeStart.value = position > 1;
        fadeEnd.value = position < el.scrollWidth - el.clientWidth - 1;
    }
}

onMounted(() => {
    nav.value
        ?.querySelector('[aria-current="page"]')
        ?.scrollIntoView?.({ block: 'nearest', inline: 'center' });
    measure();
    window.addEventListener('resize', measure);
});
onBeforeUnmount(() => window.removeEventListener('resize', measure));
</script>

<template>
    <div v-if="visible.length > 1" class="relative">
        <nav
            ref="nav"
            class="[scrollbar-width:none] overflow-x-auto"
            :aria-label="label"
            @scroll.passive="measure"
        >
            <ul class="flex w-max min-w-full gap-1 border-b">
                <li v-for="item in visible" :key="item.key">
                    <Link
                        :href="item.href"
                        class="-mb-px block rounded-t-md border-b-2 px-3 py-2 text-sm font-medium whitespace-nowrap ring-ring outline-hidden transition-colors focus-visible:ring-2 focus-visible:ring-inset pointer-coarse:py-3"
                        :class="
                            item.key === current
                                ? 'border-primary text-foreground'
                                : 'border-transparent text-muted-foreground hover:border-border hover:text-foreground'
                        "
                        :aria-current="
                            item.key === current ? 'page' : undefined
                        "
                        :data-test="item.test ?? `tab-${item.key}`"
                        >{{ item.text }}</Link
                    >
                </li>
            </ul>
        </nav>
        <span
            v-if="fadeStart"
            class="pointer-events-none absolute inset-y-0 start-0 w-8 bg-linear-to-l from-transparent to-background rtl:bg-linear-to-r"
            aria-hidden="true"
            data-test="tabs-fade-start"
        ></span>
        <span
            v-if="fadeEnd"
            class="pointer-events-none absolute inset-y-0 end-0 w-8 bg-linear-to-r from-transparent to-background rtl:bg-linear-to-l"
            aria-hidden="true"
            data-test="tabs-fade-end"
        ></span>
    </div>
</template>
