<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { CircleHelp } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import {
    helpAt,
    helpOpen,
    helpThing,
    keepGuides,
    keptGuides,
} from '@/lib/help';
import type { Guide, Topic } from '@/lib/help';
import { keysOpen } from '@/lib/shortcuts';
import { startTour, toursOf } from '@/lib/tour';
import type { Tour } from '@/lib/tour';
import { startWelcome } from '@/lib/welcome';

/* The chapters of the guides about this page, beside it (PRD-HELP-01). */
const open = ref(false);
const guides = ref<Guide[]>([]);
const failed = ref(false);
const word = ref('');

// A page can ask for the help too.
watch(helpOpen, (is) => {
    if (is) {
        open.value = true;
        helpOpen.value = false;
    }
});

watch(open, async (is) => {
    if (!is) {
        helpAt.value = null;

        return;
    }

    word.value = '';
    failed.value = false;

    // Without a network, or with a slow one, what was read before (S-1817).
    if (guides.value.length === 0) {
        guides.value = keptGuides();
    }

    try {
        const response = await fetch('/help', {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        guides.value = ((await response.json()) as { guides: Guide[] }).guides;
        keepGuides(guides.value);
    } catch {
        // What was read before stays.
        failed.value = guides.value.length === 0;
    }
});

const page = computed(() => usePage().component);
// The company's own help beside the guide (S-1884).
const ownHelp = computed(() => {
    const address = usePage().props.brand?.links?.help;

    return address && !address.includes('://') ? `mailto:${address}` : address;
});
const tours = computed(() => toursOf(page.value));
/** The chapter asked for, what the page is about, how to do it, the other things on it. */
const rank = ({ id }: Topic) =>
    id === null || id === undefined
        ? 2
        : id === helpAt.value
          ? 0
          : id === helpThing.value
            ? 1
            : 3;
const here = computed(() =>
    guides.value
        .flatMap((g) => g.topics)
        .filter((t) => t.pages.includes(page.value) || rank(t) === 0)
        .sort((a, b) => rank(a) - rank(b)),
);
const found = computed(() => {
    const text = word.value.trim().toLocaleLowerCase();

    return guides.value
        .map((g) => ({
            ...g,
            topics: g.topics.filter(
                (t) =>
                    text === '' ||
                    t.title.toLocaleLowerCase().includes(text) ||
                    t.html
                        .replace(/<[^>]+>/g, '')
                        .toLocaleLowerCase()
                        .includes(text),
            ),
        }))
        .filter((g) => g.topics.length > 0);
});

function start(tour: Tour): void {
    open.value = false;
    startTour(tour);
}

/** The keys of this page (S-1814). */
function showKeys(): void {
    open.value = false;
    keysOpen.value = true;
}

/** The short tour again (S-1714). */
function restart(): void {
    open.value = false;
    startWelcome(usePage().props.auth.user.id);
}
</script>

<template>
    <Sheet v-model:open="open">
        <SheetTrigger as-child>
            <Button
                size="icon"
                variant="ghost"
                :aria-label="$t('core:help.open')"
                data-test="help"
                ><CircleHelp class="size-5" aria-hidden="true"
            /></Button>
        </SheetTrigger>
        <SheetContent
            class="overflow-y-auto sm:max-w-lg"
            data-test="help-panel"
        >
            <SheetHeader>
                <SheetTitle>{{ $t('core:help.title') }}</SheetTitle>
                <SheetDescription>{{
                    $t('core:help.description')
                }}</SheetDescription>
            </SheetHeader>
            <div class="space-y-6 px-4 pb-6 text-sm">
                <p v-if="failed" role="alert">{{ $t('core:help.failed') }}</p>

                <p v-if="ownHelp">
                    <a
                        :href="ownHelp"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex min-h-6 items-center underline underline-offset-4"
                        data-test="own-help"
                        >{{ $t('core:help.own') }}</a
                    >
                </p>

                <div class="flex flex-wrap gap-2">
                    <Button
                        variant="outline"
                        class="h-10"
                        data-test="tour-welcome"
                        @click="restart"
                        >{{ $t('core:tour.welcome.restart') }}</Button
                    >
                    <Button
                        variant="outline"
                        class="h-10"
                        data-test="help-keys"
                        @click="showKeys"
                        >{{ $t('core:keys.title') }}</Button
                    >
                    <Button
                        v-for="tour in tours"
                        :key="tour.key"
                        variant="secondary"
                        size="sm"
                        :data-test="`tour-${tour.key}`"
                        @click="start(tour)"
                        >{{
                            $t('core:tour.start', { title: $t(tour.title) })
                        }}</Button
                    >
                </div>

                <section
                    v-for="(topic, i) in here"
                    :key="`${page}-${i}`"
                    data-test="help-topic"
                >
                    <h3 class="mb-2 text-base font-medium">
                        {{ topic.title }}
                    </h3>
                    <!-- Our own guides, rendered with raw HTML escaped. -->
                    <!-- eslint-disable-next-line vue/no-v-html -->
                    <div class="help-text" v-html="topic.html" />
                </section>

                <section v-if="guides.length > 0" class="space-y-3">
                    <h3 class="text-base font-medium">
                        {{ $t('core:help.all') }}
                    </h3>
                    <Input
                        v-model="word"
                        type="search"
                        :aria-label="$t('core:help.search')"
                        :placeholder="$t('core:help.search')"
                        data-test="help-search"
                    />
                    <p v-if="found.length === 0" role="status">
                        {{ $t('core:help.nothing') }}
                    </p>
                    <div v-for="guide in found" :key="guide.key">
                        <h4 class="mb-1 font-medium">{{ guide.title }}</h4>
                        <details
                            v-for="topic in guide.topics"
                            :key="topic.title"
                            class="border-b py-2"
                        >
                            <summary class="cursor-pointer">
                                {{ topic.title }}
                            </summary>
                            <!-- eslint-disable-next-line vue/no-v-html -->
                            <div class="help-text mt-2" v-html="topic.html" />
                        </details>
                    </div>
                </section>
            </div>
        </SheetContent>
    </Sheet>
</template>

<style scoped>
.help-text :deep(p),
.help-text :deep(ul),
.help-text :deep(ol),
.help-text :deep(table) {
    margin-block-end: 0.75rem;
}

.help-text :deep(ul) {
    list-style: disc;
    padding-inline-start: 1.25rem;
}

.help-text :deep(ol) {
    list-style: decimal;
    padding-inline-start: 1.5rem;
}

.help-text :deep(li) {
    margin-block-end: 0.25rem;
}

.help-text :deep(code) {
    overflow-wrap: anywhere;
}

.help-text :deep(th),
.help-text :deep(td) {
    border: 1px solid var(--border);
    padding: 0.25rem 0.5rem;
    text-align: start;
    vertical-align: top;
}
</style>
