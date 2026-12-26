<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { CircleHelp } from '@lucide/vue';
import {
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';

/** A short explanation beside the label of a difficult field (S-1815). */
defineProps<{
    /** The id by which the field names it, so a screen reader reads both. */
    id: string;
    label: string;
    text: string;
}>();
</script>

<template>
    <PopoverRoot>
        <PopoverTrigger
            type="button"
            :aria-label="$t('core:hint.open', { field: label })"
            class="-my-2 inline-flex size-6 shrink-0 items-center justify-center rounded-full text-muted-foreground outline-hidden hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring pointer-coarse:-mx-2 pointer-coarse:-my-4 pointer-coarse:size-10"
            data-test="hint"
        >
            <CircleHelp class="size-4" aria-hidden="true" />
        </PopoverTrigger>
        <span :id="id" hidden>{{ text }}</span>
        <PopoverPortal>
            <!-- Above the label, so the field stays in sight. -->
            <PopoverContent
                side="top"
                align="start"
                :side-offset="6"
                :collision-padding="8"
                :aria-label="label"
                class="z-50 max-w-[min(20rem,calc(100vw-1rem))] rounded-card border bg-popover p-3 text-sm text-popover-foreground shadow-md outline-hidden"
                data-test="hint-text"
            >
                {{ text }}
            </PopoverContent>
        </PopoverPortal>
    </PopoverRoot>
</template>
