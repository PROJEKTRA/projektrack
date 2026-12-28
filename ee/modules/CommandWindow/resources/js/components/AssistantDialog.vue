<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
/*
 * The assistant over the page (S-1861 to S-1866): what is typed or stands in a
 * document becomes filled forms, and nothing is changed before the person confirms them. The talk is
 * kept in the memory of the window until the person signs out.
 */
import { Link, router, usePage } from '@inertiajs/vue3';
import { ArrowUp, Paperclip } from '@lucide/vue';
import {
    computed,
    markRaw,
    nextTick,
    onMounted,
    reactive,
    ref,
    useId,
    useTemplateRef,
} from 'vue';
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
    assistantDocument,
    assistantOpen,
    assistantTalk,
    assistantText,
    handedSettings,
    placeOf,
} from '@/lib/assistant';
import { requestJson } from '@/lib/requestJson';
import AssistantDocument from './AssistantDocument.vue';
import AssistantStep from './AssistantStep.vue';
import { readyValues, stepOf, whyNot } from '../talk';
import type { Answer, Done, Given, Offer, Said, Step } from '../talk';

const page = usePage();
const talk = assistantTalk as Said[];
const field = useTemplateRef<HTMLTextAreaElement>('field');
const list = useTemplateRef<HTMLElement>('list');
const id = useId();
const refused = ref('');
const offer = ref<Offer>({
    provider: null,
    pictures: null,
    words: false,
    purposes: [],
});
const given = computed(() => assistantDocument.value as Given | null);
const input = useTemplateRef<HTMLInputElement>('input');
const accept = computed(
    () =>
        '.pdf,.docx,.xlsx,.csv,.txt,.vcf,.xml' +
        (offer.value.pictures ? ',.jpg,.jpeg,.png,.webp' : ''),
);

onMounted(async () => {
    const result = await requestJson<Offer>(
        'GET',
        CommandController.purposes.url(),
    );

    if (result.ok) {
        offer.value = result.data;
    }
});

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
        said.discarded = open(said).length > 0;
        said.closed = true;

        // Once something of it was done it was taken.
        if (!said.steps.some((s) => s.done)) {
            decideAi(said.answer.request, false);
        }
    }

    field.value?.focus();
}

/** Read on the server first; nothing of it is sent yet. */
function give(files: FileList | null | undefined): void {
    const file = files?.[0];

    if (file && !busy.value && offer.value.purposes.length > 0) {
        refused.value = '';
        assistantDocument.value = reactive<Given>({
            // The same file again is a new one.
            id: (given.value?.id ?? 0) + 1,
            file: markRaw(file),
            reading: true,
            failed: '',
            read: null,
            text: '',
            purpose: '',
            request: '',
        });
    }
}

function putAway(): void {
    if (given.value?.request) {
        decideAi(given.value.request, false);
    }

    assistantDocument.value = null;
    refused.value = '';
    void nextTick(() => field.value?.focus());
}

async function ask(): Promise<void> {
    const paper = given.value;
    const words = assistantText.value.trim();

    if (busy.value || (paper ? paper.text.trim() : words) === '') {
        return;
    }

    const command = paper
        ? [
              t('command_window:document.said', { name: paper.file.name }),
              offer.value.words ? words : '',
          ]
              .filter(Boolean)
              .join('\n')
        : words;

    refused.value = '';
    const said = reactive<Said>({
        id: (talk.at(-1)?.id ?? 0) + 1,
        command,
        busy: true,
        message: '',
        answer: null,
        steps: [],
        saving: false,
        closed: false,
        discarded: false,
        receipt:
            paper && /\.(pdf|jpe?g|png|webp)$/i.test(paper.file.name)
                ? markRaw(paper.file)
                : null,
        keep: true,
    });
    talk.push(said);
    const result = await requestJson<Answer>(
        'POST',
        paper ? CommandController.document.url() : CommandController.web.url(),
        {
            ...(paper
                ? {
                      text: paper.text,
                      purpose: paper.purpose,
                      ...(offer.value.words && words !== ''
                          ? { command: words }
                          : {}),
                  }
                : { command }),
            page: placeOf(page.url),
        },
    );
    said.busy = false;

    if (!result.ok) {
        // It stays in the field, to be sent again.
        talk.splice(talk.indexOf(said), 1);
        refused.value = whyNot(result);

        return;
    }

    const proposal = result.data.outcome === 'proposal';

    // What was typed since then stays.
    if (
        (!paper || (proposal && offer.value.words)) &&
        assistantText.value.trim() === words
    ) {
        assistantText.value = '';
    }

    // One proposal at a time; the earlier one stays when nothing takes its place, and so does the document.
    if (proposal) {
        talk.filter((one) => !one.closed && one.answer).forEach(discard);

        if (paper?.request) {
            decideAi(paper.request, true);
        }

        assistantDocument.value = null;
    }

    said.answer = result.data;
    said.steps = result.data.steps.map(stepOf);
    said.message = result.data.message ?? '';
    said.closed = !proposal;
    await show(said);
}

const receiptOf = (said: Said): boolean =>
    said.receipt !== null &&
    open(said).some((step) => step.action === 'enter_expense');

/** The file goes along only as the receipt of an expense. */
function body(said: Said, action: string, values: object): object {
    if (action !== 'enter_expense' || !said.receipt || !said.keep) {
        return { action, values };
    }

    const form = new FormData();
    form.append('action', action);
    form.append('values', JSON.stringify(values));
    form.append('document', said.receipt);

    return form;
}

/** One after the other: later steps need what earlier ones make. */
async function confirm(said: Said): Promise<void> {
    if (busy.value || !said.answer) {
        return;
    }

    said.saving = true;
    const before = said.steps.some((s) => s.done);
    let leave = '';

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

        if (step.page) {
            // Saved there, with the checks and the confirmation of that page.
            handedSettings.value = ready.values;
            step.done = {
                id: '',
                text: t('command_window:document.handed'),
                url: step.page,
            };
            leave = step.page;
            continue;
        }

        const result = await requestJson<Done>(
            'POST',
            CommandController.run.url(),
            body(said, step.action, ready.values),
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
        // Without an answer, or with one that cannot be read, it may have been done.
        const told =
            result.status !== undefined &&
            result.status >= 400 &&
            result.status < 502;
        step.failed = named
            ? ''
            : told
              ? whyNot(result)
              : t('command_window:unknown');
    }

    said.saving = false;
    const any = said.steps.some((s) => s.done);

    if (any && !before) {
        decideAi(said.answer.request, true);
    }

    if (open(said).length === 0) {
        said.closed = true;
    }

    if (leave !== '') {
        assistantOpen.value = false;
        router.visit(leave);

        return;
    }

    // The page below shows what is new; not while a document is being edited there.
    if (any && !document.querySelector('[data-test="editor-back"]')) {
        router.reload();
    }

    await show(said);
    // To the field that was refused.
    list.value
        ?.querySelector<HTMLElement>(
            `[data-said="${said.id}"] [aria-invalid="true"]`,
        )
        ?.focus();
}
</script>

<template>
    <Dialog v-model:open="assistantOpen">
        <!-- A finger beside the dialog must not throw away a filled form. -->
        <DialogContent
            class="flex max-h-[90dvh] flex-col gap-0 overflow-hidden p-0 sm:max-w-2xl"
            data-test="assistant-dialog"
            @interact-outside="(event: Event) => event.preventDefault()"
            @dragover.prevent
            @drop.prevent="
                (event: DragEvent) => give(event.dataTransfer?.files)
            "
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
                    v-if="talk.length === 0 && !given"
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
                        <label
                            v-if="!said.closed && receiptOf(said)"
                            class="flex min-h-10 items-center gap-2 text-sm"
                        >
                            <input
                                v-model="said.keep"
                                type="checkbox"
                                name="keep"
                                class="size-4"
                            />
                            {{ $t('command_window:document.keep') }}
                        </label>
                        <div v-if="!said.closed" class="flex flex-wrap gap-2">
                            <Button
                                class="h-10"
                                :disabled="busy || open(said).length === 0"
                                data-test="assistant-confirm"
                                >{{
                                    open(said).length > 1
                                        ? $t('command_window:confirm_all', {
                                              count: open(said).length,
                                          })
                                        : open(said)[0]?.page
                                          ? $t(
                                                'command_window:document.to_settings',
                                            )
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
                    <p
                        v-if="said.discarded"
                        class="text-sm text-muted-foreground"
                        data-test="assistant-discarded"
                    >
                        {{ $t('command_window:discarded') }}
                    </p>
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
                <AssistantDocument
                    v-if="given"
                    :key="given.id"
                    v-model:words="assistantText"
                    :model-value="given"
                    :offer="offer"
                    :busy="busy"
                    :refused="refused"
                    @send="ask"
                    @discard="putAway"
                    @leave="
                        assistantDocument = null;
                        assistantOpen = false;
                    "
                />
            </div>

            <form
                v-if="!given"
                class="space-y-2 border-t p-4"
                @submit.prevent="ask"
            >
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
                        :aria-describedby="`${id}-leaves ${id}-full`"
                        :aria-invalid="refused !== '' || undefined"
                        @keydown.enter.exact.prevent="ask"
                    ></textarea>
                    <template v-if="offer.purposes.length > 0">
                        <Button
                            type="button"
                            size="icon"
                            variant="outline"
                            class="size-10 shrink-0"
                            :disabled="busy"
                            :aria-label="$t('command_window:document.choose')"
                            :title="$t('command_window:document.choose')"
                            :aria-describedby="`${id}-kinds`"
                            data-test="assistant-give"
                            @click="input?.click()"
                            ><Paperclip class="size-4" aria-hidden="true"
                        /></Button>
                        <input
                            ref="input"
                            type="file"
                            name="document"
                            class="hidden"
                            :accept="accept"
                            data-test="assistant-file"
                            @click="
                                ($event.target as HTMLInputElement).value = ''
                            "
                            @change="
                                give(($event.target as HTMLInputElement).files)
                            "
                        />
                    </template>
                    <Button
                        size="icon"
                        class="size-10 shrink-0"
                        :disabled="busy || assistantText.trim() === ''"
                        :aria-label="$t('command_window:ask')"
                        :title="$t('command_window:ask')"
                        data-test="assistant-send"
                        ><ArrowUp class="size-4" aria-hidden="true"
                    /></Button>
                </div>
                <InputError :message="refused" role="alert" />
                <p
                    v-if="assistantText.length >= 2000"
                    :id="`${id}-full`"
                    class="text-sm"
                >
                    {{ $t('command_window:full', { count: 2000 }) }}
                </p>
                <p :id="`${id}-leaves`" class="text-xs text-muted-foreground">
                    {{ $t('command_window:leaves') }}
                </p>
                <p
                    v-if="offer.purposes.length > 0"
                    :id="`${id}-kinds`"
                    class="text-xs text-muted-foreground"
                >
                    {{ $t('command_window:document.choose') }}:
                    {{
                        offer.pictures
                            ? $t('command_window:document.drop_pictures')
                            : $t('command_window:document.drop')
                    }}
                </p>
            </form>
        </DialogContent>
    </Dialog>
</template>
