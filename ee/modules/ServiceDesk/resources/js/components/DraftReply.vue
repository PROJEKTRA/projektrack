<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import TextareaField from '@/components/TextareaField.vue';
import { Button } from '@/components/ui/button';
import type { ReplyDraft } from '../draft';

/** Asks AI for a draft of the reply and shows it beside what the person wrote (S-2004). */
defineProps<{ drafting: ReplyDraft }>();
const emit = defineEmits<{ say: [text: string] }>();
</script>

<template>
    <fieldset class="space-y-3 rounded-lg border p-3" data-test="draft-reply">
        <legend class="px-1 text-sm font-medium">
            {{ $t('servicedesk:draft.title') }}
        </legend>
        <TextareaField
            :model-value="drafting.say"
            name="say"
            :rows="2"
            :maxlength="2000"
            :label="$t('servicedesk:draft.say')"
            :errors="{}"
            @update:model-value="emit('say', String($event ?? ''))"
        />
        <p class="text-sm text-muted-foreground">
            {{ $t('servicedesk:draft.say_hint') }}
        </p>
        <Button
            type="button"
            size="sm"
            variant="secondary"
            :disabled="drafting.busy || drafting.say.trim() === ''"
            data-test="ask-draft"
            @click="drafting.ask"
            >{{
                drafting.busy
                    ? $t('servicedesk:draft.busy')
                    : $t('servicedesk:draft.ask')
            }}</Button
        >
        <p v-if="drafting.error" class="text-sm text-destructive" role="alert">
            {{ drafting.error }}
        </p>
        <p
            v-if="drafting.used.length > 0"
            class="text-sm font-medium"
            role="status"
        >
            {{ $t('servicedesk:draft.mark') }}
        </p>
        <template v-if="drafting.draft">
            <div
                v-if="!drafting.used.includes(drafting.draft.request)"
                class="space-y-2"
                role="status"
            >
                <p class="text-sm">{{ $t('servicedesk:draft.below') }}</p>
                <p
                    class="rounded-lg bg-muted p-3 text-sm break-words whitespace-pre-wrap"
                    dir="auto"
                    data-test="draft-below"
                >
                    {{ drafting.draft.text }}
                </p>
                <div class="flex flex-wrap gap-2">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        @click="drafting.take"
                        >{{ $t('servicedesk:draft.take') }}</Button
                    >
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        @click="drafting.drop"
                        >{{ $t('servicedesk:draft.drop') }}</Button
                    >
                </div>
            </div>
            <details class="text-sm">
                <summary class="cursor-pointer">
                    {{
                        $t('servicedesk:draft.sent', {
                            provider: drafting.draft.provider,
                        })
                    }}
                </summary>
                <p class="mt-2 text-muted-foreground">
                    {{ $t('servicedesk:draft.sent_hint') }}
                </p>
                <p class="mt-2 break-words whitespace-pre-wrap" dir="auto">
                    {{ drafting.draft.sent }}
                </p>
            </details>
        </template>
    </fieldset>
</template>
