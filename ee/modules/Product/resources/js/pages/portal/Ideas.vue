<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Info } from '@lucide/vue';
import { computed, ref } from 'vue';
import PortalIdeaController from '@/actions/Modules/Product/Http/PortalIdeaController';
import SelectField from '@/components/SelectField.vue';
import TextareaField from '@/components/TextareaField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import PortalVote from '../../components/PortalVote.vue';
import type { Errors, Named, PortalIdea } from '../../types';

/** Ideas a customer sent, and those the team shows to all customers (S-2071). */
const props = defineProps<{
    ideas: PortalIdea[];
    more: boolean;
    page: number;
    show: 'all' | 'ours';
    /** Products that take ideas now. */
    products: Named[];
    customers: Named[];
}>();

const writing = ref(false);
const form = useForm({
    product_id: props.products.length === 1 ? props.products[0].id : '',
    company_id: props.customers.length === 1 ? props.customers[0].id : '',
    title: '',
    description: '',
});
const errors = computed(() => form.errors as Errors);
const may = computed(
    () => props.products.length > 0 && props.customers.length > 0,
);
const first = computed(
    () => props.ideas.length === 0 && props.show === 'all' && props.page === 1,
);
const several = computed(() => props.customers.length > 1);
const to = (show: string, page: number) =>
    PortalIdeaController.index.url({
        query: {
            ...(show === 'ours' ? { show } : {}),
            ...(page > 1 ? { page } : {}),
        },
    });
const choice = (from: Named[]) => [
    { value: '', text: t('product:portal.choose') },
    ...from.map((n) => ({ value: n.id, text: n.name })),
];
</script>

<template>
    <Head :title="$t('product:portal.title')" />

    <div class="flex flex-wrap items-center gap-3">
        <h1 class="text-xl font-semibold">{{ $t('product:portal.title') }}</h1>
        <template v-if="!first">
            <Button
                v-for="s in ['all', 'ours']"
                :key="s"
                as-child
                size="sm"
                :variant="s === show ? 'secondary' : 'outline'"
                ><Link
                    :href="to(s, 1)"
                    :aria-current="s === show ? 'true' : undefined"
                    >{{ $t(`product:portal.show.${s}`) }}</Link
                ></Button
            >
            <Button
                v-if="may && !writing"
                class="ms-auto"
                data-test="write-idea"
                @click="writing = true"
                >{{ $t('product:portal.write') }}</Button
            >
        </template>
    </div>

    <aside
        class="flex items-start gap-3 rounded-lg border bg-muted/40 p-4 text-sm"
        data-test="what"
    >
        <Info class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
        <p>
            {{ $t('product:portal.what') }}
            <Link
                href="/portal/new"
                class="text-link underline underline-offset-4"
                >{{ $t('product:portal.new_request') }}</Link
            >
        </p>
    </aside>

    <p v-if="first" data-test="empty">
        <template v-if="may"
            >{{ $t('product:portal.empty') }}
            {{ $t('product:portal.when') }}</template
        >
        <template v-else>{{ $t('product:portal.empty_closed') }}</template>
    </p>

    <form
        v-if="may && (writing || first)"
        class="space-y-5 rounded-lg border p-4"
        data-test="idea-form"
        @submit.prevent="form.post(PortalIdeaController.store.url())"
    >
        <h2 class="font-medium">{{ $t('product:portal.write') }}</h2>
        <SelectField
            v-if="products.length > 1"
            v-model="form.product_id"
            name="product_id"
            :label="$t('product:portal.product')"
            :errors="errors"
            :options="choice(products)"
        />
        <p v-else class="text-sm text-muted-foreground">
            {{ $t('product:portal.product') }}:
            <bdi>{{ products[0].name }}</bdi>
            <span v-if="errors.product_id" role="alert" class="block">{{
                errors.product_id
            }}</span>
        </p>
        <SelectField
            v-if="several"
            v-model="form.company_id"
            name="company_id"
            :label="$t('product:portal.company')"
            :errors="errors"
            :options="choice(customers)"
        />
        <TextField
            v-model="form.title"
            name="title"
            required
            :maxlength="200"
            :label="$t('product:portal.idea_title')"
            :errors="errors"
        />
        <TextareaField
            v-model="form.description"
            name="description"
            :rows="5"
            :maxlength="10000"
            :label="$t('product:portal.idea_text')"
            :errors="errors"
        />
        <p class="text-sm text-muted-foreground">
            {{ $t('product:portal.who_reads') }}
        </p>
        <Button
            type="submit"
            :disabled="form.processing"
            data-test="send-idea"
            >{{ $t('product:portal.send') }}</Button
        >
    </form>

    <p v-if="!first && ideas.length === 0">
        {{ $t('product:portal.empty') }}
    </p>
    <ul
        v-if="ideas.length > 0"
        class="divide-y rounded-lg border"
        data-test="ideas"
    >
        <li v-for="i in ideas" :key="i.id" class="space-y-2 p-4">
            <div class="flex flex-wrap items-start gap-x-4 gap-y-1">
                <div class="min-w-0 flex-1 basis-60 space-y-1">
                    <Link
                        :href="PortalIdeaController.show.url(i.id)"
                        class="font-medium break-words underline-offset-4 hover:underline"
                        data-test="idea"
                        ><bdi>{{ i.title }}</bdi></Link
                    >
                    <p class="text-sm text-muted-foreground">
                        <bdi>{{ i.product }}</bdi>
                        <template v-if="i.ours">
                            ·
                            <bdi>{{
                                i.company || $t('product:portal.ours')
                            }}</bdi>
                        </template>
                    </p>
                </div>
                <Badge variant="secondary">{{
                    $t(`product:portal.state.${i.state}`)
                }}</Badge>
            </div>
            <p
                v-if="i.answer"
                class="line-clamp-2 border-s-2 border-primary ps-3 text-sm"
                dir="auto"
            >
                {{ i.answer }}
            </p>
            <PortalVote :idea="i" />
        </li>
    </ul>
    <nav
        v-if="more || page > 1"
        class="flex items-center gap-2 text-sm"
        :aria-label="$t('product:portal.pages')"
    >
        <Button v-if="page > 1" as-child size="sm" variant="outline"
            ><Link :href="to(show, page - 1)">{{
                $t('product:portal.before')
            }}</Link></Button
        >
        <Button v-if="more" as-child size="sm" variant="outline"
            ><Link :href="to(show, page + 1)">{{
                $t('product:portal.after')
            }}</Link></Button
        >
    </nav>
</template>
