<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { ChevronDown } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';

/*
 * "Move to" of a card as a menu (BL-091). A closed select moves the card at the
 * first arrow key, so a keyboard never reached the second choice.
 */
defineProps<{
    text: string;
    /** Says which card, for those who do not see where the button stands. */
    label: string;
    options: { value: string; text: string }[];
}>();
defineEmits<{ choose: [string] }>();
</script>

<template>
    <DropdownMenu v-if="options.length">
        <DropdownMenuTrigger as-child>
            <Button
                variant="outline"
                size="sm"
                class="h-7 w-full justify-between px-2 text-xs font-normal print:hidden"
                data-test="move"
            >
                {{ text }}
                <span class="sr-only">{{ label }}</span>
                <ChevronDown aria-hidden="true" />
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="start">
            <DropdownMenuItem
                v-for="o in options"
                :key="o.value"
                :data-test="`move-to-${o.value}`"
                @select="$emit('choose', o.value)"
            >
                <bdi>{{ o.text }}</bdi>
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
