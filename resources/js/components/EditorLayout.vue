<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import {
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import EditorPanes from '@/components/EditorPanes.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { logout } from '@/routes';

/**
 * The editor of a document as a page (S-1742, S-1703): a bar with the way back
 * and the actions, the fields in one column and the preview beside them from
 * 1024 px, below that width as a second step. What is typed is never dropped
 * unasked. The "actions" slot holds the buttons, its first submit button saves.
 */
const props = defineProps<{
    title: string;
    /** The label of the way back, where it does not lead to a draft. */
    back?: string;
    processing: boolean;
    /** The names of the two steps: fields, preview. */
    steps: string[];
    /** Asked at the moment of leaving, so it is never out of date. */
    unsaved: () => boolean;
}>();
const emit = defineEmits<{ save: []; close: [] }>();

const second = ref(false);
const form = useTemplateRef<HTMLFormElement>('form');

const mayLeave = (): boolean =>
    !props.unsaved() || window.confirm(t('core:editor.unsaved'));

function leave(): void {
    if (mayLeave()) {
        emit('close');
    }
}

function save(): void {
    // What the server refuses is said at the fields.
    second.value = false;
    emit('save');
}

/** For an action other than "save" that needs the fields filled in. */
function check(): boolean {
    const complete = form.value?.reportValidity() ?? false;

    if (complete) {
        second.value = false;
    }

    return complete;
}

// A save that was refused goes to the first field it is about: it may be scrolled out of sight.
watch(
    () => props.processing,
    async (now, before) => {
        if (before && !now) {
            await nextTick();
            form.value
                ?.querySelector<HTMLElement>('[aria-invalid="true"]')
                ?.focus();
        }
    },
);

// Another page of the app; a save keeps the state of this one and passes.
let stop: (() => void) | undefined;

function unload(event: BeforeUnloadEvent): void {
    if (props.unsaved()) {
        event.preventDefault();
    }
}

// "Back" of the browser asks no question of its own: this runs before the router.
let returning = false;

function popped(event: PopStateEvent): void {
    if (returning) {
        returning = false;
        event.stopImmediatePropagation();
    } else if (!mayLeave()) {
        returning = true;
        event.stopImmediatePropagation();
        window.history.forward();
    }
}

onMounted(() => {
    stop = router.on('before', (event) => {
        const { visit } = event.detail;

        if (
            !visit.prefetch &&
            (!visit.preserveState || visit.url.pathname === logout.url()) &&
            !mayLeave()
        ) {
            event.preventDefault();
        }
    });
    window.addEventListener('beforeunload', unload);
    window.addEventListener('popstate', popped, { capture: true });
    // The first field in sight: one in a closed section cannot take the focus.
    Array.from(
        form.value?.querySelectorAll<HTMLElement>('input, select, textarea') ??
            [],
    )
        .find((field) => !field.closest('details:not([open])'))
        ?.focus();
});

onBeforeUnmount(() => {
    stop?.();
    window.removeEventListener('beforeunload', unload);
    window.removeEventListener('popstate', popped, { capture: true });
});
</script>

<template>
    <form ref="form" @submit.prevent="save" @keydown.esc="leave">
        <div
            class="sticky top-0 z-20 flex flex-wrap items-center gap-2 border-b bg-background px-4 py-3"
        >
            <Button
                type="button"
                variant="ghost"
                size="icon"
                class="size-10"
                :aria-label="back ?? $t('core:editor.back')"
                data-test="editor-back"
                @click="leave"
                ><ArrowLeft class="rtl:rotate-180" aria-hidden="true"
            /></Button>
            <h1 class="min-w-0 flex-1 text-lg font-medium">{{ title }}</h1>
            <slot name="actions" :check="check" />
        </div>
        <div
            :class="
                $slots.preview &&
                'lg:grid lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)] lg:items-start'
            "
        >
            <EditorPanes
                v-model:second="second"
                :steps="steps"
                steps-class="px-4"
                fields-class="mx-auto w-full max-w-2xl min-w-0 space-y-6 px-4 py-6"
                preview-class="h-[75dvh] min-w-0 lg:sticky lg:top-16 lg:h-[calc(100dvh-4rem)] lg:border-s"
            >
                <slot />
                <template v-if="$slots.preview" #preview>
                    <slot name="preview" />
                </template>
            </EditorPanes>
        </div>
    </form>
</template>
