<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { ref } from 'vue';
import TimesheetController from '@/actions/Modules/Timesheets/Http/TimesheetController';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { decideAi } from '@/lib/ai';
import { requestJson } from '@/lib/requestJson';

/** Proposes a clearer description of the work; the person takes it or not (PRD-AI-09). */
const props = defineProps<{ note: string }>();
const emit = defineEmits<{ take: [text: string] }>();

const busy = ref(false);
const error = ref<string | null>(null);
const proposal = ref<{ request: string; text: string } | null>(null);

async function ask(): Promise<void> {
    busy.value = true;
    error.value = null;
    const result = await requestJson<{ request: string; text: string }>(
        'POST',
        TimesheetController.improve.url(),
        { text: props.note },
    );
    busy.value = false;

    if (result.ok) {
        proposal.value = result.data;
    } else {
        error.value = result.message ?? t('timesheets:save_failed');
    }
}

function answer(accepted: boolean): void {
    if (proposal.value) {
        decideAi(proposal.value.request, accepted);

        if (accepted) {
            emit('take', proposal.value.text);
        }
    }

    proposal.value = null;
}
</script>

<template>
    <div class="mt-1 space-y-2">
        <div
            v-if="proposal"
            class="space-y-2 rounded-md border p-2"
            role="status"
            data-test="note-proposal"
        >
            <p class="text-xs text-muted-foreground">
                {{ $t('timesheets:ai.proposal') }}
            </p>
            <p dir="auto">{{ proposal.text }}</p>
            <div class="flex flex-wrap gap-2">
                <Button type="button" size="sm" @click="answer(true)">{{
                    $t('timesheets:ai.take')
                }}</Button>
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    @click="answer(false)"
                    >{{ $t('timesheets:ai.drop') }}</Button
                >
            </div>
        </div>
        <Button
            v-else-if="note.trim()"
            type="button"
            size="sm"
            variant="ghost"
            :disabled="busy"
            data-test="improve-note"
            @click="ask"
            >{{
                busy ? $t('timesheets:ai.busy') : $t('timesheets:ai.improve')
            }}</Button
        >
        <p v-if="error" class="text-sm text-destructive" role="alert">
            {{ error }}
        </p>
    </div>
</template>
