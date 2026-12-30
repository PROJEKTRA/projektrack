<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import MailsController from '@/actions/Modules/ServiceDesk/Http/MailsController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import DeskTabs from '../components/DeskTabs.vue';
import type { MailRow } from '../types';

/** Mails that wait for a person, spam, what became of the others, and whose mails are blocked. */
const props = defineProps<{
    show: 'waiting' | 'spam' | 'log' | 'blocks';
    mails: { rows: MailRow[]; page: number; pages: number; total: number };
    groups: {
        email: string;
        count: number;
        reason: string | null;
        last: string;
    }[];
    from: string;
    waiting: number;
    blocks: {
        id: string;
        who: string;
        domain: boolean;
        by: string | null;
        at: string | null;
    }[];
    may: { kinds: boolean; targets: boolean; settings: boolean };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('servicedesk:module_name'),
                href: DeskController.index(),
            },
            {
                title: t('servicedesk:mail.title'),
                href: MailsController.index(),
            },
        ],
    }),
});

const shows = ['waiting', 'spam', 'log', 'blocks'] as const;
const empty = computed(() =>
    props.show === 'blocks'
        ? props.blocks.length === 0
        : props.mails.rows.length === 0 && props.groups.length === 0,
);
const page = (n: number): string =>
    MailsController.index.url({
        query: { show: props.show, from: props.from || undefined, page: n },
    });

const remove = (g: { email: string; count: number; last: string }): void => {
    const ask = t('servicedesk:mail.group_confirm', {
        count: g.count,
        who: g.email,
    });
    if (window.confirm(ask)) {
        router.delete(MailsController.group.url(), {
            data: { email: g.email, last: g.last },
            preserveScroll: true,
        });
    }
};
</script>

<template>
    <Head :title="$t('servicedesk:mail.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('servicedesk:mail.title')"
            :description="$t('servicedesk:mail.description')"
        />
        <DeskTabs
            current="mails"
            requests
            :kinds="may.kinds"
            :targets="may.targets"
            :settings="may.settings"
        />

        <nav
            class="flex flex-wrap gap-2"
            :aria-label="$t('servicedesk:mail.title')"
        >
            <Button
                v-for="s in shows"
                :key="s"
                size="sm"
                :variant="s === show ? 'default' : 'outline'"
                as-child
                ><Link
                    :href="MailsController.index.url({ query: { show: s } })"
                    :aria-current="s === show ? 'page' : undefined"
                    :data-test="`show-${s}`"
                    >{{ $t(`servicedesk:mail.show.${s}`)
                    }}<template v-if="s === 'waiting' && waiting > 0">
                        ({{ waiting }})</template
                    ></Link
                ></Button
            >
        </nav>

        <p v-if="from" class="flex flex-wrap items-center gap-2 text-sm">
            <bdi class="break-all">{{
                $t('servicedesk:mail.from', { who: from })
            }}</bdi>
            <Link
                class="text-link underline-offset-4 hover:underline"
                :href="MailsController.index.url({ query: { show } })"
                >{{ $t('servicedesk:mail.from_all') }}</Link
            >
        </p>
        <ul
            v-if="groups.length > 0"
            class="max-w-3xl space-y-2"
            data-test="groups"
        >
            <li
                v-for="g in groups"
                :key="g.email"
                class="space-y-2 rounded-lg border p-3 text-sm"
            >
                <p class="font-medium">
                    {{ $t('servicedesk:mail.group', { count: g.count }) }}
                </p>
                <p class="text-muted-foreground">
                    <bdi class="break-all">{{ g.email }}</bdi>
                </p>
                <p v-if="g.reason">
                    {{ $t(`servicedesk:mail.reason.${g.reason}`) }}
                </p>
                <div class="flex flex-wrap gap-2">
                    <Button size="sm" variant="outline" as-child
                        ><Link
                            :href="
                                MailsController.index.url({
                                    query: { show, from: g.email },
                                })
                            "
                            :aria-label="`${$t('servicedesk:mail.group_open')}: ${g.email}`"
                            >{{ $t('servicedesk:mail.group_open') }}</Link
                        ></Button
                    >
                    <Button
                        size="sm"
                        variant="outline"
                        :aria-label="`${$t('servicedesk:mail.group_remove')}: ${g.email}`"
                        @click="remove(g)"
                        >{{ $t('servicedesk:mail.group_remove') }}</Button
                    >
                </div>
            </li>
        </ul>

        <EmptyState
            v-if="empty"
            class="max-w-3xl"
            :title="$t(`servicedesk:mail.empty.${show}`)"
        />
        <ul v-else-if="show === 'blocks'" class="max-w-3xl space-y-2">
            <li
                v-for="b in blocks"
                :key="b.id"
                class="flex flex-wrap items-center gap-2 rounded-lg border p-3 text-sm"
            >
                <bdi class="font-medium break-all">{{ b.who }}</bdi>
                <Badge v-if="b.domain" variant="outline">{{
                    $t('servicedesk:mail.domain')
                }}</Badge>
                <span class="text-muted-foreground">
                    <bdi v-if="b.by">{{ b.by }}</bdi>
                    <bdi v-if="b.at" class="ms-2">{{
                        formatDateTime(b.at)
                    }}</bdi>
                </span>
                <Button
                    size="sm"
                    variant="outline"
                    class="ms-auto"
                    :aria-label="`${$t('servicedesk:mail.unblock')}: ${b.who}`"
                    @click="
                        router.delete(MailsController.unblock.url(b.id), {
                            preserveScroll: true,
                        })
                    "
                    >{{ $t('servicedesk:mail.unblock') }}</Button
                >
            </li>
        </ul>
        <ul v-else class="max-w-3xl space-y-2" data-test="mails">
            <li
                v-for="m in mails.rows"
                :key="m.id"
                class="space-y-1 rounded-lg border p-3 text-sm"
            >
                <Link
                    class="font-medium break-words text-link underline-offset-4 hover:underline"
                    :href="MailsController.show.url(m.id)"
                    ><bdi>{{
                        m.subject || $t('servicedesk:mail.no_subject')
                    }}</bdi></Link
                >
                <p class="text-muted-foreground">
                    <bdi class="break-all">{{
                        m.email ?? $t('servicedesk:mail.no_sender')
                    }}</bdi>
                    · <bdi>{{ formatDateTime(m.arrived_at) }}</bdi>
                    <template v-if="m.mailbox">
                        · <bdi>{{ m.mailbox }}</bdi></template
                    >
                </p>
                <p>
                    {{
                        m.reason && show !== 'log'
                            ? $t(`servicedesk:mail.reason.${m.reason}`)
                            : $t(`servicedesk:mail.status.${m.status}`)
                    }}
                </p>
            </li>
        </ul>
        <nav
            v-if="show !== 'blocks' && mails.pages > 1"
            class="flex max-w-3xl justify-between gap-2"
            :aria-label="$t('servicedesk:mail.next')"
        >
            <Button v-if="mails.page > 1" size="sm" variant="outline" as-child
                ><Link :href="page(mails.page - 1)">{{
                    $t('servicedesk:mail.previous')
                }}</Link></Button
            >
            <Button
                v-if="mails.page < mails.pages"
                size="sm"
                variant="outline"
                class="ms-auto"
                as-child
                ><Link :href="page(mails.page + 1)">{{
                    $t('servicedesk:mail.next')
                }}</Link></Button
            >
        </nav>
    </div>
</template>
