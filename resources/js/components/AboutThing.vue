<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { CircleHelp } from '@lucide/vue';
import {
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import { computed, ref } from 'vue';
import { helpAt, helpOpen } from '@/lib/help';
import { whatIs } from '@/lib/what';
import type { Thing } from '@/lib/what';

/** What a thing is, what comes next and what it is not (S-2116): the same text for everybody. */
const props = defineProps<{ thing: Thing }>();

// The window has no element of its own; a class belongs to the question mark.
defineOptions({ inheritAttrs: false });

const open = ref(false);
const about = computed(() =>
    whatIs(props.thing, usePage().props.modules ?? []),
);

function more(): void {
    open.value = false;
    helpAt.value = props.thing;
    helpOpen.value = true;
}
</script>

<template>
    <PopoverRoot v-model:open="open">
        <PopoverTrigger
            v-bind="$attrs"
            type="button"
            :aria-label="$t('core:hint.open', { field: $t(about.name) })"
            class="-my-2 inline-flex size-6 shrink-0 items-center justify-center rounded-full text-muted-foreground outline-hidden hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring print:hidden pointer-coarse:-my-4 pointer-coarse:size-10"
            data-test="what"
        >
            <CircleHelp class="size-4" aria-hidden="true" />
        </PopoverTrigger>
        <PopoverPortal>
            <PopoverContent
                side="bottom"
                align="start"
                :side-offset="6"
                :collision-padding="8"
                :aria-label="$t(about.name)"
                class="z-50 max-w-[min(24rem,calc(100vw-1rem))] space-y-3 rounded-card border bg-popover p-4 text-sm text-popover-foreground shadow-md outline-hidden"
                data-test="what-box"
            >
                <p>{{ $t(about.is) }}</p>
                <div v-if="about.next">
                    <p class="font-medium">{{ $t('core:what.next') }}</p>
                    <p>{{ $t(about.next) }}</p>
                </div>
                <div v-if="about.not.length">
                    <p class="font-medium">{{ $t('core:what.not') }}</p>
                    <p v-for="sentence in about.not" :key="sentence">
                        {{ $t(sentence) }}
                    </p>
                </div>
                <button
                    type="button"
                    class="inline-flex min-h-6 items-center rounded-sm text-primary underline underline-offset-4 outline-hidden focus-visible:ring-[3px] focus-visible:ring-ring pointer-coarse:min-h-10"
                    data-test="what-more"
                    @click="more"
                >
                    {{ $t('core:what.more') }}
                </button>
            </PopoverContent>
        </PopoverPortal>
    </PopoverRoot>
</template>
