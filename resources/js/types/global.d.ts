/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import type { OwnLinks } from '@/lib/legalLinks';
import type { Directive } from 'vue';
import type { FormatsMeta } from '@/i18n/formats';
import type { StringsMeta, t } from '@/i18n/strings';
import type { Auth } from '@/types/auth';

// Extend ImportMeta interface for Vite...
declare module 'vite/client' {
    interface ImportMetaEnv {
        [key: string]: string | boolean | undefined;
    }

    interface ImportMeta {
        readonly env: ImportMetaEnv;
        readonly glob: <T>(pattern: string) => Record<string, () => Promise<T>>;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            sidebarOpen: boolean;
            /** An administrator looks as a role or a person (S-1786). */
            preview: { kind: 'role' | 'person'; name: string } | null;
            /** Set when the audit log failed its integrity check (core.audit.view only). */
            auditWarning: string | null;
            licenseWarning: string | null;
            /** Current string bundle (S-0916). */
            strings: StringsMeta;
            formats: FormatsMeta;
            unreadNotifications: number;
            /** Only for accounts of customers: they get none of what follows but name, brand, texts and formats (S-1970). */
            portal?: true;
            /** Keys of the modules that are switched on for the company (S-2116). */
            modules: string[];
            /** Critical system check findings, for administrators (S-0988). */
            doctorAlerts: number | null;
            /** AI is set up for the assistant and this person may use it (S-1723). */
            commandWindow: boolean;
            /** May open Admin > License (S-0976). */
            licenseAccess: boolean;
            /** Brand of the tenant (S-0911). */
            brand: {
                name: string;
                logoUrl: string | null;
                /** A dark logo stands on a light area (S-1820). */
                logoLight: boolean;
                licensorMark: boolean;
                poweredBy: boolean;
                /** Own addresses of the company (S-1884). */
                links: OwnLinks;
            };
            [key: string]: unknown;
        };
    }
}

declare module 'vue' {
    interface GlobalDirectives {
        vFocus: Directive<HTMLElement, boolean | undefined>;
    }

    interface ComponentCustomProperties {
        $inertia: typeof Router;
        $page: Page;
        $headManager: ReturnType<typeof createHeadManager>;
        /** Resolve a string identifier such as `core:save` (S-0916). */
        $t: typeof t;
    }
}
