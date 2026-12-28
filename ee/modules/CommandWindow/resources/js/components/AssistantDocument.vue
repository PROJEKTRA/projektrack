<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
/*
 * A document given to the assistant (S-1864): the person sees its text, takes
 * out what nobody need see, says what it is for, and only then it is sent.
 */
import { router } from '@inertiajs/vue3';
import {
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    useId,
    useTemplateRef,
} from 'vue';
import CommandController from '@/actions/Modules/CommandWindow/Http/CommandController';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { t } from '@/i18n/strings';
import { handedFile } from '@/lib/assistant';
import { requestJson } from '@/lib/requestJson';
import { whyNot } from '../talk';
import type { Given, Offer } from '../talk';

const props = defineProps<{ offer: Offer; busy: boolean; refused: string }>();
const emit = defineEmits<{ send: []; discard: []; leave: [] }>();
const given = defineModel<Given>({ required: true });
const words = defineModel<string>('words', { required: true });
const root = useTemplateRef<HTMLElement>('root');
const id = useId();
const taking = ref(false);
const picture = ref('');
const area =
    'mt-1.5 w-full rounded-input border border-input bg-transparent px-3 py-2 text-base shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden md:text-sm';

/** Only on this device, to compare the text with; also when the dialog is opened again. */
function show(): void {
    if (given.value.read?.kind === 'picture' || given.value.request) {
        picture.value = URL.createObjectURL(given.value.file);
    }
}

onMounted(async () => {
    show();

    if (!given.value.reading) {
        return;
    }

    root.value?.focus();
    const body = new FormData();
    body.append('file', given.value.file);
    const result = await requestJson<NonNullable<Given['read']>>(
        'POST',
        CommandController.open.url(),
        body,
    );
    given.value.reading = false;

    if (!result.ok) {
        given.value.failed = whyNot(result);

        return;
    }

    given.value.read = result.data;
    given.value.text = result.data.text;

    show();

    if (props.offer.purposes.length === 1) {
        given.value.purpose = props.offer.purposes[0].value;
    }

    await first();
});
onBeforeUnmount(() => {
    if (picture.value) {
        URL.revokeObjectURL(picture.value);
    }
});

async function first(): Promise<void> {
    await nextTick();
    root.value
        ?.querySelector<HTMLElement>('select, [data-first]')
        ?.focus({ preventScroll: true });
    root.value?.scrollIntoView({ block: 'nearest' });
}

/** The picture goes to the model, and its text comes back to be compared (S-1866). */
async function look(): Promise<void> {
    if (!given.value.read || taking.value) {
        return;
    }

    taking.value = true;
    given.value.failed = '';
    const body = new FormData();
    body.append('file', given.value.file);
    const result = await requestJson<{
        request: string;
        text: string;
        cut: boolean;
    }>('POST', CommandController.picture.url(), body);
    taking.value = false;

    if (!result.ok) {
        given.value.failed = whyNot(result);

        return;
    }

    given.value.request = result.data.request;
    given.value.text = result.data.text;
    given.value.read = {
        kind: 'text',
        text: result.data.text,
        cut: result.data.cut,
        url: null,
    };
    await first();
}

/** The program reads it by itself, at the place where such files are taken in. */
function take(): void {
    const url = given.value.read?.url;

    if (!url) {
        return;
    }

    router.post(
        url,
        { file: given.value.file },
        {
            forceFormData: true,
            onStart: () => (taking.value = true),
            onSuccess: () => emit('leave'),
            onError: (errors) =>
                (given.value.failed =
                    Object.values(errors)[0] ?? t('command_window:failed')),
            onFinish: () => (taking.value = false),
        },
    );
}

function list(): void {
    const url = given.value.read?.url;

    if (url) {
        handedFile.value = given.value.file;
        router.visit(url);
        emit('leave');
    }
}
</script>

<template>
    <form
        ref="root"
        tabindex="-1"
        class="space-y-4 rounded-lg border p-4 outline-none"
        data-test="assistant-document"
        @submit.prevent="emit('send')"
    >
        <p class="text-sm font-medium break-words">
            <bdi>{{
                $t('command_window:document.said', { name: given.file.name })
            }}</bdi>
        </p>
        <p v-if="given.reading" class="text-sm text-muted-foreground">
            {{ $t('command_window:document.reading') }}
        </p>
        <InputError :message="given.failed" role="alert" />

        <img
            v-if="picture"
            :src="picture"
            :alt="given.file.name"
            class="max-h-64 max-w-full rounded-md border object-contain"
        />
        <p
            v-if="given.read?.kind === 'picture'"
            class="text-sm"
            data-test="assistant-picture"
        >
            {{
                $t('command_window:document.picture_leaves', {
                    provider: offer.pictures ?? '',
                })
            }}
        </p>
        <template v-else-if="given.read?.kind === 'exact'">
            <p class="text-sm" data-test="assistant-exact">
                {{ given.read.text }}
            </p>
            <p class="text-sm text-muted-foreground">
                {{
                    given.read.url
                        ? $t('command_window:document.exact')
                        : $t('command_window:document.exact_no')
                }}
            </p>
        </template>
        <template v-else-if="given.read">
            <div v-if="given.read.url" class="space-y-2">
                <p class="text-sm">
                    {{ $t('command_window:document.list_hint') }}
                </p>
                <Button
                    type="button"
                    variant="outline"
                    class="h-10"
                    data-first
                    data-test="assistant-list"
                    @click="list"
                    >{{ $t('command_window:document.list') }}</Button
                >
            </div>
            <SelectField
                v-model="given.purpose"
                name="purpose"
                :label="$t('command_window:document.purpose')"
                :errors="{}"
                :options="[
                    ...(offer.purposes.length === 1
                        ? []
                        : [{ value: '', text: $t('command_window:choose') }]),
                    ...offer.purposes,
                ]"
                required
            />
            <p v-if="given.request" class="text-sm">
                {{ $t('command_window:document.picture_check') }}
            </p>
            <div>
                <Label :for="`${id}-text`">{{
                    $t('command_window:document.text')
                }}</Label>
                <textarea
                    :id="`${id}-text`"
                    v-model="given.text"
                    name="text"
                    rows="8"
                    maxlength="20000"
                    :readonly="busy"
                    dir="auto"
                    required
                    :class="area"
                    :aria-describedby="`${id}-full ${id}-leaves`"
                ></textarea>
                <p
                    v-if="given.text.length >= 20000"
                    :id="`${id}-full`"
                    class="mt-1.5 text-sm"
                >
                    {{ $t('command_window:full', { count: 20000 }) }}
                </p>
                <p
                    :id="`${id}-leaves`"
                    class="mt-1.5 text-sm text-muted-foreground"
                    data-test="assistant-provider"
                >
                    {{
                        $t('command_window:document.leaves', {
                            provider: offer.provider ?? '',
                        })
                    }}
                </p>
                <p v-if="given.read.cut" class="mt-1.5 text-sm">
                    {{ $t('command_window:document.cut') }}
                </p>
            </div>
            <div v-if="offer.words">
                <Label :for="`${id}-words`">{{
                    $t('command_window:document.words')
                }}</Label>
                <textarea
                    :id="`${id}-words`"
                    v-model="words"
                    name="words"
                    rows="2"
                    maxlength="2000"
                    :readonly="busy"
                    dir="auto"
                    :class="area"
                    :aria-describedby="`${id}-words-full`"
                ></textarea>
                <p
                    v-if="words.length >= 2000"
                    :id="`${id}-words-full`"
                    class="mt-1.5 text-sm"
                >
                    {{ $t('command_window:full', { count: 2000 }) }}
                </p>
            </div>
        </template>
        <InputError :message="refused" role="alert" />
        <p
            v-if="busy || (taking && picture)"
            class="text-sm text-muted-foreground"
        >
            {{ $t('command_window:busy') }}
        </p>
        <div class="flex flex-wrap gap-2">
            <Button
                v-if="given.read?.kind === 'exact' && given.read.url"
                type="button"
                class="h-10"
                :disabled="taking"
                data-first
                data-test="assistant-take"
                @click="take"
                >{{ $t('command_window:document.take') }}</Button
            >
            <Button
                v-else-if="given.read?.kind === 'picture'"
                type="button"
                class="h-10"
                :disabled="taking"
                data-first
                data-test="assistant-look"
                @click="look"
                >{{ $t('command_window:document.picture_read') }}</Button
            >
            <Button
                v-else-if="given.read && given.read.kind !== 'exact'"
                class="h-10"
                :disabled="busy"
                data-test="assistant-fill"
                >{{ $t('command_window:document.send') }}</Button
            >
            <Button
                type="button"
                variant="outline"
                class="h-10"
                :disabled="busy || taking"
                data-test="assistant-document-discard"
                @click="emit('discard')"
                >{{ $t('command_window:cancel') }}</Button
            >
        </div>
    </form>
</template>
