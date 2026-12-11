<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import ContentOptimizationTabs from '@/Components/ContentOptimizationTabs.vue';
import PerformanceMeter from '@/Components/PerformanceMeter.vue';
import TablePagination from '@/Components/TablePagination.vue';
import { Check, CircleAlert, ExternalLink, ImageIcon, LoaderCircle, RefreshCw, Search, Sparkles, Tag, UploadCloud, WandSparkles, X } from 'lucide-vue-next';

const props = defineProps({ products: Object, filters: Object, credits: Object, planUsage: Object, productCreditCosts: Object, stores: Array, primaryStore: Object, filterOptions: Object, searchResearchConfigured: Boolean });
const selected = ref(null);
const editableTags = ref([]);
const tagInput = ref('');
const focusKeyword = ref('');
const creditBalance = ref(props.credits.balance ?? 0);
const contentError = ref('');
const contentStatus = ref('');
const generatingContent = ref(false);
const pushingContent = ref(false);
const syncingStore = ref(false);
const contentForm = ref({ base_title: '', base_description: '', description_style: 'balanced', use_search_research: false, research_query: '', generated_title: '', generated_description: '', generated_seo_title: '', generated_seo_description: '', handle: '' });
const filters = ref({ search: props.filters.search ?? '', store: props.filters.store ?? '', status: props.filters.status ?? '', type: props.filters.type ?? '', vendor: props.filters.vendor ?? '', per_page: Number(props.filters.per_page ?? props.products.per_page ?? 15) });

const plainDescription = (html) => String(html || '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
const slugify = (value) => String(value || '').toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 255);
const deriveKeyword = (product) => String(product?.product_type || '').trim().toLowerCase() || String(product?.title || '').toLowerCase().replace(/[^a-z0-9\s-]/g, '').split(/\s+/).filter((word) => word.length > 2).slice(0, 4).join(' ');
const containsKeyword = (value, keyword) => Boolean(keyword) && String(value || '').toLowerCase().includes(keyword.toLowerCase());

const analyzeProduct = (product, overrides = {}) => {
    const title = String(overrides.title ?? product?.generated_title ?? product?.title ?? '').trim();
    const description = plainDescription(overrides.description ?? product?.generated_description ?? product?.description ?? '');
    const seoTitle = String(overrides.seoTitle ?? product?.generated_seo_title ?? product?.seo_title ?? '').trim();
    const seoDescription = String(overrides.seoDescription ?? product?.generated_seo_description ?? product?.seo_description ?? '').trim();
    const handle = String(overrides.handle ?? product?.handle ?? '').trim();
    const tags = overrides.tags ?? product?.tags ?? [];
    const keyword = String(overrides.keyword ?? deriveKeyword(product)).trim();
    const checks = [
        { key: 'title', label: 'Product title is 30–70 characters', passed: title.length >= 30 && title.length <= 70, fixable: true },
        { key: 'description', label: 'Description contains at least 120 characters', passed: description.length >= 120, fixable: false },
        { key: 'seo_title', label: 'SEO title is 30–60 characters', passed: seoTitle.length >= 30 && seoTitle.length <= 60, fixable: true },
        { key: 'seo_description', label: 'Meta description is 120–160 characters', passed: seoDescription.length >= 120 && seoDescription.length <= 160, fixable: true },
        { key: 'handle', label: 'Search-friendly URL handle is set', passed: Boolean(handle), fixable: true },
        { key: 'image', label: 'A product image is available', passed: Boolean(product?.image_url), fixable: false },
        { key: 'tags', label: 'At least three relevant tags are assigned', passed: tags.length >= 3, fixable: true },
        { key: 'product_type', label: 'Product type is assigned', passed: Boolean(product?.product_type), fixable: false },
        { key: 'keyword_title', label: 'Primary keyword appears in the title', passed: containsKeyword(title, keyword), fixable: true },
        { key: 'keyword_description', label: 'Primary keyword appears in the description', passed: containsKeyword(description, keyword), fixable: false },
    ];
    const sections = {
        Content: (title ? 35 : 0) + (description.length >= 120 ? 65 : description.length >= 60 ? 38 : description ? 18 : 0),
        Metadata: (seoTitle.length >= 30 && seoTitle.length <= 60 ? 50 : seoTitle ? 25 : 0) + (seoDescription.length >= 120 && seoDescription.length <= 160 ? 50 : seoDescription ? 25 : 0),
        Discovery: (handle ? 30 : 0) + (tags.length >= 3 ? 25 : tags.length ? 12 : 0) + (containsKeyword(title, keyword) ? 25 : 0) + (containsKeyword(description, keyword) ? 20 : 0),
        Media: product?.image_url ? 100 : 0,
    };
    const score = Math.round((sections.Content * 0.4) + (sections.Metadata * 0.25) + (sections.Discovery * 0.25) + (sections.Media * 0.1));
    return { title, description, seoTitle, seoDescription, handle, tags, keyword, checks, sections, score };
};

const selectedAnalysis = computed(() => analyzeProduct(selected.value, { title: contentForm.value.generated_title, description: contentForm.value.generated_description, seoTitle: contentForm.value.generated_seo_title, seoDescription: contentForm.value.generated_seo_description, handle: contentForm.value.handle, tags: editableTags.value, keyword: focusKeyword.value }));
const completedChecks = computed(() => selectedAnalysis.value.checks.filter((check) => check.passed).length);
const keywordCoverage = computed(() => {
    const analysis = selectedAnalysis.value;
    return [
        { label: 'Product title', covered: containsKeyword(analysis.title, analysis.keyword) },
        { label: 'Description', covered: containsKeyword(analysis.description, analysis.keyword) },
        { label: 'SEO title', covered: containsKeyword(analysis.seoTitle, analysis.keyword) },
        { label: 'Meta description', covered: containsKeyword(analysis.seoDescription, analysis.keyword) },
        { label: 'URL handle', covered: containsKeyword(analysis.handle.replace(/-/g, ' '), analysis.keyword) },
    ];
});
const suggestedTags = computed(() => {
    if (!selected.value) return [];
    const candidates = [selected.value.product_type, selected.value.vendor, ...(selected.value.collections || []).map((collection) => collection.title), ...focusKeyword.value.split(/\s+/)].map((value) => String(value || '').trim()).filter((value) => value.length > 2);
    return [...new Map(candidates.map((value) => [value.toLowerCase(), value])).values()].filter((value) => !editableTags.value.some((tag) => tag.toLowerCase() === value.toLowerCase())).slice(0, 8);
});

const productCountLabel = computed(() => `${props.products.total ?? props.products.data.length} synced products`);
const selectedStyleCost = computed(() => props.productCreditCosts[contentForm.value.description_style] ?? props.productCreditCosts.balanced);
const hasEnoughCredits = computed(() => selectedStyleCost.value <= creditBalance.value);
const productMetric = computed(() => props.planUsage?.metrics?.product_descriptions ?? null);
const productUrl = (product) => {
    if (!product || !['active', 'published'].includes(String(product.status || '').toLowerCase())) return '';
    if (product.url) return product.url;
    const baseUrl = product.store?.shop_url || (product.store?.shop_domain ? `https://${product.store.shop_domain}` : '');
    return baseUrl && product.handle ? `${baseUrl.replace(/\/$/, '')}/products/${product.handle}` : '';
};
const scoreColor = (score) => score >= 80 ? 'text-emerald-700' : score >= 60 ? 'text-amber-700' : 'text-rose-700';
const scoreRing = (score) => score >= 80 ? 'border-emerald-500' : score >= 60 ? 'border-amber-500' : 'border-rose-500';
const productContentState = (product) => product.shopify_content_pushed_at ? 'Optimized' : product.generated_description ? 'Draft ready' : plainDescription(product.description).length >= 120 ? 'Synced' : 'Needs work';
const contentBadgeClass = (product) => productContentState(product) === 'Optimized' ? 'badge-published' : productContentState(product) === 'Draft ready' ? 'badge-generated' : productContentState(product) === 'Needs work' ? 'badge-rejected' : 'badge-completed';

const applyFilters = () => router.get('/products', filters.value, { preserveState: true, preserveScroll: true });
const resetFilters = () => { filters.value = { search: '', store: '', status: '', type: '', vendor: '', per_page: 15 }; router.get('/products', {}, { preserveState: true, preserveScroll: true }); };
const changePage = (page) => router.get('/products', { ...filters.value, page }, { preserveState: true, preserveScroll: true });
const changePerPage = (perPage) => { filters.value.per_page = perPage; router.get('/products', { ...filters.value, page: 1 }, { preserveState: true, preserveScroll: true }); };
const replaceProduct = (product) => { const index = props.products.data.findIndex((item) => item.id === product.id); if (index !== -1) props.products.data[index] = product; selected.value = product; };
const openProduct = (product) => {
    selected.value = product; contentError.value = ''; contentStatus.value = ''; editableTags.value = [...(product.tags || [])]; focusKeyword.value = deriveKeyword(product);
    contentForm.value = { base_title: product.title || '', base_description: plainDescription(product.description), description_style: product.generated_description_style || 'balanced', use_search_research: false, research_query: product.title || '', generated_title: product.generated_title || product.title || '', generated_description: product.generated_description || product.description || '', generated_seo_title: product.generated_seo_title || product.seo_title || '', generated_seo_description: product.generated_seo_description || product.seo_description || '', handle: product.handle || slugify(product.title) };
};
const addTag = (tag = tagInput.value) => { const value = String(tag || '').trim(); if (value && !editableTags.value.some((item) => item.toLowerCase() === value.toLowerCase())) editableTags.value.push(value); tagInput.value = ''; };
const removeTag = (tag) => { editableTags.value = editableTags.value.filter((item) => item !== tag); };
const applyFix = (key) => {
    const title = contentForm.value.generated_title || selected.value?.title || '';
    const description = plainDescription(contentForm.value.generated_description || selected.value?.description || '');
    if (key === 'title') { const suffix = selected.value?.product_type && !title.toLowerCase().includes(selected.value.product_type.toLowerCase()) ? ` – ${selected.value.product_type}` : ''; contentForm.value.generated_title = `${title}${suffix}`.slice(0, 70); }
    if (key === 'seo_title') contentForm.value.generated_seo_title = title.slice(0, 60);
    if (key === 'seo_description') contentForm.value.generated_seo_description = description.slice(0, 157).replace(/\s+\S*$/, '').trim();
    if (key === 'handle') contentForm.value.handle = slugify(title);
    if (key === 'tags') suggestedTags.value.slice(0, Math.max(0, 3 - editableTags.value.length)).forEach(addTag);
    if (key === 'keyword_title' && focusKeyword.value && !containsKeyword(title, focusKeyword.value)) contentForm.value.generated_title = `${focusKeyword.value}: ${title}`.slice(0, 70);
    contentStatus.value = 'Suggestion applied. Review the updated field before pushing it to Shopify.';
};
const fixAvailableIssues = () => selectedAnalysis.value.checks.filter((check) => !check.passed && check.fixable).forEach((check) => applyFix(check.key));
const syncStore = () => { if (!props.primaryStore?.id) return; syncingStore.value = true; router.post(`/stores/${props.primaryStore.id}/sync`, {}, { preserveScroll: true, onFinish: () => syncingStore.value = false }); };
const generateContent = async () => {
    if (!selected.value || !hasEnoughCredits.value) return;
    contentError.value = ''; contentStatus.value = ''; generatingContent.value = true;
    try {
        const response = await window.axios.post(`/products/${selected.value.id}/generate-content`, { base_title: contentForm.value.generated_title || contentForm.value.base_title, base_description: plainDescription(contentForm.value.generated_description) || contentForm.value.base_description, description_style: contentForm.value.description_style, use_search_research: contentForm.value.use_search_research, research_query: contentForm.value.research_query }, { headers: { Accept: 'application/json' } });
        const product = response.data.product; replaceProduct(product); contentForm.value.generated_title = product.generated_title || ''; contentForm.value.generated_description = product.generated_description || ''; contentForm.value.generated_seo_title = product.generated_seo_title || ''; contentForm.value.generated_seo_description = product.generated_seo_description || ''; contentForm.value.handle ||= slugify(product.generated_title); creditBalance.value = Math.max(0, creditBalance.value - selectedStyleCost.value); contentStatus.value = 'AI suggestions are ready. Review and edit them before pushing to Shopify.';
    } catch (error) { contentError.value = error.response?.data?.message ?? 'Product content generation failed.'; } finally { generatingContent.value = false; }
};
const pushContent = async (publish = false) => {
    if (!selected.value) return;
    contentError.value = ''; contentStatus.value = ''; pushingContent.value = true;
    try {
        const response = await window.axios.post(`/products/${selected.value.id}/push-content`, { generated_title: contentForm.value.generated_title, generated_description: contentForm.value.generated_description, generated_seo_title: contentForm.value.generated_seo_title, generated_seo_description: contentForm.value.generated_seo_description, handle: contentForm.value.handle, tags: editableTags.value, publish }, { headers: { Accept: 'application/json' } });
        replaceProduct(response.data.product); contentStatus.value = response.data.message;
    } catch (error) { contentError.value = error.response?.data?.message ?? 'Product push to Shopify failed.'; } finally { pushingContent.value = false; }
};
</script>

<template>
    <Head title="Content Optimization · Products" />
    <AppLayout>
        <template #title>Content Optimization</template>
        <ContentOptimizationTabs active="products" />

        <section class="panel overflow-hidden">
            <div class="panel-header flex flex-wrap items-center justify-between gap-3">
                <div><h2 class="text-base font-black text-zinc-950">Products</h2><p class="text-xs text-zinc-500">{{ productCountLabel }} · Review scores, improve content, and push approved changes to Shopify.</p></div>
                <div class="flex flex-wrap items-center gap-2"><div v-if="productMetric" class="rounded-lg border border-zinc-200 bg-zinc-50 px-3 py-2 text-xs font-semibold text-zinc-700">{{ productMetric.used }}/{{ productMetric.limit ?? 'Unlimited' }} generations used</div><button v-if="props.primaryStore?.id" class="btn btn-secondary" type="button" :disabled="syncingStore" @click="syncStore"><LoaderCircle v-if="syncingStore" class="size-4 animate-spin" /><RefreshCw v-else class="size-4" />Sync Shopify</button><Link href="/stores" class="btn btn-secondary">Store center</Link></div>
            </div>
            <div class="panel-body border-b border-zinc-200"><div class="grid gap-3 lg:grid-cols-[1.5fr_repeat(4,1fr)_auto]"><div><label>Search</label><div class="relative"><Search class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-zinc-400" /><input v-model="filters.search" class="pl-9" placeholder="Search products" @keyup.enter="applyFilters" /></div></div><div><label>Store</label><select v-model="filters.store"><option value="">All stores</option><option v-for="store in props.stores" :key="store.id" :value="store.id">{{ store.name }}</option></select></div><div><label>Status</label><select v-model="filters.status"><option value="">Any status</option><option v-for="status in props.filterOptions.statuses" :key="status" :value="status">{{ status }}</option></select></div><div><label>Type</label><select v-model="filters.type"><option value="">Any type</option><option v-for="type in props.filterOptions.types" :key="type" :value="type">{{ type }}</option></select></div><div><label>Vendor</label><select v-model="filters.vendor"><option value="">Any vendor</option><option v-for="vendor in props.filterOptions.vendors" :key="vendor" :value="vendor">{{ vendor }}</option></select></div><div class="flex items-end gap-2"><button class="btn btn-primary" type="button" @click="applyFilters">Apply</button><button class="btn btn-secondary" type="button" @click="resetFilters">Reset</button></div></div></div>
            <div class="table-wrap"><table class="data-table"><thead><tr><th class="w-24">Score</th><th>Product</th><th>Primary keyword</th><th>Type & vendor</th><th>Status</th><th>Optimization</th><th class="w-32">Actions</th></tr></thead><tbody><tr v-for="product in props.products.data" :key="product.id" class="cursor-pointer hover:bg-teal-50/40" @click="openProduct(product)"><td><div class="grid size-14 place-items-center rounded-full border-[5px] bg-white font-black" :class="[scoreRing(analyzeProduct(product).score), scoreColor(analyzeProduct(product).score)]">{{ analyzeProduct(product).score }}</div></td><td><div class="flex items-center gap-3"><img v-if="product.image_url" :src="product.image_url" :alt="product.title" class="size-14 rounded-lg border border-zinc-200 object-cover" /><div v-else class="grid size-14 place-items-center rounded-lg border border-dashed border-zinc-300"><ImageIcon class="size-5 text-zinc-400" /></div><div><div class="max-w-md font-bold text-zinc-950">{{ product.title }}</div><div class="mt-1 text-xs text-zinc-500">{{ product.handle || 'No URL handle' }} · {{ (product.tags || []).length }} tags</div></div></div></td><td><span class="rounded-full bg-violet-50 px-2.5 py-1 text-xs font-bold text-violet-700">{{ deriveKeyword(product) || 'Add keyword' }}</span></td><td><div class="text-sm font-semibold text-zinc-800">{{ product.product_type || 'No type' }}</div><div class="text-xs text-zinc-500">{{ product.vendor || 'No vendor' }}</div></td><td><span class="badge" :class="`badge-${product.status || 'draft'}`">{{ product.status || 'unknown' }}</span></td><td><span class="badge" :class="contentBadgeClass(product)">{{ productContentState(product) }}</span></td><td @click.stop><div class="flex gap-2"><button class="btn btn-secondary" type="button" @click="openProduct(product)">Optimize</button><a v-if="productUrl(product)" class="btn btn-secondary !px-2" :href="productUrl(product)" target="_blank" rel="noreferrer"><ExternalLink class="size-4" /></a></div></td></tr><tr v-if="!props.products.data.length"><td colspan="7" class="text-zinc-500">No products match the current filters.</td></tr></tbody></table></div>
            <TablePagination v-if="(props.products.total ?? 0) > 0" :current-page="props.products.current_page" :last-page="props.products.last_page" :from="props.products.from ?? 0" :to="props.products.to ?? 0" :total="props.products.total ?? 0" :per-page="Number(filters.per_page)" :per-page-options="[10, 15, 25, 50, 100]" @page="changePage" @per-page="changePerPage" />
        </section>

        <div v-if="selected" class="fixed inset-0 z-50 bg-zinc-950/60 p-2 sm:p-4" @click.self="selected = null">
            <section class="mx-auto flex h-full max-h-[96vh] w-full max-w-[1500px] flex-col overflow-hidden rounded-2xl bg-zinc-50 shadow-2xl">
                <header class="flex shrink-0 items-center justify-between border-b border-zinc-200 bg-white px-5 py-4"><div class="min-w-0"><div class="flex items-center gap-2"><h2 class="truncate text-lg font-black text-zinc-950">Optimize product</h2><span class="badge" :class="`badge-${selected.status || 'draft'}`">{{ selected.status || 'unknown' }}</span></div><p class="truncate text-xs text-zinc-500">{{ selected.title }}</p></div><div class="flex items-center gap-2"><a v-if="productUrl(selected)" class="btn btn-secondary" :href="productUrl(selected)" target="_blank" rel="noreferrer"><ExternalLink class="size-4" />View product</a><button class="btn btn-secondary !px-3" type="button" @click="selected = null"><X class="size-5" /></button></div></header>
                <div class="grid min-h-0 flex-1 overflow-hidden xl:grid-cols-[minmax(0,1fr)_370px]">
                    <main class="overflow-y-auto p-5 sm:p-7">
                        <div v-if="contentError" class="mb-4 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm font-semibold text-rose-800">{{ contentError }}</div><div v-if="contentStatus" class="mb-4 rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm font-semibold text-emerald-800">{{ contentStatus }}</div>
                        <section class="rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm"><div class="mb-5 flex flex-wrap items-center justify-between gap-3"><div><h3 class="text-lg font-black text-zinc-950">Product content</h3><p class="text-sm text-zinc-500">Edit the customer-facing title and description.</p></div><div class="flex items-center gap-2"><select v-model="contentForm.description_style" class="!w-auto"><option value="short">Short</option><option value="balanced">Balanced</option><option value="bullets">Bullet points</option><option value="long">Long</option></select><button class="btn btn-secondary" type="button" :disabled="generatingContent || !hasEnoughCredits" @click="generateContent"><LoaderCircle v-if="generatingContent" class="size-4 animate-spin" /><Sparkles v-else class="size-4" />Generate suggestions · {{ selectedStyleCost }}</button></div></div><label>Product title <span class="float-right text-xs font-normal text-zinc-400">{{ contentForm.generated_title.length }}/70</span></label><input v-model="contentForm.generated_title" class="!h-12 !text-base !font-semibold" /><div class="mt-5"><label>Product description <span class="float-right text-xs font-normal text-zinc-400">{{ plainDescription(contentForm.generated_description).length }} characters</span></label><textarea v-model="contentForm.generated_description" class="min-h-[320px] !leading-7" /></div><div class="mt-4 rounded-xl border border-violet-200 bg-violet-50 p-3"><label class="flex cursor-pointer gap-3 text-sm font-semibold"><input v-model="contentForm.use_search_research" type="checkbox" class="mt-1" :disabled="!searchResearchConfigured" /><span>Use live search research<span class="block text-xs font-normal text-zinc-500">Improve topical coverage while keeping Shopify data as the factual source.</span></span></label><input v-if="contentForm.use_search_research" v-model="contentForm.research_query" class="mt-3" placeholder="Research query" /></div></section>
                        <section class="mt-5 rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm"><div class="flex items-center justify-between gap-3"><div><h3 class="text-base font-black text-zinc-950">Product tags</h3><p class="text-sm text-zinc-500">Organize the product and strengthen store discovery.</p></div><Tag class="size-5 text-teal-700" /></div><div class="mt-4 flex min-h-12 flex-wrap items-center gap-2 rounded-xl border border-zinc-300 px-3 py-2"><span v-for="tag in editableTags" :key="tag" class="inline-flex items-center gap-1 rounded-full bg-zinc-100 px-3 py-1.5 text-sm font-semibold">{{ tag }}<button type="button" class="text-zinc-400 hover:text-rose-600" @click="removeTag(tag)">×</button></span><input v-model="tagInput" class="!h-8 !min-w-36 !flex-1 !border-0 !p-1 !shadow-none" placeholder="Add a tag" @keyup.enter.prevent="addTag()" /></div><div v-if="suggestedTags.length" class="mt-3 flex flex-wrap items-center gap-2"><span class="text-xs font-bold uppercase tracking-wide text-zinc-500">Suggestions</span><button v-for="tag in suggestedTags" :key="tag" type="button" class="rounded-full border border-teal-200 bg-teal-50 px-3 py-1.5 text-xs font-bold text-teal-800 hover:bg-teal-700 hover:text-white" @click="addTag(tag)">+ {{ tag }}</button></div></section>
                        <section class="mt-5 rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm"><h3 class="text-base font-black text-zinc-950">Search engine listing</h3><p class="mt-1 text-sm text-zinc-500">Control how this product can appear in search results.</p><div class="mt-5 grid gap-4 md:grid-cols-2"><div><label>SEO title <span class="float-right text-xs font-normal text-zinc-400">{{ contentForm.generated_seo_title.length }}/60</span></label><input v-model="contentForm.generated_seo_title" /></div><div><label>URL handle</label><div class="flex items-center rounded-md border border-zinc-300 bg-white focus-within:ring-2 focus-within:ring-teal-200"><span class="pl-3 text-sm text-zinc-400">/products/</span><input v-model="contentForm.handle" class="!border-0 !shadow-none" /></div></div></div><div class="mt-4"><label>Meta description <span class="float-right text-xs font-normal text-zinc-400">{{ contentForm.generated_seo_description.length }}/160</span></label><textarea v-model="contentForm.generated_seo_description" class="min-h-24" /></div><div class="mt-5 rounded-xl border border-zinc-200 bg-zinc-50 p-4"><div class="text-xs text-emerald-700">{{ selected.store?.shop_domain || 'your-store.com' }}</div><div class="mt-1 text-lg text-blue-700">{{ contentForm.generated_seo_title || contentForm.generated_title }}</div><p class="mt-1 text-sm text-zinc-600">{{ contentForm.generated_seo_description || plainDescription(contentForm.generated_description).slice(0, 160) }}</p></div></section>
                        <footer class="sticky bottom-0 mt-5 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-zinc-200 bg-white/95 p-4 shadow-lg backdrop-blur"><div class="text-xs text-zinc-500"><strong class="text-zinc-900">{{ creditBalance.toLocaleString() }}</strong> credits remaining · Changes stay private until pushed.</div><div class="flex gap-2"><button class="btn btn-secondary" type="button" :disabled="pushingContent" @click="pushContent(false)"><LoaderCircle v-if="pushingContent" class="size-4 animate-spin" /><UploadCloud v-else class="size-4" />Push to Shopify</button><button v-if="String(selected.status).toLowerCase() === 'draft'" class="btn btn-primary" type="button" :disabled="pushingContent" @click="pushContent(true)"><UploadCloud class="size-4" />Push & publish</button></div></footer>
                    </main>
                    <aside class="overflow-y-auto border-l border-zinc-200 bg-white p-5">
                        <img v-if="selected.image_url" :src="selected.image_url" :alt="selected.title" class="aspect-[4/3] w-full rounded-2xl border border-zinc-200 object-contain" /><div v-else class="grid aspect-[4/3] w-full place-items-center rounded-2xl border border-dashed border-zinc-300 bg-zinc-50"><ImageIcon class="size-10 text-zinc-300" /></div>
                        <div class="mt-5 rounded-2xl border border-zinc-200 p-4 shadow-sm"><PerformanceMeter :score="selectedAnalysis.score" title="Product performance" :segments="4" /><div class="mt-2 grid grid-cols-2 gap-2"><div v-for="(value, label) in selectedAnalysis.sections" :key="label" class="rounded-xl bg-zinc-50 p-3"><div class="flex items-center justify-between text-xs"><span class="font-semibold text-zinc-600">{{ label }}</span><strong :class="scoreColor(value)">{{ value }}</strong></div><div class="mt-2 h-1.5 overflow-hidden rounded-full bg-zinc-200"><div class="h-full rounded-full bg-teal-600" :style="{ width: `${value}%` }" /></div></div></div></div>
                        <div class="mt-5 rounded-2xl border border-zinc-200 p-4 shadow-sm"><div class="flex items-center justify-between gap-3"><div><h3 class="font-black text-zinc-950">SEO checklist</h3><p class="text-xs text-zinc-500">{{ completedChecks }}/{{ selectedAnalysis.checks.length }} checks complete</p></div><button v-if="selectedAnalysis.checks.some((check) => !check.passed && check.fixable)" type="button" class="text-xs font-bold text-teal-700" @click="fixAvailableIssues"><WandSparkles class="mr-1 inline size-4" />Fix available</button></div><div class="mt-4 space-y-3"><div v-for="check in selectedAnalysis.checks" :key="check.key" class="flex items-start gap-2"><span class="mt-0.5 grid size-5 shrink-0 place-items-center rounded-full" :class="check.passed ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-50 text-amber-600'"><Check v-if="check.passed" class="size-3.5" /><CircleAlert v-else class="size-3.5" /></span><span class="flex-1 text-sm" :class="check.passed ? 'text-zinc-500' : 'font-semibold text-zinc-800'">{{ check.label }}</span><button v-if="!check.passed && check.fixable" type="button" class="text-xs font-bold text-teal-700" @click="applyFix(check.key)">Fix</button></div></div></div>
                        <div class="mt-5 rounded-2xl border border-zinc-200 p-4 shadow-sm"><h3 class="font-black text-zinc-950">Keyword coverage</h3><label class="mt-3 block">Primary keyword</label><input v-model="focusKeyword" placeholder="Add target keyword" /><div class="mt-4 space-y-2"><div v-for="item in keywordCoverage" :key="item.label" class="flex items-center justify-between text-sm"><span class="text-zinc-600">{{ item.label }}</span><span class="rounded-full px-2 py-1 text-xs font-bold" :class="item.covered ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'">{{ item.covered ? 'Covered' : 'Missing' }}</span></div></div></div>
                    </aside>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
