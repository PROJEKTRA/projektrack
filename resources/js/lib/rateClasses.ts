/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { usePage } from '@inertiajs/vue3';
import { t } from '@/i18n/strings';

/** Tax classes of a line in the country of the company, as TaxEngine::rateClasses(). */
export function rateClasses(): { value: string; text: string }[] {
    const us = usePage<{ country?: string | null }>().props.country === 'US';

    return (us ? ['standard', 'goods', 'exempt'] : ['standard', 'reduced']).map(
        (value) => ({
            value,
            text: t(`invoices:rate_class.${us ? 'us_' : ''}${value}`),
        }),
    );
}
