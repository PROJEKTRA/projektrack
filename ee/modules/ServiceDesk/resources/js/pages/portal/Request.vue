<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import PortalController from '@/actions/Modules/ServiceDesk/Http/PortalController';
import RatingController from '@/actions/Modules/ServiceDesk/Http/RatingController';
import TextareaField from '@/components/TextareaField.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import ClosedNote from '../../components/ClosedNote.vue';
import FilesField from '../../components/FilesField.vue';
import HeldBack from '../../components/HeldBack.vue';
import PublicBadge from '../../components/PublicBadge.vue';
import QuotedText from '../../components/QuotedText.vue';
import RateForm from '../../components/RateForm.vue';
import type { HeldFile } from '../../types';

/** One request with everything both sides wrote (S-1895). */
const props = defineProps<{
    /** Nothing new can be sent (S-1998). */
    closed: boolean;
    request: {
        number: number;
        label: string;
        subject: string;
        status: string;
        arrived_at: string;
        entered: boolean;
        company: string;
        kind: string | null;
        requester: string;
        /** The customer said so, and the team has something to do before it closes. */
        said_solved: boolean;
        /** Only for the account that was asked (S-1906). */
        rating: {
            score: number | null;
            comment: string | null;
            until: string;
        } | null;
        can: { solved: boolean; again: boolean; new: boolean };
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

const busy = ref(false);

function solved(): void {
    router.post(
        PortalController.solved.url(props.request.number),
        {},
        {
            preserveScroll: true,
            onStart: () => (busy.value = true),
            onFinish: () => (busy.value = false),
        },
    );
}

const again = useForm({ body: '', key: crypto.randomUUID() });

function open(): void {
    again.post(PortalController.again.url(props.request.number), {
        preserveScroll: true,
        onSuccess: () => {
            again.reset();
            again.key = crypto.randomUUID();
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
            <template v-if="request.entered">
                · {{ $t('servicedesk:portal.entered') }}
            </template>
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

    <section
        v-if="request.said_solved || request.can.again || request.can.new"
        class="space-y-3 rounded-lg border p-4"
        data-test="closed"
    >
        <p v-if="request.said_solved" class="text-sm">
            {{ $t('servicedesk:portal.said_solved') }}
        </p>
        <template v-if="request.can.new">
            <p class="text-sm">{{ $t('servicedesk:portal.too_late') }}</p>
            <Button as-child variant="outline"
                ><Link
                    :href="
                        PortalController.create.url({
                            query: { about: request.number },
                        })
                    "
                    data-test="about"
                    >{{ $t('servicedesk:portal.about_new') }}</Link
                ></Button
            >
        </template>
        <form
            v-else-if="request.can.again"
            class="space-y-3"
            data-test="again-form"
            @submit.prevent="open"
        >
            <TextareaField
                v-model="again.body"
                name="again"
                :label="$t('servicedesk:portal.again_text')"
                :rows="2"
                :maxlength="10000"
                :errors="{ again: again.errors.body }"
            />
            <Button
                type="submit"
                variant="outline"
                :disabled="again.processing || again.body.trim() === ''"
                >{{ $t('servicedesk:portal.again') }}</Button
            >
        </form>
    </section>

    <section
        v-if="request.rating"
        class="space-y-3 rounded-lg border p-4 text-sm"
        :aria-label="$t('servicedesk:portal.rating.text')"
        data-test="rating"
    >
        <p v-if="request.rating.score" role="status">
            {{
                $t('servicedesk:portal.rating.given', {
                    score: request.rating.score,
                    until: formatDateTime(request.rating.until),
                })
            }}
        </p>
        <RateForm
            :to="RatingController.rate.url(request.number)"
            :score="request.rating.score"
            :comment="request.rating.comment"
            :words="{
                text: $t('servicedesk:portal.rating.text'),
                comment: $t('servicedesk:portal.rating.comment'),
                send: $t('servicedesk:portal.rating.send'),
                scores: [5, 4, 3, 2, 1].map((n) =>
                    $t(`servicedesk:portal.rating.score.${n}`),
                ),
            }"
        />
    </section>

    <ClosedNote v-if="closed" />
    <form
        v-else
        class="space-y-3"
        data-test="answer-form"
        @submit.prevent="send"
    >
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
        <div class="flex flex-wrap gap-3">
            <Button
                type="submit"
                :disabled="form.processing"
                data-test="send"
                >{{ $t('servicedesk:portal.send') }}</Button
            >
            <Button
                v-if="request.can.solved"
                type="button"
                variant="outline"
                :disabled="busy"
                data-test="solved"
                @click="solved"
                >{{ $t('servicedesk:portal.it_is_solved') }}</Button
            >
        </div>
    </form>
</template>
