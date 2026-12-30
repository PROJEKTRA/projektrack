<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import PortalController from '@/actions/Modules/ServiceDesk/Http/PortalController';
import { Button } from '@/components/ui/button';

/** Help for who never saw the program (S-1988): how to write, follow and stop mails, nothing of how staff work. */
const props = defineProps<{
    /** Whether the company also takes requests by mail. */
    mail: boolean;
    /** Days in which a closed request can be opened again; 0 for never. */
    reopen: number;
}>();

const topics = [
    'write',
    ...(props.mail ? ['mail'] : []),
    'follow',
    'answer',
    'solved',
    'stop',
    'language',
];
</script>

<template>
    <Head :title="$t('servicedesk:portal.help.title')" />

    <h1 class="text-xl font-semibold">
        {{ $t('servicedesk:portal.help.title') }}
    </h1>
    <p>{{ $t('servicedesk:portal.help.intro') }}</p>
    <div class="space-y-6" data-test="portal-help">
        <section v-for="topic in topics" :key="topic" class="space-y-1">
            <h2 class="font-medium">
                {{ $t(`servicedesk:portal.help.${topic}`) }}
            </h2>
            <p class="max-w-prose">
                {{ $t(`servicedesk:portal.help.${topic}_text`) }}
            </p>
            <p v-if="topic === 'solved'" class="max-w-prose">
                {{
                    reopen > 0
                        ? $t('servicedesk:portal.help.again_text', {
                              days: reopen,
                          })
                        : $t('servicedesk:portal.help.closed_text')
                }}
            </p>
        </section>
    </div>
    <Button as-child
        ><Link :href="PortalController.create.url()">{{
            $t('servicedesk:portal.nav.new')
        }}</Link></Button
    >
</template>
