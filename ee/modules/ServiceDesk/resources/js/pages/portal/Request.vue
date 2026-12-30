<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import PortalController from '@/actions/Modules/ServiceDesk/Http/PortalController';
import TextareaField from '@/components/TextareaField.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import FilesField from '../../components/FilesField.vue';
import HeldBack from '../../components/HeldBack.vue';
import PublicBadge from '../../components/PublicBadge.vue';
import QuotedText from '../../components/QuotedText.vue';
import type { HeldFile } from '../../types';

/** One request with everything both sides wrote (S-1895). */
const props = defineProps<{
    request: {
        number: number;
        label: string;
        subject: string;
        status: string;
        arrived_at: string;
        company: string;
        kind: string | null;
        requester: string;
        answers: { label: string; value: string }[];
        messages: {
            id: string;
            side: 'customer' | 'staff';
            author: string;
            body: string | null;
            by_mail: boolean;
            quoted: string | null;
            held_back: HeldFile[];
            removed_at: string | null;
            at: string;
            files: { id: string; name: string; bytes: number }[];
        }[];
    };
    filesLimit: number;
}>();

const form = useForm({
    body: '',
    files: [] as File[],
    key: crypto.randomUUID(),
});

function send(): void {
    form.post(PortalController.answer.url(props.request.number), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            form.reset();
            form.key = crypto.randomUUID();
        },
    });
}
</script>

<template>
    <Head :title="`${request.label} ${request.subject}`" />

    <header class="space-y-2">
        <p class="flex flex-wrap items-center gap-2 text-sm">
            <bdi class="text-muted-foreground">{{ request.label }}</bdi>
            <PublicBadge :status="request.status" />
        </p>
        <h1 class="text-xl font-semibold break-words">
            <bdi>{{ request.subject }}</bdi>
        </h1>
        <p class="text-sm text-muted-foreground">
            <bdi>{{ request.requester }}</bdi>, <bdi>{{ request.company }}</bdi>
            <template v-if="request.kind">
                · <bdi>{{ request.kind }}</bdi></template
            >
            · <bdi>{{ formatDateTime(request.arrived_at) }}</bdi>
        </p>
    </header>

    <dl v-if="request.answers.length > 0" class="space-y-2 text-sm">
        <div v-for="(a, i) in request.answers" :key="i">
            <dt class="text-muted-foreground">
                <bdi>{{ a.label }}</bdi>
            </dt>
            <dd class="break-words whitespace-pre-wrap" dir="auto">
                {{ a.value }}
            </dd>
        </div>
    </dl>

    <section class="space-y-3" :aria-label="$t('servicedesk:portal.messages')">
        <article
            v-for="m in request.messages"
            :key="m.id"
            class="space-y-1 rounded-lg p-4 text-sm"
            :class="m.side === 'staff' ? 'bg-primary/10' : 'bg-muted'"
            data-test="message"
        >
            <p class="flex flex-wrap gap-x-2 text-muted-foreground">
                <bdi class="font-medium text-foreground">{{ m.author }}</bdi>
                <bdi>{{ formatDateTime(m.at) }}</bdi>
                <span v-if="m.by_mail">{{
                    $t('servicedesk:portal.by_mail')
                }}</span>
            </p>
            <p v-if="m.removed_at" class="italic">
                {{
                    $t('servicedesk:portal.text_removed', {
                        time: formatDateTime(m.removed_at),
                    })
                }}
            </p>
            <p
                v-else-if="m.body"
                class="break-words whitespace-pre-wrap"
                dir="auto"
            >
                {{ m.body }}
            </p>
            <QuotedText :text="m.quoted" />
            <ul v-if="m.files.length > 0" class="space-y-1">
                <li v-for="f in m.files" :key="f.id">
                    <a
                        class="break-all text-link underline-offset-4 hover:underline"
                        :href="
                            PortalController.file.url({
                                number: request.number,
                                file: f.id,
                            })
                        "
                        ><bdi>{{ f.name }}</bdi></a
                    >
                    <span class="text-muted-foreground">
                        {{
                            $t('servicedesk:portal.file_size', {
                                kb: Math.ceil(f.bytes / 1024),
                            })
                        }}</span
                    >
                </li>
            </ul>
            <HeldBack :files="m.held_back" />
        </article>
    </section>

    <form class="space-y-3" data-test="answer-form" @submit.prevent="send">
        <TextareaField
            v-model="form.body"
            name="body"
            :label="$t('servicedesk:portal.answer')"
            :maxlength="10000"
            :errors="form.errors"
        />
        <FilesField
            v-model="form.files"
            :label="$t('servicedesk:portal.files_add')"
            :error="form.errors.files"
        />
        <p class="text-sm text-muted-foreground">
            {{ $t('servicedesk:portal.files_hint', { count: filesLimit }) }}
            {{ $t('servicedesk:portal.final') }}
        </p>
        <Button type="submit" :disabled="form.processing" data-test="send">{{
            $t('servicedesk:portal.send')
        }}</Button>
    </form>
</template>
