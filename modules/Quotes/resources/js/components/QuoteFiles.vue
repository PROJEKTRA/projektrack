<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, Trash2 } from '@lucide/vue';
import { computed } from 'vue';
import QuoteController from '@/actions/Modules/Quotes/Http/QuoteController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';

/** The files that go out with a quote; only those of a draft change (S-1835). */
const props = defineProps<{
    quoteId: string;
    files: { id: string; name: string; bytes: number; infected: boolean }[];
    /** May change them. */
    draft: boolean;
    /** Could start the next version, where they can be changed. */
    next: boolean;
}>();

const upload = useForm({ file: null as File | null });
const change = useForm({ files: [] as string[] });
const busy = computed(() => upload.processing || change.processing);
const error = computed(
    () =>
        upload.errors.file ??
        change.errors.files ??
        (change.errors as Record<string, string | undefined>).file,
);
const stay = { preserveScroll: true, preserveState: true };

function add(event: Event): void {
    const input = event.target as HTMLInputElement;
    upload.file = input.files?.[0] ?? null;
    // The same file, corrected, is a change again.
    input.value = '';

    if (upload.file) {
        change.clearErrors();
        upload.post(QuoteController.attach.url(props.quoteId), stay);
    }
}

function move(index: number, by: 1 | -1): void {
    const ids = props.files.map((f) => f.id);
    [ids[index], ids[index + by]] = [ids[index + by], ids[index]];
    upload.clearErrors();
    change.files = ids;
    change.put(QuoteController.orderFiles.url(props.quoteId), stay);
}

function remove(id: string): void {
    upload.clearErrors();
    change.delete(
        QuoteController.detach.url({ quote: props.quoteId, file: id }),
        stay,
    );
}
</script>

<template>
    <section class="space-y-2 text-sm" data-test="quote-files">
        <h2 class="font-medium">{{ $t('quotes:files.title') }}</h2>
        <ul v-if="files.length" class="divide-y rounded-lg border">
            <li
                v-for="(f, i) in files"
                :key="f.id"
                class="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-1.5"
            >
                <span class="min-w-0 grow basis-48">
                    <bdi v-if="f.infected">{{ f.name }}</bdi>
                    <a
                        v-else
                        class="text-link underline-offset-4 hover:underline"
                        :href="
                            QuoteController.attachment.url({
                                quote: quoteId,
                                file: f.id,
                            })
                        "
                        ><bdi>{{ f.name }}</bdi></a
                    >
                    <span v-if="f.infected" class="block text-destructive">{{
                        $t('quotes:files.infected')
                    }}</span>
                </span>
                <bdi class="text-muted-foreground tabular-nums">{{
                    $t('quotes:files.kb', { kb: Math.ceil(f.bytes / 1024) })
                }}</bdi>
                <span v-if="draft" class="flex">
                    <Button
                        size="icon"
                        variant="ghost"
                        :disabled="busy || i === 0"
                        :aria-label="$t('quotes:files.up', { name: f.name })"
                        :data-test="`file-up-${i}`"
                        @click="move(i, -1)"
                        ><ArrowUp class="size-4"
                    /></Button>
                    <Button
                        size="icon"
                        variant="ghost"
                        :disabled="busy || i === files.length - 1"
                        :aria-label="$t('quotes:files.down', { name: f.name })"
                        :data-test="`file-down-${i}`"
                        @click="move(i, 1)"
                        ><ArrowDown class="size-4"
                    /></Button>
                    <Button
                        size="icon"
                        variant="ghost"
                        :disabled="busy"
                        :aria-label="
                            $t('quotes:files.remove', { name: f.name })
                        "
                        :data-test="`file-remove-${i}`"
                        @click="remove(f.id)"
                        ><Trash2 class="size-4"
                    /></Button>
                </span>
            </li>
        </ul>
        <template v-if="draft">
            <Button
                v-if="files.length < 10"
                as-child
                size="sm"
                variant="secondary"
            >
                <label
                    class="cursor-pointer focus-within:ring-2 focus-within:ring-ring"
                    >{{ $t('quotes:files.add')
                    }}<input
                        type="file"
                        class="sr-only"
                        accept=".pdf,.png,.jpg,.jpeg,.webp,.txt,.csv,.docx,.xlsx"
                        :disabled="busy"
                        data-test="add-file"
                        @change="add"
                /></label>
            </Button>
            <p class="text-muted-foreground">{{ $t('quotes:files.hint') }}</p>
            <InputError :message="error" />
        </template>
        <p v-else-if="next" class="text-muted-foreground">
            {{ $t('quotes:files.next_version') }}
        </p>
    </section>
</template>
