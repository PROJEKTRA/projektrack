<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AiController from '@/actions/Modules/Ai/Http/AiController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatDateTime, formatMoney, formatNumber } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import ProviderDialog from '../components/ProviderDialog.vue';
import SettingsForm from '../components/SettingsForm.vue';
import UseForm from '../components/UseForm.vue';
import type { Call, Provider, Settings, Sum, Use } from '../types';

const props = defineProps<{
    settings: Settings;
    providers: Provider[];
    uses: Use[];
    currency: string;
    month: string;
    spent: number;
    usage: Sum[];
    latest: Call[];
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [{ title: t('ai:title'), href: AiController.index() }],
    }),
});

const page = usePage();
const refused = computed(
    () => (page.props.errors as Record<string, string | undefined>).ai,
);
const editing = ref<Provider | 'new' | null>(null);
const busy = ref(false);

const useName = (key: string) =>
    key === 'ai.try'
        ? t('ai:try.label')
        : t(`${key.split('.')[0]}:ai.${key.split('.')[1]}`);

function tryOut(p: Provider): void {
    busy.value = true;
    router.post(
        AiController.try.url(p.id),
        {},
        { preserveScroll: true, onFinish: () => (busy.value = false) },
    );
}

function remove(p: Provider): void {
    if (window.confirm(t('ai:provider.confirm', { name: p.name }))) {
        router.delete(AiController.destroy.url(p.id), { preserveScroll: true });
    }
}

function pickMonth(event: Event): void {
    const month = (event.target as HTMLInputElement).value;

    if (month && month !== props.month) {
        router.get(
            AiController.index.url({ query: { month } }),
            {},
            { preserveScroll: true },
        );
    }
}

function outcome(c: Call): string {
    if (c.status !== 'done') {
        return t(`ai:status.${c.status}`);
    }

    return c.accepted === null
        ? t('ai:status.done')
        : t(c.accepted ? 'ai:status.accepted' : 'ai:status.rejected');
}
</script>

<template>
    <Head :title="$t('ai:title')" />

    <div class="max-w-5xl space-y-8 px-4 py-6">
        <Heading :title="$t('ai:title')" :description="$t('ai:description')" />

        <SettingsForm
            :key="String(settings.enabled)"
            :settings="settings"
            :currency="currency"
        />

        <section class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-lg font-medium">
                    {{ $t('ai:provider.title') }}
                </h2>
                <Button data-test="add-provider" @click="editing = 'new'">{{
                    $t('ai:provider.add')
                }}</Button>
            </div>
            <InputError :message="refused" />
            <EmptyState
                v-if="providers.length === 0"
                :title="$t('ai:provider.empty')"
                :description="$t('ai:provider.empty_hint')"
            />
            <ul v-else class="divide-y rounded-lg border">
                <li
                    v-for="p in providers"
                    :key="p.id"
                    class="flex flex-wrap items-center justify-between gap-3 p-4"
                >
                    <div class="min-w-0 space-y-1 text-sm">
                        <p class="text-base font-medium">
                            <bdi>{{ p.name }}</bdi>
                        </p>
                        <p class="break-all text-muted-foreground">
                            <bdi dir="ltr">{{ p.model }}</bdi>,
                            <bdi dir="ltr">{{ p.url }}</bdi>
                        </p>
                        <p v-if="p.key_print" class="text-muted-foreground">
                            {{
                                $t('ai:provider.key_print', {
                                    print: p.key_print,
                                })
                            }}
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-if="settings.enabled"
                            variant="secondary"
                            :disabled="busy"
                            @click="tryOut(p)"
                            >{{ $t('ai:provider.try') }}</Button
                        >
                        <Button variant="ghost" @click="editing = p">{{
                            $t('ai:provider.edit')
                        }}</Button>
                        <Button variant="ghost" @click="remove(p)">{{
                            $t('ai:provider.delete')
                        }}</Button>
                    </div>
                </li>
            </ul>
        </section>

        <section class="space-y-3">
            <h2 class="text-lg font-medium">{{ $t('ai:use.title') }}</h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('ai:use.description') }}
            </p>
            <EmptyState
                v-if="uses.length === 0"
                :title="$t('ai:use.empty')"
                :description="$t('ai:use.empty_hint')"
            />
            <UseForm
                v-for="u in uses"
                :key="u.key"
                :use="u"
                :providers="providers"
                :currency="currency"
            />
        </section>

        <section class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-lg font-medium">{{ $t('ai:usage.title') }}</h2>
                <Input
                    type="month"
                    class="w-auto"
                    :model-value="month"
                    :aria-label="$t('ai:usage.month')"
                    @change="pickMonth"
                />
            </div>
            <p class="text-sm">
                {{
                    $t('ai:usage.spent', {
                        amount: formatMoney(spent, currency),
                    })
                }}
            </p>
            <div
                v-if="usage.length > 0"
                class="relative overflow-x-auto rounded-lg border"
            >
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th
                                v-for="h in ['use', 'person', 'model']"
                                :key="h"
                                scope="col"
                                class="px-3 py-2 text-start font-medium"
                            >
                                {{ $t(`ai:usage.${h}`) }}
                            </th>
                            <th
                                v-for="h in ['requests', 'tokens', 'cost']"
                                :key="h"
                                scope="col"
                                class="px-3 py-2 text-end font-medium"
                            >
                                {{ $t(`ai:usage.${h}`) }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="(s, i) in usage"
                            :key="i"
                            class="border-t tabular-nums"
                        >
                            <td class="px-3 py-2">{{ useName(s.use_case) }}</td>
                            <td class="px-3 py-2">
                                <bdi>{{ s.person }}</bdi>
                                <span
                                    v-if="s.rule"
                                    class="ms-1 text-muted-foreground"
                                    >{{ $t('ai:latest.rule') }}</span
                                >
                            </td>
                            <td class="px-3 py-2">
                                <bdi dir="ltr">{{ s.model }}</bdi>
                            </td>
                            <td class="px-3 py-2 text-end">
                                {{ formatNumber(s.requests) }}
                            </td>
                            <td class="px-3 py-2 text-end">
                                {{ formatNumber(s.tokens) }}
                            </td>
                            <td class="px-3 py-2 text-end">
                                <bdi>{{
                                    formatMoney(s.cost_minor, currency)
                                }}</bdi>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="text-sm text-muted-foreground">
                {{
                    usage.length > 0
                        ? $t('ai:usage.rounded')
                        : $t('ai:usage.empty')
                }}
            </p>
        </section>

        <section v-if="latest.length > 0" class="space-y-3">
            <h2 class="text-lg font-medium">{{ $t('ai:latest.title') }}</h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('ai:latest.description') }}
            </p>
            <ul class="divide-y rounded-lg border text-sm">
                <li
                    v-for="c in latest"
                    :key="c.id"
                    class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 p-3"
                >
                    <span>
                        <span class="font-medium">{{
                            useName(c.use_case)
                        }}</span>, <bdi>{{ c.person }}</bdi>
                        <template v-if="c.rule">
                            ({{ $t('ai:latest.rule') }})</template
                        >
                        <span class="block text-muted-foreground"
                            ><bdi>{{ c.provider }}</bdi
                            >, <bdi dir="ltr">{{ c.model }}</bdi><template
                                v-if="c.categories.length"
                                >:
                                {{
                                    c.categories
                                        .map((k) => $t(`ai:category.${k}`))
                                        .join(', ')
                                }}</template
                            ></span
                        >
                    </span>
                    <span class="text-muted-foreground"
                        >{{ outcome(c) }}, {{ formatDateTime(c.at) }}</span
                    >
                </li>
            </ul>
        </section>

        <ProviderDialog
            v-if="editing"
            :provider="editing === 'new' ? null : editing"
            :currency="currency"
            @close="editing = null"
        />
    </div>
</template>
