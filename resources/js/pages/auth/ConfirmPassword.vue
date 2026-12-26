<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Form, Head, router, setLayoutProps, usePage } from '@inertiajs/vue3';
import PasskeyController from '@/actions/App/Http/Controllers/Auth/PasskeyController';
import InputError from '@/components/InputError.vue';
import PasskeyButton from '@/components/PasskeyButton.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { t } from '@/i18n/strings';
import { dashboard } from '@/routes';
import { store } from '@/routes/password/confirm';

// Users with two-factor authentication confirm with a code, never with the password (SEC-57).
const props = defineProps<{ acceptsCode?: boolean; passkey?: boolean }>();

defineOptions({
    layout: () => ({
        title: t('core:auth.confirm_password.title'),
        description: t('core:auth.confirm_password.description'),
        branded: true,
    }),
});

const page = usePage();

function withPasskey(credential: Record<string, unknown>): void {
    router.post(PasskeyController.confirm.url(), {
        credential: credential as never,
    });
}

// Leave the gate the way one came in; with no page before it, the dashboard.
function back(): void {
    if (window.history.length > 1) {
        window.history.back();

        return;
    }

    router.visit(dashboard());
}

if (props.acceptsCode) {
    setLayoutProps({
        title: t('core:auth.confirm_password.code_title'),
        description: t('core:auth.confirm_password.code_description'),
        branded: true,
    });
}
</script>

<template>
    <Head
        :title="
            props.acceptsCode
                ? $t('core:auth.confirm_password.code_title')
                : $t('core:auth.confirm_password.title')
        "
    />

    <Form
        v-slot="{ errors, processing }"
        v-bind="store.form()"
        reset-on-success
    >
        <div class="space-y-6">
            <div v-if="props.acceptsCode" class="grid gap-2">
                <Label for="confirm-code">{{
                    $t('core:auth.confirm_password.code_label')
                }}</Label>
                <Input
                    id="confirm-code"
                    name="password"
                    dir="ltr"
                    class="mt-1 block w-full"
                    required
                    autocomplete="one-time-code"
                    autofocus
                />

                <InputError :message="errors.password" />
            </div>

            <div v-else class="grid gap-2">
                <Label for="password">{{
                    $t('core:auth.confirm_password.password_label')
                }}</Label>
                <PasswordInput
                    id="password"
                    name="password"
                    class="mt-1 block w-full"
                    required
                    autocomplete="current-password"
                    autofocus
                />

                <InputError :message="errors.password" />
            </div>

            <div class="grid gap-2">
                <Button
                    class="w-full"
                    :disabled="processing"
                    data-test="confirm-password-button"
                >
                    <Spinner v-if="processing" />
                    {{
                        props.acceptsCode
                            ? $t('core:auth.confirm_password.code_submit')
                            : $t('core:auth.confirm_password.submit')
                    }}
                </Button>
                <PasskeyButton
                    v-if="props.passkey"
                    :question="PasskeyController.confirmOptions.url()"
                    :label="$t('core:passkeys.confirm')"
                    :error="page.props.errors.credential"
                    :disabled="processing"
                    @answer="withPasskey"
                />
                <Button
                    type="button"
                    variant="ghost"
                    class="w-full"
                    data-test="confirm-password-back"
                    @click="back"
                >
                    {{ $t('core:common.back') }}
                </Button>
            </div>
        </div>
    </Form>
</template>
