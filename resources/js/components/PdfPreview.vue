<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';

/**
 * A PDF in a window over the page (S-1702), shown by the viewer of the browser.
 * The slot is the button that opens it. The document is fetched and put into the
 * frame as a local copy, so no response of the app may ever be framed.
 */
const props = defineProps<{ url: string; name: string }>();

const open = ref(false);
const frame = ref('');
const failed = ref(false);
// Browsers without a viewer of their own only get the download.
const viewer = navigator.pdfViewerEnabled !== false;

function drop(): void {
    URL.revokeObjectURL(frame.value);
    frame.value = '';
}

watch(open, async (isOpen) => {
    drop();
    failed.value = false;

    if (!isOpen || !viewer) {
        return;
    }

    try {
        const response = await fetch(props.url, { credentials: 'same-origin' });

        // Only exactly a PDF goes into the frame: an error or sign-in page would run as a page of this site.
        const type = response.headers
            .get('content-type')
            ?.split(';')[0]
            .trim()
            .toLowerCase();

        if (!response.ok || type !== 'application/pdf') {
            failed.value = true;

            return;
        }

        const blob = await response.blob();

        if (open.value) {
            drop();
            // Framed as a PDF, whatever the header said after the type.
            frame.value = URL.createObjectURL(
                blob.slice(0, blob.size, 'application/pdf'),
            );
        }
    } catch {
        failed.value = true;
    }
});

// Also a copy still on its way is not made once the page is left.
onBeforeUnmount(() => {
    open.value = false;
    drop();
});
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <slot />
        </DialogTrigger>
        <DialogContent
            class="flex max-h-[95dvh] flex-col gap-0 overflow-hidden p-0 sm:max-w-5xl"
        >
            <DialogHeader class="border-b py-4 ps-6 pe-12">
                <DialogTitle
                    ><bdi>{{ name }}</bdi></DialogTitle
                >
                <DialogDescription class="sr-only">{{
                    name
                }}</DialogDescription>
            </DialogHeader>
            <iframe
                v-if="frame"
                :src="frame"
                :title="name"
                class="h-[75dvh] w-full"
            />
            <p v-else class="px-6 py-8 text-sm" role="status">
                {{
                    !viewer
                        ? $t('core:preview.no_viewer')
                        : failed
                          ? $t('core:preview.failed')
                          : $t('core:preview.loading')
                }}
            </p>
            <DialogFooter class="gap-2 border-t px-6 py-4">
                <DialogClose as-child>
                    <Button type="button" variant="secondary">{{
                        $t('core:common.close')
                    }}</Button>
                </DialogClose>
                <Button as-child>
                    <a :href="url" download>{{
                        $t('core:preview.download')
                    }}</a>
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
