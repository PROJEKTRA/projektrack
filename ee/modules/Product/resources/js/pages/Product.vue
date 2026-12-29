<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import ProductController from '@/actions/Modules/Product/Http/ProductController';
import FormDialog from '@/components/FormDialog.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import CheckList from '../components/CheckList.vue';
import ProductDialog from '../components/ProductDialog.vue';
import ProductHead from '../components/ProductHead.vue';
import type { Errors, Named, Product } from '../types';

const props = defineProps<{
    product: Product;
    may: { manage: boolean };
    projects?: Named[];
    people?: Named[];
    colors?: string[];
    measures?: string[];
    needs?: string[];
}>();

defineOptions({
    layout: (page: { product: Product }) => ({
        breadcrumbs: [
            { title: t('product:title'), href: ProductController.index() },
            {
                title: page.product.name,
                href: ProductController.overview(page.product.id),
            },
        ],
    }),
});

const editing = ref(false);
const choosing = ref(false);
const form = useForm({ projects: [] as string[] });

function choose(): void {
    form.clearErrors();
    form.projects = props.product.projects.map((p) => p.id);
    choosing.value = true;
}

function keep(): void {
    form.put(ProductController.projects.url(props.product.id), {
        preserveScroll: true,
        onSuccess: () => (choosing.value = false),
    });
}

function close(closed: boolean): void {
    if (!closed || window.confirm(t('product:close_ask'))) {
        router.put(
            ProductController.close.url(props.product.id),
            { closed },
            { preserveScroll: true },
        );
    }
}
</script>

<template>
    <Head :title="product.name" />

    <div class="space-y-6 px-4 py-6">
        <ProductHead :product="product" current="overview">
            <template v-if="may.manage">
                <template v-if="product.state === 'active'">
                    <Button
                        variant="secondary"
                        data-test="edit-product"
                        @click="editing = true"
                        >{{ $t('product:edit') }}</Button
                    >
                    <Button
                        variant="ghost"
                        data-test="close-product"
                        @click="close(true)"
                        >{{ $t('product:close') }}</Button
                    >
                </template>
                <Button
                    v-else
                    variant="secondary"
                    data-test="open-product"
                    @click="close(false)"
                    >{{ $t('product:open') }}</Button
                >
            </template>
        </ProductHead>

        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
            <div class="min-w-0 space-y-6">
                <p
                    v-if="product.description"
                    class="whitespace-pre-line"
                    dir="auto"
                >
                    {{ product.description }}
                </p>
            </div>
            <aside
                class="space-y-5 self-start rounded-card border bg-card p-5 text-sm"
            >
                <div>
                    <h2 class="text-muted-foreground">
                        {{ $t('product:field.responsible') }}
                    </h2>
                    <p>
                        <bdi>{{
                            product.responsible?.name ?? $t('product:nobody')
                        }}</bdi>
                    </p>
                </div>
                <div>
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="text-muted-foreground">
                            {{ $t('product:field.projects') }}
                        </h2>
                        <Button
                            v-if="may.manage && product.state === 'active'"
                            size="sm"
                            variant="ghost"
                            data-test="choose-projects"
                            @click="choose"
                            >{{ $t('product:choose_projects') }}</Button
                        >
                    </div>
                    <ul v-if="product.projects.length" class="space-y-1">
                        <li v-for="p in product.projects" :key="p.id">
                            <bdi>{{ p.name }}</bdi>
                        </li>
                    </ul>
                    <p v-else>{{ $t('product:no_projects') }}</p>
                </div>
            </aside>
        </div>
    </div>

    <template v-if="may.manage">
        <ProductDialog
            v-model:open="editing"
            :product="product"
            :projects="projects ?? []"
            :people="people ?? []"
            :colors="colors ?? []"
            :measures="measures ?? []"
            :needs="needs ?? []"
            self=""
        />
        <FormDialog
            v-model:open="choosing"
            :title="$t('product:choose_projects')"
            :description="$t('product:projects_hint')"
            :save="$t('core:common.save')"
            :processing="form.processing"
            @submit="keep"
        >
            <CheckList
                v-model="form.projects"
                class="sm:col-span-2"
                :label="$t('product:field.projects')"
                :options="projects ?? []"
                :error="(form.errors as Errors).projects"
            />
        </FormDialog>
    </template>
</template>
