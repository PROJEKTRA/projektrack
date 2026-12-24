<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { nextTick, ref, useTemplateRef, watch } from 'vue';
import EditorPanes from '@/components/EditorPanes.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

/**
 * A dialog with one form: title, fields in the slot, cancel and save.
 * With a "preview" slot it is wide: the preview stands beside the fields from
 * 1024 px, and below that width it is a second step (S-1703).
 */
const props = defineProps<{
    title: string;
    description?: string;
    save: string;
    processing: boolean;
    /** The names of the two steps: fields, preview. */
    steps?: string[];
    /** Room for a form with two halves from 1024 px. */
    wide?: boolean;
}>();
const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{ submit: [] }>();

const second = ref(false);
watch(open, () => (second.value = false));

// A save that was refused goes to the first field it is about: it may be scrolled out of sight.
const form = useTemplateRef<HTMLFormElement>('form');
watch(
    () => props.processing,
    async (now, before) => {
        if (before && !now && open.value) {
            await nextTick();
            form.value
                ?.querySelector<HTMLElement>('[aria-invalid="true"]')
                ?.focus();
        }
    },
);

function submit(): void {
    // What the server refuses is said at the fields.
    second.value = false;
    emit('submit');
}
</script>

<template>
    <Dialog v-model:open="open">
        <!-- The title and the buttons stay, only the fields between them scroll. -->
        <!-- A finger beside the dialog must not throw away what was typed. -->
        <DialogContent
            class="flex max-h-[90dvh] flex-col gap-0 overflow-hidden p-0 sm:max-w-2xl"
            :class="[
                props.wide && 'lg:max-w-4xl',
                $slots.preview &&
                    'h-[95dvh] max-h-[95dvh] lg:max-w-[calc(100%-2rem)]',
            ]"
            @interact-outside="(event: Event) => event.preventDefault()"
        >
            <form
                ref="form"
                class="flex min-h-0 flex-col"
                :class="
                    $slots.preview &&
                    'flex-1 lg:grid lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)] lg:grid-rows-[auto_minmax(0,1fr)_auto]'
                "
                @submit.prevent="submit"
            >
                <DialogHeader class="border-b py-4 ps-6 pe-12 lg:col-span-2">
                    <DialogTitle>{{ title }}</DialogTitle>
                    <DialogDescription :class="description ? '' : 'sr-only'">{{
                        description || title
                    }}</DialogDescription>
                </DialogHeader>
                <EditorPanes
                    v-model:second="second"
                    :steps="steps"
                    steps-class="px-6"
                    :fields-class="[
                        'grid min-h-0 gap-x-6 gap-y-5 overflow-y-auto px-6 py-5 sm:grid-cols-2',
                        $slots.preview && 'flex-1 content-start',
                    ]"
                    preview-class="min-h-0 min-w-0 flex-1 lg:border-s"
                >
                    <slot />
                    <template v-if="$slots.preview" #preview>
                        <slot name="preview" />
                    </template>
                </EditorPanes>
                <DialogFooter class="gap-2 border-t px-6 py-4 lg:col-span-2">
                    <DialogClose as-child>
                        <Button type="button" variant="secondary">{{
                            $t('core:common.cancel')
                        }}</Button>
                    </DialogClose>
                    <Button
                        v-if="save"
                        type="submit"
                        :disabled="processing"
                        data-test="dialog-save"
                        >{{ save }}</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
