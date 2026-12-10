<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { FileText, Layers3, Package } from 'lucide-vue-next';

const props = defineProps({
    active: { type: String, required: true },
});

const page = usePage();
const shopify = computed(() => page.props.shopify ?? {});
const tabs = [
    { key: 'blogs', label: 'Blogs', href: '/blogs', icon: FileText, description: 'Draft and published articles' },
    { key: 'collections', label: 'Collections', href: '/collections', icon: Layers3, description: 'Collection page content' },
    { key: 'products', label: 'Products', href: '/products', icon: Package, description: 'Product page content' },
];
const withContext = (href) => {
    const query = new URLSearchParams();
    if (shopify.value.shop) query.set('shop', shopify.value.shop);
    if (shopify.value.host) query.set('host', shopify.value.host);
    if (shopify.value.embedded) query.set('embedded', '1');

    return query.size ? `${href}?${query}` : href;
};
</script>

<template>
    <section class="mb-6">
        <div>
            <p class="text-xs font-black uppercase tracking-[0.18em] text-teal-700">Content workspace</p>
            <h2 class="mt-1 text-2xl font-black tracking-tight text-zinc-950">Content Optimization</h2>
            <p class="mt-1 text-sm text-zinc-500">Improve and manage every store content type from one place.</p>
        </div>
        <nav aria-label="Content types" class="mt-5 grid gap-2 rounded-2xl border border-zinc-200 bg-white p-2 shadow-sm sm:grid-cols-3">
            <Link
                v-for="tab in tabs"
                :key="tab.key"
                :href="withContext(tab.href)"
                class="flex items-center gap-3 rounded-xl px-4 py-3 transition"
                :class="props.active === tab.key ? 'bg-teal-50 text-teal-900 ring-1 ring-teal-200' : 'text-zinc-600 hover:bg-zinc-50 hover:text-zinc-950'"
            >
                <span class="grid size-9 shrink-0 place-items-center rounded-lg" :class="props.active === tab.key ? 'bg-teal-700 text-white' : 'bg-zinc-100 text-zinc-600'">
                    <component :is="tab.icon" class="size-4" />
                </span>
                <span class="min-w-0">
                    <strong class="block text-sm">{{ tab.label }}</strong>
                    <span class="block truncate text-xs opacity-70">{{ tab.description }}</span>
                </span>
            </Link>
        </nav>
    </section>
</template>
