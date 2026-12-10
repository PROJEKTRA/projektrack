<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { ShieldCheck } from '@lucide/vue';
import { onUnmounted, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TwoFactorRecoveryCodes from '@/components/TwoFactorRecoveryCodes.vue';
import TwoFactorSetupModal from '@/components/TwoFactorSetupModal.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTwoFactorAuth } from '@/composables/useTwoFactorAuth';
import { disable, enable } from '@/routes/two-factor';
import { store as startNewApp } from '@/routes/two-factor/new-app';

export type TwoFactorNotices = {
    required: string | null;
    shownOnce: string;
    hidden: string;
};

export type Props = {
    canManageTwoFactor?: boolean;
    requiresConfirmation?: boolean;
    twoFactorEnabled?: boolean;
    twoFactorRequired?: boolean;
    twoFactorNotices?: TwoFactorNotices;
};

withDefaults(defineProps<Props>(), {
    canManageTwoFactor: false,
    requiresConfirmation: false,
    twoFactorEnabled: false,
    twoFactorRequired: false,
    twoFactorNotices: () => ({ required: null, shownOnce: '', hidden: '' }),
});

const {
    hasSetupData,
    clearSetupData,
    clearTwoFactorAuthData,
    fetchRecoveryCodes,
} = useTwoFactorAuth();
const showSetupModal = ref<boolean>(false);
const replacing = ref<boolean>(false);

function openNewApp(): void {
    clearSetupData();
    replacing.value = true;
    showSetupModal.value = true;
}

/** A new app comes with new recovery codes, shown once. */
async function newAppConfirmed(): Promise<void> {
    if (replacing.value) {
        replacing.value = false;
        await fetchRecoveryCodes();
    }
}

onUnmounted(() => clearTwoFactorAuthData());
</script>

<template>
    <div v-if="canManageTwoFactor" class="space-y-6">
        <Heading
            variant="small"
            :title="$t('core:settings.security.two_factor.title')"
            :description="$t('core:settings.security.two_factor.description')"
        />

        <p
            v-if="twoFactorNotices.required && !twoFactorEnabled"
            role="alert"
            class="rounded-md border border-destructive/50 p-3 text-sm text-destructive"
            data-test="two-factor-required"
        >
            {{ twoFactorNotices.required }}
        </p>

        <div
            v-if="!twoFactorEnabled"
            class="flex flex-col items-start justify-start space-y-4"
        >
            <p class="text-sm text-muted-foreground">
                {{ $t('core:settings.security.two_factor.disabled_help') }}
            </p>

            <div>
                <Button v-if="hasSetupData" @click="showSetupModal = true">
                    <ShieldCheck />{{
                        $t('core:settings.security.two_factor.continue_setup')
                    }}
                </Button>
                <Form
                    v-else
                    v-slot="{ errors, processing }"
                    v-bind="enable.form()"
                    class="space-y-3"
                    reset-on-success
                    :options="{ preserveScroll: true }"
                    @success="
                        replacing = false;
                        showSetupModal = true;
                    "
                >
                    <div class="grid gap-2">
                        <Label for="two-factor-enable-password">{{
                            $t(
                                'core:settings.security.two_factor.enable_confirm',
                            )
                        }}</Label>
                        <PasswordInput
                            id="two-factor-enable-password"
                            name="current_password"
                            required
                            autocomplete="current-password"
                        />
                        <InputError :message="errors.current_password" />
                    </div>
                    <Button type="submit" :disabled="processing">
                        {{ $t('core:settings.security.two_factor.enable') }}
                    </Button>
                </Form>
            </div>
        </div>

        <div v-else class="flex flex-col items-start justify-start space-y-4">
            <p class="text-sm text-muted-foreground">
                {{ $t('core:settings.security.two_factor.enabled_help') }}
            </p>

            <section class="w-full space-y-3">
                <div class="space-y-1">
                    <h3 class="text-sm font-medium">
                        {{
                            $t(
                                'core:settings.security.two_factor.new_app.title',
                            )
                        }}
                    </h3>
                    <p class="text-sm text-muted-foreground">
                        {{
                            $t(
                                'core:settings.security.two_factor.new_app.description',
                            )
                        }}
                    </p>
                </div>
                <Form
                    v-slot="{ errors, processing }"
                    v-bind="startNewApp.form()"
                    class="space-y-3"
                    reset-on-success
                    :options="{ preserveScroll: true }"
                    @success="openNewApp"
                >
                    <div class="grid gap-2">
                        <Label for="new-app-code">{{
                            $t('core:auth.confirm_password.code_label')
                        }}</Label>
                        <Input
                            id="new-app-code"
                            name="code"
                            dir="ltr"
                            required
                            autocomplete="one-time-code"
                        />
                        <InputError :message="errors.code" />
                    </div>
                    <Button
                        type="submit"
                        variant="secondary"
                        :disabled="processing"
                        data-test="new-authenticator-app"
                    >
                        {{
                            $t(
                                'core:settings.security.two_factor.new_app.submit',
                            )
                        }}
                    </Button>
                </Form>
            </section>

            <div v-if="!twoFactorRequired" class="w-full">
                <Form
                    v-slot="{ errors, processing }"
                    v-bind="disable.form()"
                    class="space-y-3"
                    :options="{ preserveScroll: true }"
                >
                    <div class="grid gap-2">
                        <Label for="two-factor-disable-code">{{
                            $t(
                                'core:settings.security.two_factor.disable_confirm',
                            )
                        }}</Label>
                        <Input
                            id="two-factor-disable-code"
                            name="code"
                            dir="ltr"
                            required
                            autocomplete="one-time-code"
                        />
                        <InputError :message="errors.code" />
                    </div>
                    <Button
                        variant="destructive"
                        type="submit"
                        :disabled="processing"
                    >
                        {{ $t('core:settings.security.two_factor.disable') }}
                    </Button>
                </Form>
            </div>

            <TwoFactorRecoveryCodes
                :shown-once-notice="twoFactorNotices.shownOnce"
                :hidden-notice="twoFactorNotices.hidden"
            />
        </div>

        <TwoFactorSetupModal
            v-model:is-open="showSetupModal"
            :requires-confirmation="requiresConfirmation"
            :two-factor-enabled="twoFactorEnabled"
            :replacing="replacing"
            @confirmed="newAppConfirmed"
        />
    </div>
</template>
