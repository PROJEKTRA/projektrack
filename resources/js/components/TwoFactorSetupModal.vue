<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { useClipboard } from '@vueuse/core';
import { Check, Copy, ScanLine } from '@lucide/vue';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import AlertError from '@/components/AlertError.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import { Spinner } from '@/components/ui/spinner';
import { useAppearance } from '@/composables/useAppearance';
import { useTwoFactorAuth } from '@/composables/useTwoFactorAuth';
import { t } from '@/i18n/strings';
import { confirm } from '@/routes/two-factor';
import { update as confirmNewApp } from '@/routes/two-factor/new-app';
import type { TwoFactorConfigContent } from '@/types';

type Props = {
    requiresConfirmation: boolean;
    twoFactorEnabled: boolean;
    /** Sets up an app in place of the current one (BL-077). */
    replacing?: boolean;
};

const { resolvedAppearance } = useAppearance();

const props = defineProps<Props>();
const emit = defineEmits<{ confirmed: [] }>();
const isOpen = defineModel<boolean>('isOpen');

const { copy, copied } = useClipboard();
const {
    qrCodeSvg,
    manualSetupKey,
    clearSetupData,
    fetchSetupData,
    fetchNewAppData,
    errors,
} = useTwoFactorAuth();

const showVerificationStep = ref(false);
const code = ref<string>('');

const pinInputContainerRef = useTemplateRef('pinInputContainerRef');

const modalConfig = computed<TwoFactorConfigContent>(() => {
    if (props.twoFactorEnabled && !props.replacing) {
        return {
            title: t('core:settings.security.two_factor.setup.enabled_title'),
            description: t(
                'core:settings.security.two_factor.setup.enabled_description',
            ),
            buttonText: t('core:common.close'),
        };
    }

    if (showVerificationStep.value) {
        return {
            title: t('core:settings.security.two_factor.setup.verify_title'),
            description: t(
                'core:settings.security.two_factor.setup.verify_description',
            ),
            buttonText: t('core:common.continue'),
        };
    }

    if (props.replacing) {
        return {
            title: t('core:settings.security.two_factor.new_app.setup_title'),
            description: t(
                'core:settings.security.two_factor.new_app.setup_description',
            ),
            buttonText: t('core:common.continue'),
        };
    }

    return {
        title: t('core:settings.security.two_factor.setup.enable_title'),
        description: t(
            'core:settings.security.two_factor.setup.enable_description',
        ),
        buttonText: t('core:common.continue'),
    };
});

const handleModalNextStep = () => {
    if (props.requiresConfirmation) {
        showVerificationStep.value = true;

        nextTick(() => {
            pinInputContainerRef.value?.querySelector('input')?.focus();
        });

        return;
    }

    clearSetupData();
    isOpen.value = false;
};

const resetModalState = () => {
    if (props.twoFactorEnabled) {
        clearSetupData();
    }

    showVerificationStep.value = false;
    code.value = '';
};

watch(
    () => isOpen.value,
    async (isOpen) => {
        if (!isOpen) {
            resetModalState();

            return;
        }

        if (!qrCodeSvg.value) {
            await (props.replacing ? fetchNewAppData() : fetchSetupData());
        }
    },
);
</script>

<template>
    <Dialog :open="isOpen" @update:open="isOpen = $event">
        <DialogContent class="sm:max-w-md">
            <DialogHeader class="flex items-center justify-center">
                <div
                    class="mb-3 w-auto rounded-full border border-border bg-card p-0.5 shadow-sm"
                >
                    <div
                        class="relative overflow-hidden rounded-full border border-border bg-muted p-2.5"
                    >
                        <div
                            class="absolute inset-0 grid grid-cols-5 opacity-50"
                        >
                            <div
                                v-for="i in 5"
                                :key="`col-${i}`"
                                class="border-e border-border last:border-e-0"
                            />
                        </div>
                        <div
                            class="absolute inset-0 grid grid-rows-5 opacity-50"
                        >
                            <div
                                v-for="i in 5"
                                :key="`row-${i}`"
                                class="border-b border-border last:border-b-0"
                            />
                        </div>
                        <ScanLine
                            class="relative z-20 size-6 text-foreground"
                        />
                    </div>
                </div>
                <DialogTitle>{{ modalConfig.title }}</DialogTitle>
                <DialogDescription class="text-center">
                    {{ modalConfig.description }}
                </DialogDescription>
            </DialogHeader>

            <div
                class="relative flex w-auto flex-col items-center justify-center space-y-5"
            >
                <template v-if="!showVerificationStep">
                    <AlertError v-if="errors?.length" :errors="errors" />
                    <template v-else>
                        <div
                            class="relative mx-auto flex max-w-md items-center overflow-hidden"
                        >
                            <div
                                class="relative mx-auto aspect-square w-64 overflow-hidden rounded-lg border border-border"
                            >
                                <div
                                    v-if="!qrCodeSvg"
                                    class="absolute inset-0 z-10 flex aspect-square h-auto w-full animate-pulse items-center justify-center bg-background"
                                >
                                    <Spinner class="size-6" />
                                </div>
                                <div
                                    v-else
                                    class="relative z-10 overflow-hidden border p-5"
                                >
                                    <!-- The QR code SVG is generated by our own server for the signed-in user, never from user input. -->
                                    <!-- eslint-disable vue/no-v-html -->
                                    <div
                                        class="flex aspect-square size-full items-center justify-center"
                                        :style="{
                                            filter:
                                                resolvedAppearance === 'dark'
                                                    ? 'invert(1) brightness(1.5)'
                                                    : undefined,
                                        }"
                                        v-html="qrCodeSvg"
                                    />
                                    <!-- eslint-enable vue/no-v-html -->
                                </div>
                            </div>
                        </div>

                        <div
                            class="flex w-full items-center space-x-5 rtl:space-x-reverse"
                        >
                            <Button class="w-full" @click="handleModalNextStep">
                                {{ modalConfig.buttonText }}
                            </Button>
                        </div>

                        <div
                            class="relative flex w-full items-center justify-center"
                        >
                            <div
                                class="absolute inset-0 top-1/2 h-px w-full bg-border"
                            />
                            <span class="relative bg-card px-2 py-1">{{
                                $t(
                                    'core:settings.security.two_factor.setup.manual_entry',
                                )
                            }}</span>
                        </div>

                        <div
                            class="flex w-full items-center justify-center space-x-2 rtl:space-x-reverse"
                        >
                            <div
                                class="flex w-full items-stretch overflow-hidden rounded-xl border border-border"
                            >
                                <div
                                    v-if="!manualSetupKey"
                                    class="flex h-full w-full items-center justify-center bg-muted p-3"
                                >
                                    <Spinner />
                                </div>
                                <template v-else>
                                    <input
                                        type="text"
                                        readonly
                                        :value="manualSetupKey"
                                        :aria-label="
                                            $t(
                                                'core:settings.security.two_factor.setup.setup_key_label',
                                            )
                                        "
                                        class="h-full w-full bg-background p-3 text-foreground"
                                    />
                                    <button
                                        class="relative block h-auto border-s border-border px-3 hover:bg-muted"
                                        :aria-label="
                                            $t(
                                                'core:settings.security.two_factor.setup.copy_key',
                                            )
                                        "
                                        @click="copy(manualSetupKey || '')"
                                    >
                                        <Check
                                            v-if="copied"
                                            class="w-4 text-success"
                                        />
                                        <Copy v-else class="w-4" />
                                    </button>
                                </template>
                            </div>
                        </div>
                    </template>
                </template>

                <template v-else>
                    <Form
                        v-slot="{ errors: formErrors, processing }"
                        v-bind="
                            replacing ? confirmNewApp.form() : confirm.form()
                        "
                        error-bag="confirmTwoFactorAuthentication"
                        reset-on-error
                        @finish="code = ''"
                        @success="
                            isOpen = false;
                            emit('confirmed');
                        "
                    >
                        <input type="hidden" name="code" :value="code" />
                        <div
                            ref="pinInputContainerRef"
                            class="relative w-full space-y-3"
                        >
                            <div
                                class="flex w-full flex-col items-center justify-center space-y-3 py-2"
                            >
                                <InputOTP
                                    id="otp"
                                    v-model="code"
                                    :aria-label="
                                        $t(
                                            'core:auth.two_factor_challenge.code_title',
                                        )
                                    "
                                    :maxlength="6"
                                    :disabled="processing"
                                    autofocus
                                >
                                    <InputOTPGroup>
                                        <InputOTPSlot
                                            v-for="index in 6"
                                            :key="index"
                                            :index="index - 1"
                                        />
                                    </InputOTPGroup>
                                </InputOTP>
                                <InputError :message="formErrors?.code" />
                            </div>

                            <div
                                class="flex w-full items-center space-x-5 rtl:space-x-reverse"
                            >
                                <Button
                                    type="button"
                                    variant="outline"
                                    class="w-auto flex-1"
                                    :disabled="processing"
                                    @click="showVerificationStep = false"
                                >
                                    {{ $t('core:common.back') }}
                                </Button>
                                <Button
                                    type="submit"
                                    class="w-auto flex-1"
                                    :disabled="processing || code.length < 6"
                                >
                                    {{ $t('core:common.confirm') }}
                                </Button>
                            </div>
                        </div>
                    </Form>
                </template>
            </div>
        </DialogContent>
    </Dialog>
</template>
