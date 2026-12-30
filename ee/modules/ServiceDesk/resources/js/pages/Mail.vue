<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import MailsController from '@/actions/Modules/ServiceDesk/Http/MailsController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import HeldBack from '../components/HeldBack.vue';
import type { HeldFile, MailRow } from '../types';

/** One mail and what a person decides on it. Its text is only text: nothing of it is loaded or can be clicked. */
const props = defineProps<{
    mail: MailRow & {
        body: string;
        sender_check: string | null;
        domain: string | null;
        request: string | null;
        removed_on: string | null;
        held_back: HeldFile[];
        files: { id: string; name: string; bytes: number; scanned: boolean }[];
        /** Names of contacts with this address. */
        known: string[];
        candidates: {
            company_id: string;
            company: string;
            contact_id: string;
            name: string;
        }[];
    };
    companies: { id: string; name: string }[];
    contacts?: { id: string; name: string }[];
    mayAddContact: boolean;
}>();

defineOptions({
    layout: (page: { mail: MailRow }) => ({
        breadcrumbs: [
            {
                title: t('servicedesk:module_name'),
                href: DeskController.index(),
            },
            {
                title: t('servicedesk:mail.title'),
                href: MailsController.index(),
            },
            {
                title: page.mail.subject || t('servicedesk:mail.no_subject'),
                href: MailsController.show(page.mail.id),
            },
        ],
    }),
});

const waits = computed(() => ['waiting', 'spam'].includes(props.mail.status));
const only =
    props.mail.candidates.length === 1 ? props.mail.candidates[0] : null;
const make = useForm({
    company_id: only?.company_id ?? '',
    contact_id: '',
    add_contact: false,
});
const add = useForm({ number: props.mail.request ?? '' });
const deciding = useForm({ domain: false });
// Those the address may belong to come first.
const companies = computed(() => {
    const first = props.mail.candidates.map((c) => c.company_id);

    return [
        ...props.companies.filter((c) => first.includes(c.id)),
        ...props.companies.filter((c) => !first.includes(c.id)),
    ];
});

watch(
    () => make.company_id,
    (company) => {
        make.contact_id = '';

        if (company !== '') {
            router.reload({ only: ['contacts'], data: { company } });
        }
    },
    { immediate: true },
);

function block(domain: boolean, who: string): void {
    const ask =
        domain || props.mail.known.length === 0
            ? t('servicedesk:mail.block_confirm', { who })
            : t('servicedesk:mail.block_known', {
                  who,
                  name: props.mail.known.join(', '),
              });

    if (window.confirm(ask)) {
        deciding
            .transform(() => ({ domain }))
            .post(MailsController.block.url(props.mail.id));
    }
}
</script>

<template>
    <Head :title="mail.subject || $t('servicedesk:mail.no_subject')" />

    <div class="max-w-4xl space-y-6 px-4 py-6">
        <Heading :title="mail.subject || $t('servicedesk:mail.no_subject')" />

        <section class="space-y-2 rounded-lg border p-4 text-sm">
            <p>
                <bdi v-if="mail.sender" class="font-medium">{{
                    mail.sender
                }}</bdi>
                <bdi class="ms-2 break-all" data-test="mail-from">{{
                    mail.email ?? $t('servicedesk:mail.no_sender')
                }}</bdi>
            </p>
            <p class="text-muted-foreground">
                <bdi>{{ formatDateTime(mail.arrived_at) }}</bdi>
                <template v-if="mail.mailbox">
                    · <bdi>{{ mail.mailbox }}</bdi></template
                >
            </p>
            <p
                :class="
                    mail.reason === 'check'
                        ? 'rounded-lg border border-destructive p-3'
                        : ''
                "
                :role="mail.reason === 'check' ? 'alert' : 'note'"
                data-test="mail-reason"
            >
                {{
                    mail.reason && waits
                        ? $t(`servicedesk:mail.reason.${mail.reason}`)
                        : $t(`servicedesk:mail.status.${mail.status}`)
                }}
                <template v-if="mail.request">
                    · <bdi>{{ mail.request }}</bdi></template
                >
            </p>
            <template v-if="waits">
                <p class="text-muted-foreground">
                    {{ $t('servicedesk:mail.claims') }}
                    <template v-if="mail.sender_check">{{
                        $t('servicedesk:mail.check', {
                            result: mail.sender_check,
                        })
                    }}</template>
                </p>
                <p v-if="mail.removed_on" class="text-muted-foreground">
                    {{
                        $t('servicedesk:mail.removed_on', {
                            date: formatDateTime(mail.removed_on),
                        })
                    }}
                </p>
            </template>
        </section>

        <section
            v-if="waits"
            class="space-y-2 rounded-lg bg-muted p-4 text-sm"
            data-test="mail-text"
        >
            <p v-if="mail.body === ''" class="italic">
                {{ $t('servicedesk:mail.no_text') }}
            </p>
            <p v-else class="break-words whitespace-pre-wrap" dir="auto">
                {{ mail.body }}
            </p>
            <ul v-if="mail.files.length > 0" class="space-y-1">
                <li
                    v-for="f in mail.files"
                    :key="f.id"
                    class="flex flex-wrap items-center gap-2"
                >
                    <a
                        class="break-all text-link underline-offset-4 hover:underline"
                        :href="
                            MailsController.file.url({
                                mail: mail.id,
                                file: f.id,
                            })
                        "
                        ><bdi>{{ f.name }}</bdi></a
                    >
                    <span class="text-muted-foreground">{{
                        $t('servicedesk:portal.file_size', {
                            kb: Math.ceil(f.bytes / 1024),
                        })
                    }}</span>
                    <Badge v-if="!f.scanned" variant="outline">{{
                        $t('servicedesk:not_scanned')
                    }}</Badge>
                </li>
            </ul>
            <HeldBack :files="mail.held_back" mailbox />
        </section>

        <template v-if="waits">
            <form
                class="space-y-4 rounded-lg border p-4"
                data-test="make-request"
                @submit.prevent="
                    make
                        .transform((d) => ({
                            ...d,
                            contact_id: d.contact_id || null,
                        }))
                        .post(MailsController.request.url(mail.id))
                "
            >
                <h2 class="font-medium">{{ $t('servicedesk:mail.make') }}</h2>
                <div class="grid gap-4 sm:grid-cols-2">
                    <SelectField
                        v-model="make.company_id"
                        name="company_id"
                        :label="$t('servicedesk:mail.company')"
                        :errors="make.errors"
                        :options="[
                            { value: '', text: $t('servicedesk:choose') },
                            ...companies.map((c) => ({
                                value: c.id,
                                text: c.name,
                            })),
                        ]"
                        required
                    />
                    <SelectField
                        v-model="make.contact_id"
                        name="contact_id"
                        :label="$t('servicedesk:mail.contact')"
                        :errors="make.errors"
                        :options="[
                            {
                                value: '',
                                text: $t('servicedesk:mail.contact_none'),
                            },
                            ...(contacts ?? []).map((c) => ({
                                value: c.id,
                                text: c.name,
                            })),
                        ]"
                    />
                </div>
                <div
                    v-if="mayAddContact && mail.email && make.contact_id === ''"
                    class="space-y-1 text-sm"
                >
                    <label class="flex items-center gap-2"
                        ><input
                            v-model="make.add_contact"
                            type="checkbox"
                            name="add_contact"
                        />{{ $t('servicedesk:mail.add_contact') }}</label
                    >
                    <p class="text-muted-foreground">
                        {{ $t('servicedesk:mail.add_contact_hint') }}
                    </p>
                </div>
                <InputError
                    :message="(make.errors as Record<string, string>).mail"
                />
                <Button
                    type="submit"
                    :disabled="make.processing || make.company_id === ''"
                    >{{ $t('servicedesk:mail.make') }}</Button
                >
            </form>

            <form
                class="space-y-4 rounded-lg border p-4"
                data-test="add-to-request"
                @submit.prevent="add.post(MailsController.message.url(mail.id))"
            >
                <h2 class="font-medium">{{ $t('servicedesk:mail.add_to') }}</h2>
                <p class="text-sm text-muted-foreground">
                    {{ $t('servicedesk:mail.add_to_hint') }}
                </p>
                <TextField
                    v-model="add.number"
                    class="max-w-xs"
                    name="number"
                    :label="$t('servicedesk:mail.number')"
                    :errors="add.errors"
                    :maxlength="20"
                    required
                />
                <InputError
                    :message="(add.errors as Record<string, string>).mail"
                />
                <Button type="submit" :disabled="add.processing">{{
                    $t('servicedesk:mail.add_to')
                }}</Button>
            </form>
        </template>

        <section
            v-if="waits || mail.status === 'unreadable'"
            class="space-y-3 rounded-lg border p-4"
        >
            <h2 class="font-medium">
                {{ $t('servicedesk:mail.not_wanted') }}
            </h2>
            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="mail.status !== 'spam'"
                    variant="outline"
                    :disabled="deciding.processing"
                    data-test="spam"
                    @click="deciding.post(MailsController.spam.url(mail.id))"
                    >{{ $t('servicedesk:mail.spam') }}</Button
                >
                <template v-if="mail.email && mail.domain">
                    <Button
                        variant="outline"
                        class="max-w-full"
                        :disabled="deciding.processing"
                        @click="block(false, mail.email)"
                        ><span class="truncate">{{
                            $t('servicedesk:mail.block_sender', {
                                who: mail.email,
                            })
                        }}</span></Button
                    >
                    <Button
                        variant="outline"
                        class="max-w-full"
                        :disabled="deciding.processing"
                        data-test="block-domain"
                        @click="block(true, mail.domain)"
                        ><span class="truncate">{{
                            $t('servicedesk:mail.block_domain', {
                                who: mail.domain,
                            })
                        }}</span></Button
                    >
                </template>
            </div>
            <InputError :message="Object.values(deciding.errors)[0]" />
        </section>
    </div>
</template>
