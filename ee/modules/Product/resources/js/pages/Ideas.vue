<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Lightbulb } from '@lucide/vue';
import { computed, reactive, ref } from 'vue';
import IdeaController from '@/actions/Modules/Product/Http/IdeaController';
import ProductController from '@/actions/Modules/Product/Http/ProductController';
import EmptyState from '@/components/EmptyState.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import IdeaDialog from '../components/IdeaDialog.vue';
import PortalDialog from '../components/PortalDialog.vue';
import ProductHead from '../components/ProductHead.vue';
import StateBadge from '../components/StateBadge.vue';
import VoteButton from '../components/VoteButton.vue';
import { IDEA_STATES } from '../types';
import type { Heading, Idea, Named } from '../types';

const props = defineProps<{
    product: Heading;
    ideas: Idea[];
    more: boolean;
    by: { state: string | null; q: string | null; sort: string; page: number };
    may: { submit: boolean; manage: boolean };
    customer_portal: { there: boolean; open: boolean; votes: boolean };
    customers: Named[];
}>();

defineOptions({
    layout: (page: { product: Heading }) => ({
        breadcrumbs: [
            { title: t('product:title'), href: ProductController.index() },
            {
                title: page.product.name,
                href: ProductController.overview(page.product.id),
            },
            {
                title: t('product:idea.title'),
                href: IdeaController.index(page.product.id),
            },
        ],
    }),
});

const open = computed(
    () => props.may.submit && props.product.state === 'active',
);
const writing = ref(false);
const opening = ref(false);
const filter = reactive({
    state: props.by.state ?? '',
    q: props.by.q ?? '',
    sort: props.by.sort,
});
const filtered = computed(() => !!(props.by.state || props.by.q));

function go(page = 1): void {
    router.get(
        IdeaController.index.url(props.product.id),
        {
            state: filter.state || undefined,
            q: filter.q || undefined,
            sort: filter.sort === 'votes' ? undefined : filter.sort,
            page: page === 1 ? undefined : page,
        },
        { preserveState: true, preserveScroll: page === 1 },
    );
}
</script>

<template>
    <Head :title="`${$t('product:idea.title')}: ${product.name}`" />

    <div class="space-y-6 px-4 py-6">
        <ProductHead :product="product" current="ideas">
            <Button
                v-if="
                    may.manage &&
                    (customer_portal.there || customer_portal.open)
                "
                variant="secondary"
                data-test="portal-ideas"
                @click="opening = true"
                >{{
                    customer_portal.open
                        ? $t('product:customers.is_open')
                        : $t('product:customers.title')
                }}</Button
            >
            <Button
                v-if="open && (ideas.length || filtered)"
                data-test="create-idea"
                @click="writing = true"
                >{{ $t('product:idea.create') }}</Button
            >
        </ProductHead>

        <EmptyState
            v-if="!ideas.length && !filtered && filter.sort === 'votes'"
            :title="$t('product:idea.empty')"
            :description="$t('product:idea.empty_hint')"
            :icon="Lightbulb"
        >
            <Button
                v-if="open"
                data-test="create-idea"
                @click="writing = true"
                >{{ $t('product:idea.create') }}</Button
            >
        </EmptyState>

        <template v-else>
            <form
                class="grid items-end gap-3 sm:grid-cols-[minmax(0,1fr)_12rem_12rem_auto]"
                role="search"
                @submit.prevent="go()"
            >
                <TextField
                    v-model="filter.q"
                    name="q"
                    type="search"
                    :label="$t('product:idea.search')"
                    :errors="{}"
                    :maxlength="200"
                />
                <SelectField
                    v-model="filter.state"
                    name="state"
                    :label="$t('product:field.state')"
                    :errors="{}"
                    :options="[
                        { value: '', text: $t('product:idea.all') },
                        ...IDEA_STATES.map((s) => ({
                            value: s,
                            text: $t(`product:idea.state.${s}`),
                        })),
                    ]"
                />
                <SelectField
                    v-model="filter.sort"
                    name="sort"
                    :label="$t('product:idea.sort')"
                    :errors="{}"
                    :options="[
                        { value: 'votes', text: $t('product:idea.by_votes') },
                        { value: 'new', text: $t('product:idea.by_new') },
                    ]"
                />
                <Button type="submit" variant="secondary">{{
                    $t('product:idea.show')
                }}</Button>
            </form>

            <p v-if="!ideas.length" class="text-sm text-muted-foreground">
                {{ $t('product:idea.none_found') }}
            </p>
            <ul class="space-y-2" data-test="ideas">
                <li
                    v-for="i in ideas"
                    :key="i.id"
                    class="flex items-start gap-4 rounded-card border bg-card p-4"
                >
                    <VoteButton
                        :product-id="product.id"
                        :idea="i"
                        :disabled="!open"
                    />
                    <div class="min-w-0 flex-1 space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <Link
                                :href="
                                    IdeaController.idea.url([product.id, i.id])
                                "
                                class="font-medium underline-offset-4 hover:underline"
                                ><bdi>{{ i.title }}</bdi></Link
                            >
                            <StateBadge kind="idea" :state="i.state" />
                            <Badge v-if="i.outside" variant="outline">{{
                                $t('product:customers.outside')
                            }}</Badge>
                        </div>
                        <p
                            v-if="i.description"
                            class="line-clamp-2 text-sm"
                            dir="auto"
                        >
                            {{ i.description }}
                        </p>
                        <p
                            class="flex flex-wrap gap-x-3 text-sm text-muted-foreground"
                        >
                            <span v-if="i.customers">{{
                                $t('product:idea.asked_by', { n: i.customers })
                            }}</span>
                            <bdi>{{ i.author }}</bdi>
                            <span v-if="i.company" data-test="from">{{
                                $t('product:idea.from', { name: i.company })
                            }}</span>
                            <bdi>{{ formatDateTime(i.at) }}</bdi>
                        </p>
                    </div>
                </li>
            </ul>
            <nav
                v-if="more || by.page > 1"
                class="flex justify-between"
                :aria-label="$t('product:idea.pages')"
            >
                <Button
                    variant="secondary"
                    :disabled="props.by.page <= 1"
                    @click="go(props.by.page - 1)"
                    >{{ $t('product:idea.before') }}</Button
                >
                <Button
                    variant="secondary"
                    :disabled="!more"
                    @click="go(props.by.page + 1)"
                    >{{ $t('product:idea.after') }}</Button
                >
            </nav>
        </template>

        <PortalDialog
            v-if="may.manage"
            v-model:open="opening"
            :product-id="product.id"
            :now="customer_portal"
            :active="product.state === 'active'"
        />
        <IdeaDialog
            v-if="open"
            v-model:open="writing"
            :product-id="product.id"
            :customers="customers"
        />
    </div>
</template>
