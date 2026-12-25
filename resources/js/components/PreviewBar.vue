<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { Eye } from '@lucide/vue';
import { computed } from 'vue';
import PreviewController from '@/actions/App/Http/Controllers/Admin/PreviewController';
import { Button } from '@/components/ui/button';

// An administrator looks as a role or a person (S-1786): it says so on every page.
const preview = computed(() => usePage().props.preview ?? null);

const end = () => router.delete(PreviewController.destroy.url());
</script>

<template>
    <div
        v-if="preview"
        role="status"
        class="sticky top-0 z-30 flex flex-wrap items-center gap-x-3 gap-y-2 border-b bg-primary px-6 py-2 text-sm text-primary-foreground md:px-4 print:hidden"
        data-test="preview-bar"
    >
        <Eye class="size-4 shrink-0" aria-hidden="true" />
        <p class="min-w-0 flex-1 basis-64">
            <strong class="font-medium">{{
                $t(`core:preview.${preview.kind}`, { name: preview.name })
            }}</strong>
            {{ $t(`core:preview.${preview.kind}_hint`) }}
        </p>
        <Button
            size="sm"
            variant="secondary"
            data-test="preview-end"
            @click="end"
            >{{ $t('core:preview.end') }}</Button
        >
    </div>
</template>
