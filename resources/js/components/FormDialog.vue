<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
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

/** A dialog with one form: title, fields in the slot, cancel and save. */
defineProps<{
    title: string;
    description?: string;
    save: string;
    processing: boolean;
}>();
const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{ submit: [] }>();
</script>

<template>
    <Dialog v-model:open="open">
        <!-- The title and the buttons stay, only the fields between them scroll. -->
        <DialogContent
            class="flex max-h-[90dvh] flex-col gap-0 overflow-hidden p-0 sm:max-w-2xl"
        >
            <form
                class="flex min-h-0 flex-col"
                @submit.prevent="emit('submit')"
            >
                <DialogHeader class="border-b py-4 ps-6 pe-12">
                    <DialogTitle>{{ title }}</DialogTitle>
                    <DialogDescription :class="description ? '' : 'sr-only'">{{
                        description || title
                    }}</DialogDescription>
                </DialogHeader>
                <div
                    class="grid min-h-0 gap-x-6 gap-y-5 overflow-y-auto px-6 py-5 sm:grid-cols-2"
                >
                    <slot />
                </div>
                <DialogFooter class="gap-2 border-t px-6 py-4">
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
