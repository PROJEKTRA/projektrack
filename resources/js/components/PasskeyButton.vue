<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { onMounted, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { answerPasskey, hasPasskey, passkeysWork } from '@/lib/passkeys';

/** Lets the device answer for the person. Shown only where that can work (S-1802). */
const props = defineProps<{
    /** Where the question to the device comes from. */
    question: string;
    label: string;
    /** What the server said about the last answer. */
    error?: string;
    disabled?: boolean;
    /** The person is known: only offered to somebody with a passkey. */
    known?: boolean;
}>();
const emit = defineEmits<{ answer: [Record<string, unknown>] }>();

const offered = ref(false);
const busy = ref(false);
const silent = ref(false);

onMounted(async () => {
    offered.value =
        passkeysWork() && (!props.known || (await hasPasskey(props.question)));
});

async function ask(): Promise<void> {
    busy.value = true;
    const answer = await answerPasskey(props.question);
    busy.value = false;
    silent.value = answer === null;

    if (answer) {
        emit('answer', answer);
    }
}
</script>

<template>
    <div v-if="offered" class="grid gap-2">
        <Button
            type="button"
            variant="outline"
            class="min-h-10 w-full"
            :disabled="busy || disabled"
            data-test="passkey-button"
            @click="ask"
            >{{ label }}</Button
        >
        <InputError
            role="alert"
            :message="silent ? $t('core:passkeys.no_answer') : error"
        />
    </div>
</template>
