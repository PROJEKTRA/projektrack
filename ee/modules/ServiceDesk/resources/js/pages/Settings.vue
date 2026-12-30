<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import SettingsController from '@/actions/Modules/ServiceDesk/Http/SettingsController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextareaField from '@/components/TextareaField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import DeskStart from '../components/DeskStart.vue';
import DeskTabs from '../components/DeskTabs.vue';
import type { Start } from '../types';

/** What customers see of the company in the portal. */
const props = defineProps<{
    start: Start | null;
    settings: {
        staff_names: string;
        shows_owner: boolean;
        deputies_take: boolean;
        rules_close: boolean;
        ratings: boolean;
        rating_kinds: string[];
        welcome: Record<string, string> | [];
        ai_note: Record<string, string> | [];
        two_factor: boolean;
        reopen_days: number;
        limit_requests: number;
        limit_messages: number;
        limit_sender: number;
        limit_mails: number;
        storage: { used: number; share: number };
        workflows: {
            id: string;
            name: string;
            statuses: {
                key: string;
                name: string;
                public_status: string;
                pauses: boolean;
            }[];
        }[];
        public_statuses: string[];
    };
    locales: { value: string; label: string }[];
    /** Kinds of requests, by name. */
    kinds: { value: string; label: string }[];
    types: boolean;
    targets: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('servicedesk:module_name'),
                href: DeskController.index(),
            },
            {
                title: t('servicedesk:settings.title'),
                href: SettingsController.edit(),
            },
        ],
    }),
});

const limits = [
    'limit_requests',
    'limit_messages',
    'limit_sender',
    'limit_mails',
] as const;
const everyLocale = (given: Record<string, string> | []) =>
    Object.fromEntries(
        props.locales.map((l) => [
            l.value,
            (given as Record<string, string>)[l.value] ?? '',
        ]),
    ) as Record<string, string>;
const form = useForm({
    staff_names: props.settings.staff_names,
    shows_owner: props.settings.shows_owner,
    deputies_take: props.settings.deputies_take,
    rules_close: props.settings.rules_close,
    ratings: props.settings.ratings,
    rating_kinds: props.settings.rating_kinds,
    two_factor: props.settings.two_factor,
    reopen_days: String(props.settings.reopen_days),
    limit_requests: String(props.settings.limit_requests),
    limit_messages: String(props.settings.limit_messages),
    limit_sender: String(props.settings.limit_sender),
    limit_mails: String(props.settings.limit_mails),
    welcome: everyLocale(props.settings.welcome),
    ai_note: everyLocale(props.settings.ai_note),
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

const words = useForm({
    statuses: props.settings.workflows.flatMap((w) =>
        w.statuses.map((s) => ({
            workflow_id: w.id,
            status: s.key,
            public_status: s.public_status,
            pauses: s.pauses,
        })),
    ),
});
const word = (workflow: string, status: string) =>
    words.statuses.find(
        (s) => s.workflow_id === workflow && s.status === status,
    )!;
</script>

<template>
    <Head :title="$t('servicedesk:settings.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('servicedesk:settings.title')"
            :description="$t('servicedesk:settings.description')"
        />
        <DeskTabs
            current="settings"
            requests
            :kinds="types"
            :targets="targets"
            settings
        />
        <DeskStart v-if="start" :start="start" />

        <form
            class="max-w-2xl space-y-6"
            @submit.prevent="form.put(SettingsController.update.url())"
        >
            <SelectField
                v-model="form.staff_names"
                name="staff_names"
                :label="$t('servicedesk:settings.staff_names')"
                :errors="errors"
                :options="
                    ['team', 'first', 'full'].map((v) => ({
                        value: v,
                        text: $t(`servicedesk:settings.names.${v}`),
                    }))
                "
            />
            <div class="space-y-1 text-sm">
                <label class="flex min-h-10 items-center gap-2"
                    ><input
                        v-model="form.shows_owner"
                        type="checkbox"
                        name="shows_owner"
                        :disabled="form.staff_names === 'team'"
                    />{{ $t('servicedesk:settings.shows_owner') }}</label
                >
                <p class="text-muted-foreground">
                    {{ $t('servicedesk:settings.shows_owner_hint') }}
                </p>
            </div>
            <fieldset class="space-y-3">
                <legend class="text-sm font-medium">
                    {{ $t('servicedesk:settings.welcome') }}
                </legend>
                <p class="text-sm text-muted-foreground">
                    {{ $t('servicedesk:settings.welcome_hint') }}
                </p>
                <TextareaField
                    v-for="l in locales"
                    :key="l.value"
                    v-model="form.welcome[l.value]"
                    :name="`welcome.${l.value}`"
                    :label="l.label"
                    :rows="2"
                    :maxlength="1000"
                    :errors="errors"
                />
            </fieldset>
            <fieldset class="space-y-3" data-test="ai-note">
                <legend class="text-sm font-medium">
                    {{ $t('servicedesk:settings.ai_note') }}
                </legend>
                <p class="text-sm text-muted-foreground">
                    {{ $t('servicedesk:settings.ai_note_hint') }}
                </p>
                <TextareaField
                    v-for="l in locales"
                    :key="l.value"
                    v-model="form.ai_note[l.value]"
                    :name="`ai_note.${l.value}`"
                    :label="l.label"
                    :rows="2"
                    :maxlength="1000"
                    :errors="errors"
                />
            </fieldset>
            <TextField
                v-model="form.reopen_days"
                name="reopen_days"
                inputmode="numeric"
                required
                :label="$t('servicedesk:settings.reopen_days')"
                :hint="$t('servicedesk:settings.reopen_days_hint')"
                :errors="errors"
            />
            <label class="flex items-center gap-2 text-sm"
                ><input
                    v-model="form.two_factor"
                    type="checkbox"
                    name="two_factor"
                />{{ $t('servicedesk:settings.two_factor') }}</label
            >
            <div class="space-y-1 text-sm">
                <label class="flex min-h-10 items-center gap-2"
                    ><input
                        v-model="form.deputies_take"
                        type="checkbox"
                        name="deputies_take"
                    />{{ $t('servicedesk:settings.deputies_take') }}</label
                >
                <p class="text-muted-foreground">
                    {{ $t('servicedesk:settings.deputies_take_hint') }}
                </p>
            </div>
            <div class="space-y-1 text-sm">
                <label class="flex min-h-10 items-center gap-2"
                    ><input
                        v-model="form.rules_close"
                        type="checkbox"
                        name="rules_close"
                    />{{ $t('servicedesk:settings.rules_close') }}</label
                >
                <p class="text-muted-foreground">
                    {{ $t('servicedesk:settings.rules_close_hint') }}
                </p>
            </div>
            <div class="space-y-1 text-sm" data-test="ratings">
                <label class="flex min-h-10 items-center gap-2"
                    ><input
                        v-model="form.ratings"
                        type="checkbox"
                        name="ratings"
                    />{{ $t('servicedesk:settings.ratings') }}</label
                >
                <p class="text-muted-foreground">
                    {{ $t('servicedesk:settings.ratings_hint') }}
                </p>
                <fieldset v-if="form.ratings && kinds.length > 0">
                    <legend class="pt-2">
                        {{ $t('servicedesk:settings.rating_kinds') }}
                    </legend>
                    <div class="flex flex-wrap gap-x-6">
                        <label
                            v-for="k in kinds"
                            :key="k.value"
                            class="flex min-h-10 items-center gap-2"
                            ><input
                                v-model="form.rating_kinds"
                                type="checkbox"
                                name="rating_kinds"
                                :value="k.value"
                            /><bdi>{{ k.label }}</bdi></label
                        >
                    </div>
                </fieldset>
            </div>

            <fieldset class="space-y-3" data-test="limits">
                <legend class="text-sm font-medium">
                    {{ $t('servicedesk:settings.limits') }}
                </legend>
                <p class="text-sm text-muted-foreground">
                    {{ $t('servicedesk:settings.limits_hint') }}
                    {{
                        $t('servicedesk:settings.storage', {
                            used: settings.storage.used,
                            share: settings.storage.share,
                        })
                    }}
                </p>
                <div class="grid items-end gap-3 sm:grid-cols-2">
                    <TextField
                        v-for="l in limits"
                        :key="l"
                        v-model="form[l]"
                        :name="l"
                        inputmode="numeric"
                        required
                        :label="$t(`servicedesk:settings.${l}`)"
                        :errors="errors"
                    />
                </div>
            </fieldset>
            <Button type="submit" :disabled="form.processing">{{
                $t('servicedesk:save')
            }}</Button>
        </form>

        <form
            v-if="settings.workflows.length > 0"
            class="max-w-2xl space-y-4"
            data-test="statuses"
            @submit.prevent="words.put(SettingsController.statuses.url())"
        >
            <h2 class="font-medium">
                {{ $t('servicedesk:settings.statuses') }}
            </h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('servicedesk:settings.statuses_hint') }}
            </p>
            <fieldset
                v-for="w in settings.workflows"
                :key="w.id"
                class="space-y-3"
            >
                <legend class="text-sm font-medium">
                    <bdi>{{ w.name }}</bdi>
                </legend>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div v-for="s in w.statuses" :key="s.key" class="space-y-2">
                        <SelectField
                            v-model="word(w.id, s.key).public_status"
                            :name="`${w.id}.${s.key}`"
                            :label="s.name"
                            :errors="{}"
                            :options="
                                settings.public_statuses.map((v) => ({
                                    value: v,
                                    text: $t(`servicedesk:portal.status.${v}`),
                                }))
                            "
                        />
                        <label class="flex items-center gap-2 text-sm"
                            ><input
                                v-model="word(w.id, s.key).pauses"
                                type="checkbox"
                                :name="`${w.id}.${s.key}.pauses`"
                                :disabled="
                                    word(w.id, s.key).public_status ===
                                    'waiting'
                                "
                            />{{ $t('servicedesk:settings.pauses') }}</label
                        >
                    </div>
                </div>
            </fieldset>
            <InputError :message="Object.values(words.errors)[0]" />
            <Button type="submit" :disabled="words.processing">{{
                $t('servicedesk:save')
            }}</Button>
        </form>
    </div>
</template>
