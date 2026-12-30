<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Copy } from '@lucide/vue';
import ShareController from '@/actions/Modules/Controlling/Http/ShareController';
import { Button } from '@/components/ui/button';

/** Where a person has a dashboard of somebody else, and a copy of it (S-1922). */
const props = defineProps<{ id: string; beside: boolean; first: boolean }>();

const put = (values: { beside: boolean; first: boolean }) =>
    router.put(ShareController.beside.url(props.id), values, {
        preserveScroll: true,
    });
const copy = () => router.post(ShareController.copy.url(props.id));
</script>

<template>
    <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <label class="flex items-center gap-2 text-sm pointer-coarse:min-h-10"
            ><input
                type="checkbox"
                class="size-4"
                :checked="beside"
                data-test="beside"
                @change="put({ beside: !beside, first: false })"
            />{{ $t('controlling:share.beside') }}</label
        >
        <label class="flex items-center gap-2 text-sm pointer-coarse:min-h-10"
            ><input
                type="checkbox"
                class="size-4"
                :checked="first"
                data-test="first"
                @change="put({ beside: true, first: !first })"
            />{{ $t('controlling:cards.first') }}</label
        >
        <Button type="button" variant="outline" data-test="copy" @click="copy"
            ><Copy aria-hidden="true" />{{
                $t('controlling:share.copy')
            }}</Button
        >
    </div>
</template>
