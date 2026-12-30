<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import AppLogo from '@/components/AppLogo.vue';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import LegalLinks from '@/components/LegalLinks.vue';
import { home } from '@/routes';

const {
    title = '',
    description = '',
    branded = false,
    linked = true,
} = defineProps<{
    title?: string;
    description?: string;
    branded?: boolean;
    /** Whether the mark leads to the start page; there is none before a workspace exists. */
    linked?: boolean;
}>();
</script>

<template>
    <main
        class="flex min-h-svh flex-col items-center justify-center gap-6 bg-background p-6 md:p-10"
    >
        <div class="w-full max-w-sm">
            <div class="flex flex-col gap-8">
                <div class="flex flex-col items-center gap-4">
                    <component
                        :is="linked ? Link : 'div'"
                        :href="linked ? home() : undefined"
                        class="flex flex-col items-center gap-2 font-medium"
                    >
                        <div v-if="branded" class="flex items-center gap-2">
                            <AppLogo />
                        </div>
                        <div
                            v-else
                            class="mb-1 flex h-9 w-9 items-center justify-center rounded-md"
                        >
                            <AppLogoIcon
                                class="size-9 fill-current text-foreground"
                            />
                        </div>
                        <span v-if="!branded" class="sr-only">{{
                            $page.props.name || $t('core:auth.login.page_title')
                        }}</span>
                    </component>
                    <div class="space-y-2 text-center">
                        <h1 class="text-xl font-medium">{{ title }}</h1>
                        <p class="text-center text-sm text-muted-foreground">
                            {{ description }}
                        </p>
                    </div>
                </div>
                <slot />
                <LegalLinks />
            </div>
        </div>
    </main>
</template>
