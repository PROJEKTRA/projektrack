/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/** Calling code, what people dial before the area in the country, and the forms of a national number. */
type Plan = { code: string; trunk: string; forms: [RegExp, string][] };

/*
 * Where the area ends can be told for these numbers alone; the many areas of
 * Germany and Austria with three to five digits stay as they were typed.
 */
const plans: Record<string, Plan> = {
    BA: {
        code: '387',
        trunk: '0',
        forms: [
            [/^(6\d)(\d{3})(\d{3,4})$/, '$1 $2-$3'],
            [/^([345]\d)(\d{3})(\d{3})$/, '$1 $2-$3'],
        ],
    },
    DE: {
        code: '49',
        trunk: '0',
        forms: [
            [/^(1[567]\d)(\d{7,8})$/, '$1 $2'],
            [/^(30|40|69|89)(\d{4,9})$/, '$1 $2'],
        ],
    },
    AT: {
        code: '43',
        trunk: '0',
        forms: [
            [/^(6(?:5[0-9]|6[0-9]|7[0-9]|8[0-9]|99))(\d{6,8})$/, '$1 $2'],
            [/^(1)(\d{6,8})$/, '$1 $2'],
        ],
    },
    US: {
        code: '1',
        trunk: '',
        forms: [[/^([2-9]\d{2})([2-9]\d{2})(\d{4})$/, '($1) $2-$3']],
    },
};

/** Digits of the longest number of any country, with its calling code. */
const LONGEST = 15;

/**
 * A telephone number in the form of its country, and the address a tap calls
 * (S-1859). What fits no form, or carries a remark, is shown as it was typed.
 *
 * @param country where the contact is, for a number without a country code
 * @param reader the regional format of the person who reads, e.g. "en-US"
 */
export function phone(
    typed: string,
    country: string | undefined,
    reader: string,
): { text: string; href: string | null } {
    // The number itself, up to a remark; "+49 (0) 30" has a zero nobody dials.
    let lead = /^\s*\+?[\d\s()./-]*/.exec(typed)?.[0] ?? '';
    const tooLong = (text: string): boolean =>
        text.replace(/\D/g, '').replace(/^00/, '').length > LONGEST;
    if (tooLong(lead)) {
        // Two numbers: the first one ends at a slash that is not the one behind its area.
        lead = /^(?:\D*\d){7,}?[^\d/]*(?=\/)/.exec(lead)?.[0] ?? lead;
    }
    const number = lead.replace(/^(\s*(?:\+|00).*?)\(0\)/, '$1');
    const digits = number.replace(/\D/g, '');
    if (digits.length < 3 || tooLong(lead)) {
        return { text: typed, href: null };
    }
    const abroad = number.trim().startsWith('+')
        ? digits
        : digits.startsWith('00')
          ? digits.slice(2)
          : null;
    const [region, plan] = Object.entries(plans).find(([key, p]) =>
        abroad === null ? key === country : abroad.startsWith(p.code),
    ) ?? [undefined, undefined];
    const national =
        plan &&
        (abroad === null
            ? // Without the area, where one is dialled with a zero, nobody knows which one it is.
              digits.startsWith(plan.trunk)
                ? digits.replace(
                      new RegExp(
                          `^${plan.trunk || `${plan.code}(?=\\d{10}$)`}`,
                      ),
                      '',
                  )
                : undefined
            : abroad.slice(plan.code.length));
    const form =
        national === undefined
            ? undefined
            : plan?.forms.find(([pattern]) => pattern.test(national));
    if (!plan || !form || national === undefined) {
        return {
            text: typed,
            href: `tel:${abroad === null ? digits : `+${abroad}`}`,
        };
    }
    const text = national.replace(...form);
    const home = new Intl.Locale(reader).maximize().region === region;
    return {
        text:
            lead.trim() !== typed.trim()
                ? typed
                : home
                  ? plan.trunk + text
                  : `+${plan.code} ${text}`,
        href: `tel:+${plan.code}${national}`,
    };
}
