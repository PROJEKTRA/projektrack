<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { reactive, ref, useId } from 'vue';
import DraftController from '@/actions/Modules/QuoteDrafts/Http/DraftController';
import SelectField from '@/components/SelectField.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { t } from '@/i18n/strings';
import { requestJson } from '@/lib/requestJson';
import type { Proposal } from '../types';

/** Asks for a draft of a quote; it only fills the form (PRD-AI-08). */
const props = defineProps<{
    quoteId: string;
    past: { value: string; text: string }[];
}>();
const emit = defineEmits<{ proposal: [proposal: Proposal] }>();

const id = useId();
const wanted = reactive({ request: '', past: '' });
const busy = ref(false);
const note = ref<string | null>(null);
const error = ref<string | null>(null);

async function ask(): Promise<void> {
    busy.value = true;
    error.value = note.value = null;
    const result = await requestJson<Proposal>(
        'POST',
        DraftController.draft.url(props.quoteId),
        { request: wanted.request, past: wanted.past || null },
    );
    busy.value = false;

    if (result.ok) {
        emit('proposal', result.data);
        note.value = t('quote_drafts:check');
    } else {
        error.value = result.message ?? t('quote_drafts:failed');
    }
}
</script>

<template>
    <details class="rounded-lg border p-4" data-test="draft-help">
        <summary class="cursor-pointer font-medium">
            {{ $t('quote_drafts:title') }}
        </summary>
        <div class="mt-4 space-y-4">
            <p class="text-sm text-muted-foreground">
                {{ $t('quote_drafts:description') }}
            </p>
            <div class="grid gap-1.5">
                <Label :for="id">{{ $t('quote_drafts:request') }}</Label>
                <textarea
                    :id="id"
                    v-model="wanted.request"
                    rows="5"
                    maxlength="15000"
                    dir="auto"
                    class="w-full rounded-input border border-input bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                />
            </div>
            <SelectField
                v-model="wanted.past"
                name="past"
                :label="$t('quote_drafts:past')"
                :errors="{}"
                :options="[
                    { value: '', text: $t('quote_drafts:no_past') },
                    ...past,
                ]"
            />
            <p v-if="error" class="text-sm text-destructive" role="alert">
                {{ error }}
            </p>
            <p v-if="note" class="text-sm" role="status">{{ note }}</p>
            <Button
                type="button"
                variant="secondary"
                :disabled="busy || (!wanted.request.trim() && !wanted.past)"
                data-test="ask-draft"
                @click="ask"
                >{{
                    busy ? $t('quote_drafts:busy') : $t('quote_drafts:ask')
                }}</Button
            >
        </div>
    </details>
</template>
