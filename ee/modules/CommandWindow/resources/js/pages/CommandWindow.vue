<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
// The address of before 0.30 stays and opens the same dialog as every other page (S-1861).
import { Head } from '@inertiajs/vue3';
import { onMounted } from 'vue';
import CommandController from '@/actions/Modules/CommandWindow/Http/CommandController';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { assistantOpen } from '@/lib/assistant';

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('command_window:title'),
                href: CommandController.index(),
            },
        ],
    }),
});

onMounted(() => (assistantOpen.value = true));
</script>

<template>
    <Head :title="$t('command_window:title')" />
    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('command_window:title')"
            :description="$t('command_window:description')"
        />
        <Button class="h-10" @click="assistantOpen = true">{{
            $t('command_window:open')
        }}</Button>
    </div>
</template>
