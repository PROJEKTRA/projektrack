<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, onUnmounted, ref } from 'vue';
import PasskeyController from '@/actions/App/Http/Controllers/Auth/PasskeyController';
import InputError from '@/components/InputError.vue';
import PasskeyButton from '@/components/PasskeyButton.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { t } from '@/i18n/strings';
import { requestJson } from '@/lib/requestJson';
import { store } from '@/routes/password/confirm';

// S-1712: a sensitive action asks every time. The server refused the save with
// "confirmation"; the question comes here, so what was typed stays on the page.
// The person presses the button again: nothing is sent on their behalf.
const page = usePage();
const open = ref(false);
const secret = ref('');
// What the server asked for: posted back, so an answer opens nothing else.
const subject = ref<string>();
// Offered only to somebody who has one at this address.
const passkey = ref(false);
const error = ref('');
const busy = ref(false);

// Users with two-factor authentication confirm with a code, never with the password (SEC-57).
const acceptsCode = computed(() =>
    Boolean(page.props.auth.user?.two_factor_confirmed_at),
);

onUnmounted(
    router.on('error', (event) => {
        if (event.detail.errors.confirmation) {
            secret.value = '';
            error.value = '';
            subject.value = event.detail.errors.confirmation_for;
            passkey.value = Boolean(event.detail.errors.confirmation_passkey);
            open.value = true;
        }
    }),
);

const submit = () => send(store.url(), { password: secret.value });

const withPasskey = (credential: Record<string, unknown>) =>
    send(PasskeyController.confirm.url(), { credential });

async function send(url: string, proof: object): Promise<void> {
    busy.value = true;
    const result = await requestJson('POST', url, {
        ...proof,
        subject: subject.value,
    });
    busy.value = false;

    if (result.ok) {
        open.value = false;

        return;
    }

    error.value = result.message ?? t('core:errors.4xx.message');
}
</script>

<template>
    <!-- Made anew each time: a window that was there before the form of the page would open below it. -->
    <Dialog v-if="open" v-model:open="open">
        <DialogContent data-test="confirm-again">
            <DialogHeader>
                <DialogTitle>{{
                    $t('core:auth.confirm_again.title')
                }}</DialogTitle>
                <DialogDescription>{{
                    $t('core:auth.confirm_again.description')
                }}</DialogDescription>
            </DialogHeader>
            <form class="space-y-4" @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label for="confirm-again">{{
                        acceptsCode
                            ? $t('core:auth.confirm_password.code_label')
                            : $t('core:auth.confirm_password.password_label')
                    }}</Label>
                    <Input
                        v-if="acceptsCode"
                        id="confirm-again"
                        v-model="secret"
                        dir="ltr"
                        required
                        autocomplete="one-time-code"
                        :aria-invalid="error !== ''"
                    />
                    <PasswordInput
                        v-else
                        id="confirm-again"
                        v-model="secret"
                        required
                        autocomplete="current-password"
                        :aria-invalid="error !== ''"
                    />
                    <InputError role="alert" :message="error" />
                </div>
                <Button
                    type="submit"
                    class="min-h-10 w-full"
                    :disabled="busy"
                    data-test="confirm-again-submit"
                >
                    {{
                        acceptsCode
                            ? $t('core:auth.confirm_password.code_submit')
                            : $t('core:auth.confirm_password.submit')
                    }}
                </Button>
            </form>
            <PasskeyButton
                v-if="passkey"
                :question="PasskeyController.confirmOptions.url()"
                :label="$t('core:passkeys.confirm')"
                :disabled="busy"
                @answer="withPasskey"
            />
        </DialogContent>
    </Dialog>
</template>
