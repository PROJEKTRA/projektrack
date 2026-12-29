/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

export type JsonResult<T> =
    | { ok: true; data: T }
    /** field: the first one that was refused; errors: the first message of each. */
    | {
          ok: false;
          message: string | null;
          /** Not there when no answer came: what was asked for may have been done. */
          status?: number;
          field?: string;
          errors?: Record<string, string>;
      };

export function xsrfToken(): string {
    const cookie = document.cookie
        .split('; ')
        .find((part) => part.startsWith('XSRF-TOKEN='));

    return cookie ? decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) : '';
}

/**
 * A file from a form post with the CSRF token (SEC-34), saved under the name
 * the server gives. False when the server refused it.
 */
export async function postDownload(
    url: string,
    body: Record<string, string>,
): Promise<boolean> {
    try {
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: JSON.stringify(body),
        });

        if (!response.ok) {
            return false;
        }

        const name =
            /filename="([^"]+)"/.exec(
                response.headers.get('Content-Disposition') ?? '',
            )?.[1] ?? 'download';
        const href = URL.createObjectURL(await response.blob());
        const link = document.createElement('a');
        link.href = href;
        link.download = name;
        link.click();
        URL.revokeObjectURL(href);

        return true;
    } catch {
        return false;
    }
}

/** A small request outside page visits; the first validation message on refusal. */
export async function requestJson<T>(
    method: 'GET' | 'POST' | 'PUT',
    url: string,
    body?: unknown,
): Promise<JsonResult<T>> {
    let status: number | undefined;

    try {
        const response = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: {
                // With a file the browser writes the type, with the boundary of the parts.
                ...(body instanceof FormData
                    ? {}
                    : { 'Content-Type': 'application/json' }),
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: body instanceof FormData ? body : JSON.stringify(body),
        });
        status = response.status;
        const data: unknown = await response.json();

        if (response.ok) {
            return { ok: true, data: data as T };
        }

        const errors = (data as { errors?: Record<string, string[]> }).errors;

        return {
            ok: false,
            status,
            message: errors ? (Object.values(errors)[0]?.[0] ?? null) : null,
            ...(errors
                ? {
                      field: Object.keys(errors)[0],
                      errors: Object.fromEntries(
                          Object.entries(errors).map(([name, [first]]) => [
                              name,
                              first ?? '',
                          ]),
                      ),
                  }
                : {}),
        };
    } catch {
        return { ok: false, message: null, status };
    }
}
