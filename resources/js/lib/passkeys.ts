/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { requestJson } from '@/lib/requestJson';

/** Whether the browser can do it by itself; without that nothing is offered (S-1802). */
export function passkeysWork(): boolean {
    return (
        // A passkey belongs to a name: the device refuses it for an address of numbers.
        !/^[\d.]+$|^\[/.test(window.location.hostname) &&
        typeof window.PublicKeyCredential === 'function' &&
        'parseCreationOptionsFromJSON' in window.PublicKeyCredential &&
        'parseRequestOptionsFromJSON' in window.PublicKeyCredential &&
        'toJSON' in window.PublicKeyCredential.prototype
    );
}

type Answer = Record<string, unknown>;

const toAnswer = (credential: Credential | null): Answer | null =>
    credential instanceof PublicKeyCredential
        ? (credential.toJSON() as unknown as Answer)
        : null;

/** Asks the device to make a passkey; null when the person closed the window or the device refused. */
export async function createPasskey(
    options: PublicKeyCredentialCreationOptionsJSON,
): Promise<Answer | null> {
    try {
        return toAnswer(
            await navigator.credentials.create({
                publicKey:
                    PublicKeyCredential.parseCreationOptionsFromJSON(options),
            }),
        );
    } catch {
        return null;
    }
}

const ask = (url: string) =>
    requestJson<PublicKeyCredentialRequestOptionsJSON>('POST', url, {});

/** Whether the person who is signed in has one: the question names theirs. */
export async function hasPasskey(url: string): Promise<boolean> {
    const question = await ask(url);

    return question.ok && Boolean(question.data.allowCredentials?.length);
}

/** Gets the question from the server and lets the device answer it; null as above. */
export async function answerPasskey(url: string): Promise<Answer | null> {
    const question = await ask(url);

    if (!question.ok) {
        return null;
    }

    try {
        return toAnswer(
            await navigator.credentials.get({
                publicKey: PublicKeyCredential.parseRequestOptionsFromJSON(
                    question.data,
                ),
            }),
        );
    } catch {
        return null;
    }
}
