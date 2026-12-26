<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
/*
 * The assistant over the page (S-1861 to S-1863): what is typed becomes filled
 * forms, and nothing is changed before the person confirms them. The talk is
 * kept in the memory of the window until the person signs out.
 */
import { Link, router, usePage } from '@inertiajs/vue3';
import { ArrowUp } from '@lucide/vue';
import { computed, nextTick, reactive, ref, useId, useTemplateRef } from 'vue';
import CommandController from '@/actions/Modules/CommandWindow/Http/CommandController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { t } from '@/i18n/strings';
import { decideAi } from '@/lib/ai';
import {
    assistantOpen,
    assistantTalk,
    assistantText,
    placeOf,
} from '@/lib/assistant';
import { requestJson } from '@/lib/requestJson';
import AssistantStep from './AssistantStep.vue';
import { readyValues, stepOf } from '../talk';
import type { Answer, Done, Said, Step } from '../talk';

const page = usePage();
const talk = assistantTalk as Said[];
const field = useTemplateRef<HTMLTextAreaElement>('field');
const list = useTemplateRef<HTMLElement>('list');
const id = useId();
const refused = ref('');

const busy = computed(() => talk.some((said) => said.busy || said.saving));
const open = (said: Said): Step[] =>
    said.closed
        ? []
        : said.steps.filter((s) => s.action !== null && !s.skipped && !s.done);

/** What appears takes the focus, so it is read out. */
async function show(said: Said): Promise<void> {
    await nextTick();
    const at = list.value?.querySelector<HTMLElement>(
        `[data-said="${said.id}"]`,
    );
    at?.focus({ preventScroll: true });
    at?.scrollIntoView({ block: 'start' });
}

function discard(said: Said): void {
    if (said.answer && !said.closed) {
        said.closed = true;

        // Once something of it was done it was taken.
        if (!said.steps.some((s) => s.done)) {
            decideAi(said.answer.request, false);
        }
    }

    field.value?.focus();
}

async function ask(): Promise<void> {
    const command = assistantText.value.trim();

    if (busy.value || command === '') {
        return;
    }

    refused.value = '';
    talk.filter((said) => !said.closed).forEach(discard);
    const said = reactive<Said>({
        id: (talk.at(-1)?.id ?? 0) + 1,
        command,
        busy: true,
        message: '',
        answer: null,
        steps: [],
        saving: false,
        closed: false,
    });
    talk.push(said);
    const result = await requestJson<Answer>(
        'POST',
        CommandController.web.url(),
        { command, page: placeOf(page.url) },
    );
    said.busy = false;

    if (!result.ok) {
        // It stays in the field, to be sent again.
        talk.splice(talk.indexOf(said), 1);
        refused.value = result.message ?? t('command_window:failed');

        return;
    }

    assistantText.value = '';
    said.answer = result.data;
    said.steps = result.data.steps.map(stepOf);
    said.message = result.data.message ?? '';
    said.closed = result.data.outcome !== 'proposal';
    await show(said);
}

/** One after the other: later steps need what earlier ones make. */
async function confirm(said: Said): Promise<void> {
    if (said.saving || !said.answer) {
        return;
    }

    said.saving = true;
    const before = said.steps.some((s) => s.done);

    for (const step of said.steps) {
        if (step.action === null || step.skipped || step.done) {
            continue;
        }

        step.errors = {};
        step.failed = '';
        const ready = readyValues(step, said.steps);

        if ('waits' in ready) {
            step.failed = t('command_window:step_waits', {
                name: ready.waits?.name ?? '',
            });
            continue;
        }

        const result = await requestJson<Done>(
            'POST',
            CommandController.run.url(),
            { action: step.action, values: ready.values },
        );

        if (result.ok) {
            step.done = result.data;
            continue;
        }

        step.errors = result.errors ?? {};
        // What no field on the form is about is said below it.
        const named = step.fields.some(
            (f) =>
                step.errors[f.name] !== undefined ||
                (f.kind === 'lines' &&
                    Object.keys(step.errors).some((key) =>
                        key.startsWith(`${f.name}.`),
                    )),
        );
        step.failed = named
            ? ''
            : (result.message ?? t('command_window:failed'));
    }

    said.saving = false;
    const any = said.steps.some((s) => s.done);

    if (any && !before) {
        decideAi(said.answer.request, true);
    }

    if (open(said).length === 0) {
        said.closed = true;
    }

    // The page below shows what is new; not while a document is being edited there.
    if (any && !document.querySelector('[data-test="editor-back"]')) {
        router.reload();
    }

    await show(said);
}
</script>

<template>
    <Dialog v-model:open="assistantOpen">
        <!-- A finger beside the dialog must not throw away a filled form. -->
        <DialogContent
            class="flex max-h-[90dvh] flex-col gap-0 overflow-hidden p-0 sm:max-w-2xl"
            data-test="assistant-dialog"
            @interact-outside="(event: Event) => event.preventDefault()"
            @open-auto-focus="
                (event: Event) => {
                    event.preventDefault();
                    field?.focus();
                }
            "
        >
            <DialogHeader class="border-b p-4 pe-12">
                <DialogTitle>{{ $t('command_window:title') }}</DialogTitle>
                <DialogDescription>{{
                    $t('command_window:description')
                }}</DialogDescription>
            </DialogHeader>

            <div
                ref="list"
                class="min-h-0 flex-1 space-y-6 overflow-y-auto p-4"
                aria-live="polite"
            >
                <p
                    v-if="talk.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    {{ $t('command_window:examples') }}
                </p>
                <div
                    v-for="said in talk"
                    :key="said.id"
                    :data-said="said.id"
                    tabindex="-1"
                    class="space-y-3 outline-none"
                    data-test="assistant-said"
                >
                    <p
                        dir="auto"
                        class="ms-auto w-fit max-w-[85%] rounded-lg bg-muted px-3 py-2 text-sm whitespace-pre-line"
                    >
                        {{ said.command }}
                    </p>
                    <p v-if="said.busy" class="text-sm text-muted-foreground">
                        {{ $t('command_window:busy') }}
                    </p>
                    <p
                        v-if="said.message"
                        class="text-sm"
                        data-test="assistant-message"
                    >
                        {{ said.message }}
                    </p>
                    <form
                        v-if="said.steps.length > 0"
                        class="space-y-3"
                        @submit.prevent="confirm(said)"
                    >
                        <AssistantStep
                            v-for="(_, i) in said.steps"
                            :key="i"
                            v-model="said.steps[i]"
                            :steps="said.steps"
                            :closed="said.closed"
                            :several="said.steps.length > 1"
                            @open="assistantOpen = false"
                        />
                        <p v-if="said.answer?.more" class="text-sm">
                            {{ $t('command_window:more') }}
                        </p>
                        <div v-if="!said.closed" class="flex flex-wrap gap-2">
                            <Button
                                class="h-10"
                                :disabled="
                                    said.saving || open(said).length === 0
                                "
                                data-test="assistant-confirm"
                                >{{
                                    open(said).length > 1
                                        ? $t('command_window:confirm_all', {
                                              count: open(said).length,
                                          })
                                        : $t('command_window:confirm')
                                }}</Button
                            >
                            <Button
                                type="button"
                                variant="outline"
                                class="h-10"
                                :disabled="said.saving"
                                data-test="assistant-discard"
                                @click="discard(said)"
                                >{{ $t('command_window:cancel') }}</Button
                            >
                        </div>
                    </form>
                    <p v-if="said.answer?.link" class="text-sm">
                        <Link
                            :href="said.answer.link.url"
                            class="underline"
                            data-test="assistant-link"
                            @click="assistantOpen = false"
                            >{{
                                $t('command_window:on_page', {
                                    page: said.answer.link.text,
                                })
                            }}</Link
                        >
                    </p>
                </div>
            </div>

            <form class="space-y-2 border-t p-4" @submit.prevent="ask">
                <label :for="id" class="text-sm font-medium">{{
                    $t('command_window:command')
                }}</label>
                <div class="flex items-end gap-2">
                    <textarea
                        :id="id"
                        ref="field"
                        v-model="assistantText"
                        name="command"
                        rows="2"
                        maxlength="2000"
                        dir="auto"
                        class="min-h-10 w-full rounded-input border border-input bg-transparent px-3 py-2 text-base shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden md:text-sm"
                        :aria-describedby="`${id}-leaves`"
                        :aria-invalid="refused !== '' || undefined"
                        @keydown.enter.exact.prevent="ask"
                    ></textarea>
                    <Button
                        size="icon"
                        class="size-10 shrink-0"
                        :disabled="busy || assistantText.trim() === ''"
                        :aria-label="$t('command_window:ask')"
                        data-test="assistant-send"
                        ><ArrowUp class="size-4" aria-hidden="true"
                    /></Button>
                </div>
                <InputError :message="refused" />
                <p :id="`${id}-leaves`" class="text-xs text-muted-foreground">
                    {{ $t('command_window:leaves') }}
                </p>
            </form>
        </DialogContent>
    </Dialog>
</template>
