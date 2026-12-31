<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import type { FormDataConvertible } from '@inertiajs/core';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';

/** In a dialog whose act was refused for the yes of a second person: says so, and asks for it (S-1891). */
const props = defineProps<{
    /** What the server said of the act. */
    error?: string;
    url: string;
    /** The act with all it would say. */
    data: Record<string, FormDataConvertible>;
}>();
const emit = defineEmits<{ asked: [] }>();

const busy = ref(false);
const refused = ref('');

function ask(): void {
    router.post(props.url, props.data, {
        preserveScroll: true,
        preserveState: true,
        onStart: () => (busy.value = true),
        onFinish: () => (busy.value = false),
        onError: (errors) =>
            (refused.value =
                errors.second_look ?? Object.values(errors)[0] ?? ''),
        onSuccess: () => emit('asked'),
    });
}
</script>

<template>
    <div
        v-if="error"
        class="space-y-2 text-sm sm:col-span-2"
        data-test="needs-second-look"
        role="alert"
    >
        <p class="text-destructive">{{ refused || error }}</p>
        <Button
            v-if="!refused"
            type="button"
            variant="secondary"
            :disabled="busy"
            data-test="ask-second-look-here"
            @click="ask"
            >{{ $t('core:second_look.ask') }}</Button
        >
    </div>
</template>
