/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import { ref, shallowReactive, shallowRef } from 'vue';

/** The assistant is open over the page (S-1861). */
export const assistantOpen = ref(false);

/** What is being typed; closing the dialog keeps it. */
export const assistantText = ref('');

/** What was said and what became of it: only in the memory of this window. */
export const assistantTalk = shallowReactive<unknown[]>([]);

/** The document being given (S-1864): the file stays in this window until something is made of it. */
export const assistantDocument = shallowRef<unknown>(null);

/** A list handed over to the page that imports it; that page takes it once. */
export const handedFile = shallowRef<File | null>(null);

/** Company data from a document (S-1865), by setting: the settings page fills them in and the person saves them there. */
export const handedSettings = shallowRef<Record<string, unknown> | null>(null);

let whose: string | undefined;

/** What was said belongs to one person. */
export function forgetAssistantOf(user: string | undefined): void {
    if (whose !== undefined && user !== whose) {
        forgetAssistant();
    }

    whose = user;
}

/** Nothing of it is left for the next person at this device. */
export function forgetAssistant(): void {
    assistantOpen.value = false;
    assistantText.value = '';
    assistantTalk.splice(0);
    assistantDocument.value = null;
    handedFile.value = null;
    handedSettings.value = null;
}

const ID = '[0-9a-hjkmnp-tv-z]{26}';
const PLACES: Record<string, RegExp> = {
    project: new RegExp(`/projects/(${ID})|[?&]project(?:_id)?=(${ID})`, 'i'),
    issue: new RegExp(`/tasks/(${ID})`, 'i'),
    company: new RegExp(`/companies/(${ID})`, 'i'),
};

/** The project, task or customer an address shows: "create a ticket" means there. */
export function placeOf(address: string): Record<string, string> {
    const place: Record<string, string> = {};

    for (const [name, pattern] of Object.entries(PLACES)) {
        const found = pattern.exec(address);

        if (found) {
            place[name] = (found[1] ?? found[2]).toLowerCase();
        }
    }

    return place;
}
