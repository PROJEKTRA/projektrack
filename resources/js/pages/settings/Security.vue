<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Form, Head, router } from '@inertiajs/vue3';
import { Monitor, Smartphone } from '@lucide/vue';
import { ref } from 'vue';
import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
import SessionController from '@/actions/App/Http/Controllers/Settings/SessionController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { edit } from '@/routes/security';
import type { Props as ManageTwoFactorProps } from '@/components/ManageTwoFactor.vue';
import ManagePasskeys from '@/components/ManagePasskeys.vue';
import type { Passkey } from '@/components/ManagePasskeys.vue';
import ManageTwoFactor from '@/components/ManageTwoFactor.vue';

/** One session of the user (BL-006); `key` is a keyed hash, never the session id. */
type Session = {
    key: string;
    browser: string | null;
    os: string | null;
    ip: string | null;
    last_active_at: string;
    current: boolean;
};

// oxfmt-ignore
type Props = {
    passwordRules: string;
    /** Set when an administrator set a temporary password (QA-62). */
    passwordChangeRequired: string | null;
    /** Other sessions of the user; null when the session store cannot count them. */
    otherSessions: number | null;
    /** Every session of the user, this device first; null as above. */
    sessions: Session[] | null;
    passkeys: Passkey[];
} & ManageTwoFactorProps;

const props = defineProps<Props>();

const ending = ref<string | null>(null);

function device(session: Session): string {
    return t('core:settings.security.sessions.device', {
        browser:
            session.browser ??
            t('core:settings.security.sessions.unknown_browser'),
        os: session.os ?? t('core:settings.security.sessions.unknown_os'),
    });
}

function endSession(session: Session): void {
    ending.value = session.key;
    router.delete(SessionController.destroyOne.url(session.key), {
        preserveScroll: true,
        onFinish: () => (ending.value = null),
    });
}

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('core:settings.security.title'),
                href: edit(),
            },
        ],
    }),
});
</script>

<template>
    <Head :title="$t('core:settings.security.title')" />

    <h1 class="sr-only">{{ $t('core:settings.security.title') }}</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            :title="$t('core:settings.security.password.title')"
            :description="$t('core:settings.security.password.description')"
        />

        <p
            v-if="props.passwordChangeRequired"
            role="alert"
            class="rounded-md border border-destructive/50 p-3 text-sm text-destructive"
            data-test="password-change-required"
        >
            {{ props.passwordChangeRequired }}
        </p>

        <Form
            v-slot="{ errors, processing }"
            v-bind="SecurityController.update.form()"
            :options="{
                preserveScroll: true,
            }"
            reset-on-success
            :reset-on-error="[
                'password',
                'password_confirmation',
                'current_password',
            ]"
            class="space-y-6"
        >
            <div class="grid gap-2">
                <Label for="current_password">{{
                    $t('core:settings.security.password.current_label')
                }}</Label>
                <PasswordInput
                    id="current_password"
                    name="current_password"
                    class="mt-1 block w-full"
                    autocomplete="current-password"
                    :placeholder="
                        $t(
                            'core:settings.security.password.current_placeholder',
                        )
                    "
                />
                <InputError :message="errors.current_password" />
            </div>

            <div class="grid gap-2">
                <Label for="password">{{
                    $t('core:settings.security.password.new_label')
                }}</Label>
                <PasswordInput
                    id="password"
                    name="password"
                    class="mt-1 block w-full"
                    autocomplete="new-password"
                    :placeholder="
                        $t('core:settings.security.password.new_placeholder')
                    "
                    :passwordrules="props.passwordRules"
                />
                <InputError :message="errors.password" />
            </div>

            <div class="grid gap-2">
                <Label for="password_confirmation">{{
                    $t('core:settings.security.password.confirmation_label')
                }}</Label>
                <PasswordInput
                    id="password_confirmation"
                    name="password_confirmation"
                    class="mt-1 block w-full"
                    autocomplete="new-password"
                    :placeholder="
                        $t(
                            'core:settings.security.password.confirmation_placeholder',
                        )
                    "
                    :passwordrules="props.passwordRules"
                />
                <InputError :message="errors.password_confirmation" />
            </div>

            <div class="flex items-center gap-4">
                <Button
                    :disabled="processing"
                    data-test="update-password-button"
                >
                    {{ $t('core:common.save') }}
                </Button>
            </div>
        </Form>
    </div>

    <ManageTwoFactor
        :can-manage-two-factor="canManageTwoFactor"
        :requires-confirmation="requiresConfirmation"
        :two-factor-enabled="twoFactorEnabled"
        :two-factor-required="twoFactorRequired"
        :two-factor-notices="twoFactorNotices"
    />

    <!-- An account of a customer has the password and the second factor only (S-1970). -->
    <ManagePasskeys v-if="!$page.props.portal" :passkeys="passkeys" />

    <div v-if="!$page.props.portal" class="space-y-6">
        <Heading
            variant="small"
            :title="$t('core:settings.security.sessions.title')"
            :description="$t('core:settings.security.sessions.description')"
        />

        <p
            v-if="otherSessions !== null"
            class="text-sm text-muted-foreground"
            data-test="other-sessions-count"
        >
            {{
                $t('core:settings.security.sessions.count', {
                    count: otherSessions,
                })
            }}
        </p>

        <ul
            v-if="sessions !== null"
            class="divide-y rounded-lg border"
            :aria-label="$t('core:settings.security.sessions.list')"
            data-test="session-list"
        >
            <li
                v-for="session in sessions"
                :key="session.key"
                class="flex items-center gap-3 px-4 py-3"
                data-test="session"
            >
                <component
                    :is="
                        session.os === 'iOS' || session.os === 'Android'
                            ? Smartphone
                            : Monitor
                    "
                    class="size-5 shrink-0 text-muted-foreground"
                    aria-hidden="true"
                />
                <div class="min-w-0 flex-1 space-y-0.5">
                    <p
                        class="flex flex-wrap items-center gap-2 text-sm font-medium"
                    >
                        {{ device(session) }}
                        <Badge v-if="session.current" variant="secondary">{{
                            $t('core:settings.security.sessions.this_device')
                        }}</Badge>
                    </p>
                    <p class="text-sm text-muted-foreground tabular-nums">
                        <bdi v-if="session.ip" dir="ltr">{{
                            session.ip
                        }}</bdi><span v-if="session.ip" aria-hidden="true">
                            &middot; </span
                        >{{
                            $t('core:settings.security.sessions.last_active', {
                                date: formatDateTime(session.last_active_at),
                            })
                        }}
                    </p>
                </div>
                <Button
                    v-if="!session.current"
                    size="sm"
                    variant="ghost"
                    :disabled="ending !== null"
                    :aria-label="
                        $t('core:settings.security.sessions.end_label', {
                            device: device(session),
                        })
                    "
                    data-test="end-session-button"
                    @click="endSession(session)"
                    >{{ $t('core:settings.security.sessions.end') }}</Button
                >
            </li>
        </ul>

        <Form
            v-slot="{ processing }"
            v-bind="SessionController.destroy.form()"
            :options="{ preserveScroll: true }"
        >
            <Button
                variant="outline"
                :disabled="processing"
                data-test="end-other-sessions-button"
            >
                {{ $t('core:settings.security.sessions.submit') }}
            </Button>
        </Form>
    </div>
</template>
