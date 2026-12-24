<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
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
import { xsrfToken } from '@/lib/requestJson';

/**
 * A PDF in a window over the page (S-1702), shown by the viewer of the browser.
 * The slot is the button that opens it. The document is fetched and put into the
 * frame as a local copy, so no response of the app may ever be framed.
 *
 * With a body it stands in the page instead (S-1703): the body is posted to the
 * address, and posted again shortly after it changed.
 */
const props = defineProps<{ url: string; name: string; body?: object }>();

const open = ref(false);
const frame = ref('');
const failed = ref(false);
/** Why the server refused the input, in its words. */
const reason = ref('');
// Browsers without a viewer of their own only get the download.
const viewer = navigator.pdfViewerEnabled !== false;
// Only the answer to the last question is shown.
let latest = 0;
let timer: ReturnType<typeof setTimeout> | undefined;

function drop(): void {
    URL.revokeObjectURL(frame.value);
    frame.value = '';
}

function request(): RequestInit {
    if (!props.body) {
        return { credentials: 'same-origin' };
    }

    return {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrfToken(),
        },
        body: JSON.stringify(props.body),
    };
}

// One question at a time: the server makes one unsaved preview of a person at once.
let busy = false;
let again = false;

async function load(): Promise<void> {
    if (busy) {
        again = true;

        return;
    }

    busy = true;
    await ask();
    busy = false;

    if (again) {
        again = false;
        void load();
    }
}

async function ask(): Promise<void> {
    const mine = ++latest;

    try {
        const response = await fetch(props.url, request());

        // Only exactly a PDF goes into the frame: an error or sign-in page would run as a page of this site.
        const type = response.headers
            .get('content-type')
            ?.split(';')[0]
            .trim()
            .toLowerCase();

        // Too many at once or in a minute: the same input is asked again after the wait.
        if (props.body && response.status === 429) {
            if (mine === latest) {
                clearTimeout(timer);
                timer = setTimeout(
                    load,
                    (Number(response.headers.get('retry-after')) || 2) * 1000,
                );
            }

            return;
        }

        if (!response.ok || type !== 'application/pdf') {
            const data =
                response.status === 422
                    ? ((await response.json()) as {
                          message?: string;
                          errors?: Record<string, string[]>;
                      })
                    : {};

            if (mine === latest) {
                failed.value = true;
                reason.value =
                    Object.values(data.errors ?? {})[0]?.[0] ??
                    data.message ??
                    '';
            }

            return;
        }

        const blob = await response.blob();

        if (mine === latest) {
            drop();
            failed.value = false;
            // Framed as a PDF, whatever the header said after the type.
            frame.value = URL.createObjectURL(
                blob.slice(0, blob.size, 'application/pdf'),
            );
        }
    } catch {
        if (mine === latest) {
            failed.value = true;
            reason.value = '';
        }
    }
}

watch(open, (isOpen) => {
    latest++;
    again = false;
    drop();
    failed.value = false;

    if (isOpen && viewer) {
        void load();
    }
});

onMounted(() => {
    if (props.body) {
        void load();
    }
});

watch(
    () => JSON.stringify(props.body),
    () => {
        clearTimeout(timer);
        timer = setTimeout(load, 500);
    },
);

// Also a copy still on its way is not made once the page is left.
onBeforeUnmount(() => {
    latest++;
    again = false;
    clearTimeout(timer);
    drop();
});
</script>

<template>
    <!-- The copy before stays in sight while the next one is made. -->
    <div v-if="body" class="flex h-full min-h-0 flex-col">
        <p
            v-if="failed"
            class="px-6 py-3 text-sm text-destructive"
            role="status"
        >
            {{ reason || $t('core:preview.failed') }}
        </p>
        <!-- A new frame for each copy: a new address in one frame would add to the history of the page. -->
        <iframe
            v-if="frame && viewer"
            :key="frame"
            :src="frame"
            :title="name"
            class="min-h-0 w-full flex-1"
        />
        <div v-else-if="frame" class="space-y-3 px-6 py-8 text-sm">
            <p>{{ $t('core:preview.no_viewer') }}</p>
            <Button as-child class="min-h-10">
                <a :href="frame" download="draft.pdf">{{
                    $t('core:preview.download')
                }}</a>
            </Button>
        </div>
        <p v-else-if="!failed" class="px-6 py-8 text-sm" role="status">
            {{ $t('core:preview.loading') }}
        </p>
    </div>
    <Dialog v-else v-model:open="open">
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
