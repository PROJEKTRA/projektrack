<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import type { HeldFile } from '../types';

/** Files of a mail that did not come through, each with the reason. */
defineProps<{
    files: HeldFile[];
    /** For staff: where the file still is. */
    mailbox?: boolean;
}>();
</script>

<template>
    <div v-if="files.length > 0" class="space-y-1" data-test="held-back">
        <p>
            {{ $t('servicedesk:portal.held_title')
            }}<template v-if="mailbox">
                ({{ $t('servicedesk:mail.held_hint') }})</template
            >:
        </p>
        <ul class="list-disc ps-5">
            <li v-for="(f, i) in files" :key="i">
                <template v-if="f.name"
                    ><bdi class="break-all">{{ f.name }}</bdi
                    >: </template
                >{{ $t(`servicedesk:portal.held.${f.why}`) }}
            </li>
        </ul>
    </div>
</template>
