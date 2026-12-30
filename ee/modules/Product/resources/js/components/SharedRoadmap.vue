<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import type { SharedPage } from '../types';

/**
 * A roadmap as somebody outside sees it, on the page behind the link and in the preview before it is made (S-1937).
 * A guest has no texts of modules: every word comes with the page.
 */
defineProps<{ page: SharedPage }>();
</script>

<template>
    <div
        :lang="page.locale"
        :dir="page.dir"
        class="grid gap-4 text-sm md:grid-cols-3"
    >
        <section
            v-for="c in page.columns"
            :key="c.key"
            class="min-w-0 space-y-3 rounded-lg border bg-muted/30 p-4"
            :aria-label="c.label"
        >
            <h2 class="font-medium">{{ c.label }}</h2>
            <ul v-if="c.entries.length" class="space-y-2">
                <li
                    v-for="(e, i) in c.entries"
                    :key="i"
                    class="space-y-1 rounded-lg border bg-card p-3"
                >
                    <p class="font-medium" dir="auto">{{ e.title }}</p>
                    <p
                        v-for="text in [
                            e.when,
                            e.state,
                            e.product,
                            e.goal,
                        ].filter(Boolean)"
                        :key="text"
                        class="text-muted-foreground"
                        dir="auto"
                    >
                        {{ text }}
                    </p>
                </li>
            </ul>
            <p v-else class="text-muted-foreground">{{ page.nothing }}</p>
        </section>
    </div>
</template>
