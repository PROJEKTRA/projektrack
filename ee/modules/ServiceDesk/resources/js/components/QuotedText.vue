<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
/** What stands below the words of a mail: earlier mails it quotes, and what is longer than a message. Folded, not lost. */
defineProps<{ text: string | null }>();
</script>

<template>
    <details v-if="text" data-test="quoted">
        <summary
            class="cursor-pointer text-muted-foreground focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
        >
            {{ $t('servicedesk:portal.quoted') }}
        </summary>
        <p
            class="mt-1 border-s-2 ps-3 break-words whitespace-pre-wrap text-muted-foreground"
            dir="auto"
        >
            {{ text }}
        </p>
    </details>
</template>
