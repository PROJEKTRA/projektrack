<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import PortalController from '@/actions/Modules/ServiceDesk/Http/PortalController';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { edit as security } from '@/routes/security';
import ClosedNote from '../../components/ClosedNote.vue';
import PortalQuestion from '../../components/PortalQuestion.vue';
import PublicBadge from '../../components/PublicBadge.vue';
import type { PortalQuestion as Question } from '../../types';

/** What a customer asked, the open requests first (S-1895). */
const props = defineProps<{
    /** Nothing new can be sent (S-1998). */
    closed: boolean;
    /** What the company asks this person, from another module (S-2000). */
    questions: Question[];
    welcome: string;
    /** Until the person has set one up or said no. */
    offerSecondStep: boolean;
    /** Null for who sees only the own requests: there is nothing to choose. */
    show: 'all' | 'mine' | null;
    severalCompanies: boolean;
    /** Who is in charge of them, when the company shows it. */
    owners: { company: string; name: string }[];
    hasCompany: boolean;
    requests: {
        number: number;
        label: string;
        subject: string;
        status: string;
        arrived_at: string;
        entered: boolean;
        company: string;
        kind: string | null;
        requester: string;
    }[];
    /** What was searched for. */
    find: string;
    page: number;
    pages: number;
    news: { id: string; text: string; url: string | null; at: string }[];
}>();

const word = ref(props.find);
const to = (show: string | null, page: number) =>
    PortalController.index.url({
        query: {
            ...(show ? { show } : {}),
            ...(props.find ? { q: props.find } : {}),
            page,
        },
    });

const later = () =>
    router.post(
        PortalController.declineSecondStep.url(),
        {},
        { preserveScroll: true },
    );
</script>

<template>
    <Head :title="$t('servicedesk:portal.nav.requests')" />

    <p class="break-words whitespace-pre-wrap" dir="auto" data-test="welcome">
        {{ welcome || $t('servicedesk:portal.welcome') }}
    </p>
    <p v-for="o in owners" :key="o.company" class="text-sm" data-test="owner">
        {{ $t('servicedesk:portal.owner') }}: <bdi>{{ o.name }}</bdi>
        <template v-if="severalCompanies"
            >(<bdi>{{ o.company }}</bdi
            >)</template
        >
    </p>

    <section
        v-if="questions.length > 0"
        class="space-y-3 rounded-lg border border-primary/40 p-4"
        :aria-label="$t('servicedesk:portal.questions.title')"
        data-test="questions"
    >
        <h2 class="font-medium">
            {{ $t('servicedesk:portal.questions.title') }}
        </h2>
        <ul class="divide-y">
            <li v-for="q in questions" :key="q.seen + q.id" class="py-3">
                <PortalQuestion :question="q" />
            </li>
        </ul>
    </section>

    <section
        v-if="offerSecondStep"
        class="space-y-3 rounded-lg border p-4 text-sm"
        :aria-label="$t('servicedesk:portal.second_step.title')"
        data-test="second-step"
    >
        <h2 class="font-medium">
            {{ $t('servicedesk:portal.second_step.title') }}
        </h2>
        <p>{{ $t('servicedesk:portal.second_step.text') }}</p>
        <div class="flex flex-wrap gap-2">
            <Button as-child size="sm"
                ><Link :href="security.url()" data-test="second-step-set-up">{{
                    $t('servicedesk:portal.second_step.set_up')
                }}</Link></Button
            >
            <Button
                size="sm"
                variant="outline"
                data-test="second-step-later"
                @click="later"
                >{{ $t('servicedesk:portal.second_step.later') }}</Button
            >
        </div>
    </section>

    <section
        v-if="news.length > 0"
        class="space-y-2 rounded-lg border border-primary/40 p-4 text-sm"
        :aria-label="$t('servicedesk:portal.news.title')"
        data-test="news"
    >
        <h2 class="font-medium">{{ $t('servicedesk:portal.news.title') }}</h2>
        <ul class="space-y-1">
            <li v-for="n in news" :key="n.id">
                <Link
                    v-if="n.url"
                    :href="n.url"
                    class="text-link underline-offset-4 hover:underline"
                    >{{ n.text }}</Link
                >
                <span class="text-muted-foreground">
                    · <bdi>{{ formatDateTime(n.at) }}</bdi></span
                >
            </li>
        </ul>
    </section>

    <section class="space-y-4">
        <div class="flex flex-wrap items-center gap-3">
            <h1 class="text-xl font-semibold">
                {{ $t('servicedesk:portal.nav.requests') }}
            </h1>
            <template v-if="show">
                <Button
                    v-for="s in ['all', 'mine']"
                    :key="s"
                    as-child
                    size="sm"
                    :variant="s === show ? 'secondary' : 'outline'"
                    ><Link
                        :href="to(s, 1)"
                        :aria-current="s === show ? 'true' : undefined"
                        >{{ $t(`servicedesk:portal.show.${s}`) }}</Link
                    ></Button
                >
            </template>
            <Button v-if="hasCompany && !closed" as-child class="ms-auto"
                ><Link
                    :href="PortalController.create.url()"
                    data-test="new-request"
                    >{{ $t('servicedesk:portal.nav.new') }}</Link
                ></Button
            >
        </div>
        <ClosedNote v-if="closed" />
        <form
            v-if="requests.length > 0 || find"
            class="flex flex-wrap items-end gap-2"
            role="search"
            data-test="find"
            @submit.prevent="
                router.get(PortalController.index.url(), {
                    ...(show ? { show } : {}),
                    ...(word ? { q: word } : {}),
                })
            "
        >
            <TextField
                v-model="word"
                class="min-w-60 flex-1"
                name="q"
                type="search"
                :maxlength="100"
                :label="$t('servicedesk:portal.find')"
                :errors="{}"
            />
            <Button type="submit" variant="outline">{{
                $t('servicedesk:portal.find_go')
            }}</Button>
            <Button v-if="find" as-child variant="ghost"
                ><Link :href="PortalController.index.url()">{{
                    $t('servicedesk:portal.find_all')
                }}</Link></Button
            >
        </form>
        <p v-if="requests.length === 0" data-test="empty">
            {{
                find
                    ? $t('servicedesk:portal.find_nothing')
                    : hasCompany
                      ? $t('servicedesk:portal.empty')
                      : $t('servicedesk:portal.no_company')
            }}
        </p>
        <ul v-else class="divide-y rounded-lg border">
            <li v-for="r in requests" :key="r.number">
                <Link
                    class="flex flex-wrap items-center gap-x-4 gap-y-1 p-4 hover:bg-muted/50"
                    :href="PortalController.show.url(r.number)"
                    data-test="request"
                >
                    <bdi class="text-sm text-muted-foreground">{{
                        r.label
                    }}</bdi>
                    <span class="min-w-0 flex-1 basis-60 space-y-1">
                        <bdi class="block font-medium break-words">{{
                            r.subject
                        }}</bdi>
                        <span class="block text-sm text-muted-foreground">
                            <template v-if="severalCompanies"
                                ><bdi>{{ r.company }}</bdi> ·
                            </template>
                            <template v-if="show"
                                ><bdi>{{ r.requester }}</bdi> ·
                            </template>
                            <bdi>{{ formatDateTime(r.arrived_at) }}</bdi>
                            <template v-if="r.entered">
                                · {{ $t('servicedesk:portal.entered') }}
                            </template>
                        </span>
                    </span>
                    <PublicBadge :status="r.status" />
                </Link>
            </li>
        </ul>
        <nav
            v-if="pages > 1"
            class="flex items-center gap-2 text-sm"
            :aria-label="$t('servicedesk:portal.pages')"
        >
            <Button v-if="page > 1" as-child size="sm" variant="outline"
                ><Link :href="to(show, page - 1)">{{
                    $t('servicedesk:portal.back')
                }}</Link></Button
            >
            <span>{{ page }} / {{ pages }}</span>
            <Button v-if="page < pages" as-child size="sm" variant="outline"
                ><Link :href="to(show, page + 1)">{{
                    $t('servicedesk:portal.next')
                }}</Link></Button
            >
        </nav>
    </section>
</template>
