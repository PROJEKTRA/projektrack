/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { useHttp } from '@inertiajs/vue3';
import type { ComputedRef, Ref } from 'vue';
import { computed, ref } from 'vue';
import { t } from '@/i18n/strings';
import { qrCode, recoveryCodes, secretKey } from '@/routes/two-factor';
import { show as newApp } from '@/routes/two-factor/new-app';

export type UseTwoFactorAuthReturn = {
    qrCodeSvg: Ref<string | null>;
    manualSetupKey: Ref<string | null>;
    recoveryCodesList: Ref<string[]>;
    errors: Ref<string[]>;
    hasSetupData: ComputedRef<boolean>;
    clearSetupData: () => void;
    clearErrors: () => void;
    clearTwoFactorAuthData: () => void;
    fetchQrCode: () => Promise<void>;
    fetchSetupKey: () => Promise<void>;
    fetchSetupData: () => Promise<void>;
    fetchNewAppData: () => Promise<void>;
    fetchRecoveryCodes: () => Promise<void>;
};

const errors = ref<string[]>([]);
const manualSetupKey = ref<string | null>(null);
const qrCodeSvg = ref<string | null>(null);
const recoveryCodesList = ref<string[]>([]);

const hasSetupData = computed<boolean>(
    () => qrCodeSvg.value !== null && manualSetupKey.value !== null,
);

export const useTwoFactorAuth = (): UseTwoFactorAuthReturn => {
    const http = useHttp();

    const fetchQrCode = async (): Promise<void> => {
        try {
            const { svg } = (await http.submit(qrCode())) as {
                svg: string;
                url: string;
            };

            qrCodeSvg.value = svg;
        } catch {
            errors.value.push(
                t('core:settings.security.two_factor.errors.qr_code'),
            );
            qrCodeSvg.value = null;
        }
    };

    const fetchSetupKey = async (): Promise<void> => {
        try {
            const { secretKey: key } = (await http.submit(secretKey())) as {
                secretKey: string;
            };

            manualSetupKey.value = key;
        } catch {
            errors.value.push(
                t('core:settings.security.two_factor.errors.setup_key'),
            );
            manualSetupKey.value = null;
        }
    };

    const clearSetupData = (): void => {
        manualSetupKey.value = null;
        qrCodeSvg.value = null;
        clearErrors();
    };

    const clearErrors = (): void => {
        errors.value = [];
    };

    const clearTwoFactorAuthData = (): void => {
        clearSetupData();
        clearErrors();
        recoveryCodesList.value = [];
    };

    const fetchRecoveryCodes = async (): Promise<void> => {
        try {
            clearErrors();
            recoveryCodesList.value = (await http.submit(
                recoveryCodes(),
            )) as string[];
        } catch {
            errors.value.push(
                t('core:settings.security.two_factor.errors.recovery_codes'),
            );
            recoveryCodesList.value = [];
        }
    };

    const fetchSetupData = async (): Promise<void> => {
        try {
            clearErrors();
            await Promise.all([fetchQrCode(), fetchSetupKey()]);
        } catch {
            qrCodeSvg.value = null;
            manualSetupKey.value = null;
        }
    };

    /** QR code and key of an app that will replace the current one (BL-077). */
    const fetchNewAppData = async (): Promise<void> => {
        try {
            clearErrors();
            const { svg, secretKey: key } = (await http.submit(newApp())) as {
                svg: string;
                secretKey: string;
            };

            qrCodeSvg.value = svg;
            manualSetupKey.value = key;
        } catch {
            clearSetupData();
            errors.value.push(
                t('core:settings.security.two_factor.errors.qr_code'),
            );
        }
    };

    return {
        qrCodeSvg,
        manualSetupKey,
        recoveryCodesList,
        errors,
        hasSetupData,
        clearSetupData,
        clearErrors,
        clearTwoFactorAuthData,
        fetchQrCode,
        fetchSetupKey,
        fetchSetupData,
        fetchNewAppData,
        fetchRecoveryCodes,
    };
};
