<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { ref } from 'vue';
import { Button } from '@/components/ui/button';

/** A technical value to take somewhere else: shown whole, copied with one tap. */
const props = defineProps<{ label: string; value: string }>();

const copied = ref(false);

async function copy(): Promise<void> {
    await navigator.clipboard?.writeText(props.value);
    copied.value = true;
}
</script>

<template>
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="min-w-0">
            <p class="text-muted-foreground">{{ label }}</p>
            <bdi dir="ltr" class="font-mono break-all select-all">{{
                value
            }}</bdi>
        </div>
        <Button
            type="button"
            variant="outline"
            :aria-label="$t('core:addresses.copy_label', { label })"
            @click="copy"
            ><span aria-live="polite">{{
                copied ? $t('core:addresses.copied') : $t('core:addresses.copy')
            }}</span></Button
        >
    </div>
</template>
