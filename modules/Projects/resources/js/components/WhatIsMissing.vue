<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { formatNumber } from '@/i18n/formats';
import { BY_HAND, missingText } from '../explained';
import type { MissingThing } from '../explained';

/** What is missing in the figures of a project, and who can repair it (S-2045). Open while the project has no figures yet. */
defineProps<{ missing: MissingThing[]; start: boolean }>();
const emit = defineEmits<{ edit: [packageId: string | null] }>();

/** Missing in a work package itself, so its window repairs it. */
const PLAN = ['without_planned_hours', 'without_planned_cost', 'without_days'];
</script>

<template>
    <p
        v-if="missing.length === 0"
        id="missing"
        class="scroll-mt-20 text-sm text-muted-foreground"
        data-test="nothing-missing"
    >
        {{ $t('projects:missing.nothing') }}
    </p>
    <details
        v-else
        id="missing"
        :open="start"
        class="scroll-mt-20 rounded-lg border px-4 py-3 text-sm"
        data-test="missing"
    >
        <summary
            class="min-h-6 cursor-pointer rounded-sm font-medium outline-hidden focus-visible:ring-[3px] focus-visible:ring-ring pointer-coarse:min-h-10"
        >
            {{ $t('projects:missing.title', { count: missing.length }) }}
        </summary>
        <p class="pt-2 text-muted-foreground">
            {{ $t('projects:missing.help') }}
        </p>
        <ul class="divide-y">
            <li
                v-for="thing in missing"
                :key="thing.what"
                class="space-y-1 py-3"
                :data-test="`missing-${thing.what}`"
            >
                <p class="font-medium">{{ missingText(thing) }}</p>
                <p
                    v-if="thing.packages.length || thing.people.length"
                    class="flex flex-wrap gap-x-3"
                >
                    <template v-for="p in thing.packages" :key="p.id">
                        <button
                            v-if="thing.may && PLAN.includes(thing.what)"
                            type="button"
                            class="inline-flex min-h-6 items-center text-link underline underline-offset-4 pointer-coarse:min-h-10"
                            @click="emit('edit', p.id)"
                        >
                            <span dir="auto">{{ p.name }}</span>
                        </button>
                        <span v-else
                            ><span dir="auto">{{ p.name }}</span
                            ><template v-if="p.count > 1">
                                ({{ formatNumber(p.count) }})</template
                            ></span
                        >
                    </template>
                    <bdi v-for="name in thing.people" :key="name">{{
                        name
                    }}</bdi>
                </p>
                <p class="text-muted-foreground">
                    {{
                        BY_HAND.includes(thing.what)
                            ? $t('projects:missing.by_hand')
                            : thing.who.length
                              ? $t('projects:missing.who', {
                                    names: thing.who.join(', '),
                                })
                              : $t('projects:missing.nobody')
                    }}
                </p>
                <button
                    v-if="thing.may && thing.what === 'without_packages'"
                    type="button"
                    class="inline-flex min-h-6 items-center text-link underline underline-offset-4 pointer-coarse:min-h-10"
                    @click="emit('edit', null)"
                >
                    {{ $t('projects:new_package') }}
                </button>
                <component
                    :is="thing.url.includes('#') ? 'a' : Link"
                    v-else-if="thing.url && !PLAN.includes(thing.what)"
                    :href="thing.url"
                    :aria-label="`${$t('projects:missing.repair')}, ${missingText(thing)}`"
                    class="inline-flex min-h-6 items-center text-link underline underline-offset-4 pointer-coarse:min-h-10"
                    >{{ $t('projects:missing.repair') }}</component
                >
            </li>
        </ul>
    </details>
</template>
