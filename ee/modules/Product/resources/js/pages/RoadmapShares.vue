<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import InitiativeController from '@/actions/Modules/Product/Http/InitiativeController';
import ProductController from '@/actions/Modules/Product/Http/ProductController';
import RoadmapController from '@/actions/Modules/Product/Http/RoadmapController';
import RoadmapShareController from '@/actions/Modules/Product/Http/RoadmapShareController';
import EntryValue from '@/components/EntryValue.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { formatDateTime, formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { requestJson } from '@/lib/requestJson';
import SharedRoadmap from '../components/SharedRoadmap.vue';
import type {
    Errors,
    Heading as ProductHeading,
    Named,
    SharedPage,
} from '../types';

const props = defineProps<{
    product: ProductHeading | null;
    products: Named[];
    entries: {
        id: string;
        product_id: string;
        title: string;
        horizon: string;
        outside: boolean;
    }[];
    links: {
        id: string;
        product: string | null;
        for: string | null;
        by: string;
        dates: string;
        products: boolean;
        goals: boolean;
        states: boolean;
        until: string;
        ended: boolean;
        visited: string | null;
    }[];
    languages: { value: string; label: string }[];
    language: string;
    limits: {
        /** Links go to these domains only; empty for everywhere. */
        domains: string[];
        days: number;
        usual: number;
        password: number;
    };
}>();

defineOptions({
    layout: (page: { product: ProductHeading | null }) => ({
        breadcrumbs: [
            { title: t('product:title'), href: ProductController.index() },
            {
                title: t('product:roadmap.title'),
                href: RoadmapController.index({
                    query: { product: page.product?.id },
                }),
            },
            { title: t('product:share.title') },
        ],
    }),
});

const choice = reactive({
    locale: props.language,
    dates: 'none',
    products: false,
    goals: false,
    states: false,
});
const send = reactive({
    recipient: '',
    days: String(props.limits.usual),
    password: '',
});
const marked = computed(() => props.entries.filter((e) => e.outside).length);
const body = computed(() => ({
    product_id: props.product?.id ?? null,
    ...choice,
}));

const preview = ref<SharedPage | null>(null);
let turn = 0;

async function look(): Promise<void> {
    const mine = ++turn;
    const answer = await requestJson<SharedPage>(
        'POST',
        RoadmapShareController.preview.url(),
        body.value,
    );

    if (answer.ok && mine === turn) {
        preview.value = answer.data;
    }
}

watch([body, () => props.entries], () => void look(), { immediate: true });

const busy = ref(false);
const errors = ref<Errors>({});
const made = ref<{ url: string; until: string } | null>(null);

async function make(): Promise<void> {
    busy.value = true;
    errors.value = {};
    made.value = null;
    const answer = await requestJson<{ url: string; until: string }>(
        'POST',
        RoadmapShareController.store.url(),
        {
            ...body.value,
            recipient: send.recipient || null,
            days: send.days || null,
            password: send.password || null,
        },
    );
    busy.value = false;

    if (answer.ok) {
        made.value = answer.data;
        send.password = '';
        router.reload({ only: ['links'] });
    } else {
        errors.value = answer.errors ?? {
            marked: answer.message ?? t('product:notes.failed'),
        };
    }
}

function mark(entry: (typeof props.entries)[number], outside: boolean): void {
    router.put(
        RoadmapShareController.mark.url([entry.product_id, entry.id]),
        { outside },
        { preserveScroll: true, preserveState: true },
    );
}

function withdraw(id: string): void {
    if (window.confirm(t('product:share.withdraw_ask'))) {
        router.delete(RoadmapShareController.destroy.url(id), {
            preserveScroll: true,
            preserveState: true,
        });
    }
}

function shows(l: (typeof props.links)[number]): string {
    return [
        t(`product:share.dates.${l.dates}`),
        l.products && t('product:share.products'),
        l.goals && t('product:share.goals'),
        l.states && t('product:share.states'),
    ]
        .filter(Boolean)
        .join(', ');
}
</script>

<template>
    <Head :title="$t('product:share.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            class="mb-0"
            :title="
                product
                    ? $t('product:share.of', { name: product.name })
                    : $t('product:share.title')
            "
            :description="$t('product:share.description')"
        />

        <div class="grid gap-6 lg:grid-cols-[20rem_minmax(0,1fr)]">
            <div class="space-y-6">
                <section class="space-y-3" aria-labelledby="share-entries">
                    <h2 id="share-entries" class="font-medium">
                        {{ $t('product:share.entries') }}
                    </h2>
                    <p class="text-sm text-muted-foreground">
                        {{ $t('product:share.entries_hint') }}
                    </p>
                    <p v-if="!entries.length" class="text-sm">
                        {{ $t('product:share.no_entries') }}
                        <Link
                            v-if="product"
                            :href="InitiativeController.index(product.id)"
                            class="underline underline-offset-4"
                            >{{ $t('product:initiative.title') }}</Link
                        >
                    </p>
                    <ul class="space-y-2 text-sm" data-test="entries">
                        <li
                            v-for="e in entries"
                            :key="e.id"
                            class="flex items-start gap-2"
                        >
                            <Checkbox
                                :id="`entry-${e.id}`"
                                :model-value="e.outside"
                                @update:model-value="mark(e, $event === true)"
                            />
                            <label :for="`entry-${e.id}`"
                                ><bdi>{{ e.title }}</bdi>
                                <span class="block text-muted-foreground">{{
                                    $t(`product:horizon.${e.horizon}`)
                                }}</span></label
                            >
                        </li>
                    </ul>
                </section>

                <section class="space-y-3" aria-labelledby="share-what">
                    <h2 id="share-what" class="font-medium">
                        {{ $t('product:share.what') }}
                    </h2>
                    <SelectField
                        v-model="choice.dates"
                        name="dates"
                        :label="$t('product:share.dates')"
                        :errors="errors"
                        :options="
                            ['none', 'quarter', 'day'].map((d) => ({
                                value: d,
                                text: $t(`product:share.dates.${d}`),
                            }))
                        "
                    />
                    <label
                        v-for="k in ['states', 'products', 'goals'] as const"
                        :key="k"
                        class="flex items-center gap-2 text-sm"
                        ><Checkbox
                            :model-value="choice[k]"
                            :data-test="`show-${k}`"
                            @update:model-value="choice[k] = $event === true"
                        />{{ $t(`product:share.${k}`) }}</label
                    >
                    <SelectField
                        v-model="choice.locale"
                        name="locale"
                        :label="$t('product:notes.language')"
                        :errors="errors"
                        :options="
                            languages.map((l) => ({
                                value: l.value,
                                text: l.label,
                            }))
                        "
                    />
                </section>
            </div>

            <div class="min-w-0 space-y-6">
                <section class="space-y-3" aria-labelledby="share-preview">
                    <h2 id="share-preview" class="font-medium">
                        {{ $t('product:share.preview') }}
                    </h2>
                    <div
                        v-if="preview"
                        class="space-y-4 rounded-card border bg-background p-5"
                        data-test="preview"
                    >
                        <div class="text-center">
                            <p class="text-lg font-medium">
                                {{ preview.title }}
                            </p>
                            <p class="text-sm text-muted-foreground">
                                <bdi>{{ preview.seller }}</bdi>
                            </p>
                        </div>
                        <SharedRoadmap :page="preview" />
                    </div>
                </section>

                <form
                    class="space-y-4 rounded-card border bg-card p-5"
                    :aria-label="$t('product:share.make')"
                    @submit.prevent="make"
                >
                    <div class="grid gap-4 sm:grid-cols-3">
                        <TextField
                            v-model="send.recipient"
                            name="recipient"
                            type="email"
                            :label="
                                limits.domains.length
                                    ? $t('product:share.for')
                                    : $t('product:share.for_optional')
                            "
                            :required="limits.domains.length > 0"
                            :errors="errors"
                            :maxlength="254"
                        />
                        <TextField
                            v-model="send.days"
                            name="days"
                            type="number"
                            :label="
                                $t('product:share.days', { n: limits.days })
                            "
                            :errors="errors"
                            required
                        />
                        <TextField
                            v-model="send.password"
                            name="password"
                            type="text"
                            autocomplete="off"
                            :label="
                                $t('product:share.password', {
                                    n: limits.password,
                                })
                            "
                            :errors="errors"
                            :maxlength="200"
                        />
                    </div>
                    <p
                        v-if="limits.domains.length"
                        class="text-sm text-muted-foreground"
                    >
                        {{ $t('product:share.domains') }}
                        <bdi>{{ limits.domains.join(', ') }}</bdi>
                    </p>
                    <InputError :message="errors.marked" />
                    <p v-if="!marked" class="text-sm" data-test="none-marked">
                        {{ $t('product:errors.none_marked') }}
                    </p>
                    <Button
                        type="submit"
                        :disabled="busy || !marked"
                        data-test="make-link"
                        >{{ $t('product:share.make') }}</Button
                    >
                    <div v-if="made" role="status" class="space-y-2">
                        <EntryValue
                            :label="
                                $t('product:share.link', {
                                    day: formatDay(made.until),
                                })
                            "
                            :value="made.url"
                        />
                        <p class="text-sm text-muted-foreground">
                            {{ $t('product:share.once') }}
                        </p>
                    </div>
                </form>

                <section
                    v-if="links.length"
                    class="space-y-3"
                    aria-labelledby="share-links"
                >
                    <h2 id="share-links" class="font-medium">
                        {{ $t('product:share.links') }}
                    </h2>
                    <ul class="space-y-2 text-sm" data-test="links">
                        <li
                            v-for="l in links"
                            :key="l.id"
                            class="flex flex-wrap items-start justify-between gap-3 rounded-lg border bg-card p-4"
                        >
                            <div class="min-w-0 space-y-1">
                                <p class="font-medium">
                                    <bdi>{{
                                        l.for ?? $t('product:share.nobody')
                                    }}</bdi>
                                    <Badge
                                        v-if="l.ended"
                                        variant="outline"
                                        class="ms-2"
                                        >{{ $t('product:share.ended') }}</Badge
                                    >
                                </p>
                                <p class="text-muted-foreground">
                                    <bdi>{{
                                        l.product ??
                                        $t('product:roadmap.all_products')
                                    }}</bdi>
                                </p>
                                <p class="text-muted-foreground">
                                    {{ shows(l) }}
                                </p>
                                <p class="text-muted-foreground">
                                    {{
                                        $t('product:share.made', {
                                            name: l.by,
                                            day: formatDateTime(l.until),
                                        })
                                    }}
                                </p>
                                <p class="text-muted-foreground">
                                    {{
                                        l.visited
                                            ? $t('product:share.visited', {
                                                  at: formatDateTime(l.visited),
                                              })
                                            : $t('product:share.not_visited')
                                    }}
                                </p>
                            </div>
                            <Button
                                v-if="!l.ended"
                                size="sm"
                                variant="secondary"
                                :aria-label="`${$t('product:share.withdraw')}: ${l.for ?? $t('product:share.nobody')}`"
                                data-test="withdraw"
                                @click="withdraw(l.id)"
                                >{{ $t('product:share.withdraw') }}</Button
                            >
                        </li>
                    </ul>
                </section>
            </div>
        </div>
    </div>
</template>
