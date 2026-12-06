<script setup>
import { computed, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { ExternalLink, LoaderCircle, Plus, RefreshCw, Search, Trash2 } from 'lucide-vue-next';

const props = defineProps({ stores: Array, competitors: Array, searchConfigured: Boolean });
const page = usePage();
const busy = ref(false);
const form = ref({ shopify_store_id: props.stores?.[0]?.id ?? '', name: '', url: '' });
const error = computed(() => page.props.errors?.discovery || page.props.errors?.analysis || page.props.errors?.url || '');
const add = () => router.post('/competitors', form.value, { preserveScroll: true, onSuccess: () => { form.value.name = ''; form.value.url = ''; } });
const discover = () => {
    if (!form.value.shopify_store_id) return;
    busy.value = true;
    router.post('/competitors/discover', { shopify_store_id: form.value.shopify_store_id }, { preserveScroll: true, onFinish: () => busy.value = false });
};
const metric = (competitor, key) => competitor.analysis?.search_metrics?.[key] ?? '—';
</script>

<template>
    <Head title="Competitors" />
    <AppLayout>
        <template #title>Competitors</template>
        <template #subtitle>Find real search competitors, then compare only the metrics that help you decide what to improve.</template>

        <div class="space-y-5">
            <section class="panel p-5">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h2 class="text-lg font-bold text-zinc-950">Competitor discovery</h2>
                        <p class="mt-1 text-sm text-zinc-600">Add a known competitor or let the system find up to five domains with overlapping Google rankings.</p>
                    </div>
                    <span class="badge" :class="searchConfigured ? 'badge-completed' : 'badge-pending'">{{ searchConfigured ? 'Search connected' : 'Search setup needed' }}</span>
                </div>

                <div v-if="error" class="mt-4 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm font-semibold text-amber-900">{{ error }}</div>

                <div class="mt-5 grid gap-3 lg:grid-cols-[220px_1fr_1fr_auto]">
                    <div><label>Store</label><select v-model="form.shopify_store_id"><option v-for="store in stores" :key="store.id" :value="store.id">{{ store.name }}</option></select></div>
                    <div><label>Competitor name (optional)</label><input v-model="form.name" placeholder="Example: Acme Jewelry" /></div>
                    <div><label>Website</label><input v-model="form.url" type="url" placeholder="https://competitor.com" /></div>
                    <div class="flex items-end"><button class="btn btn-secondary w-full" type="button" :disabled="!form.url" @click="add"><Plus class="size-4" /> Add</button></div>
                </div>

                <button class="btn btn-primary mt-4" type="button" :disabled="busy || !searchConfigured" @click="discover">
                    <LoaderCircle v-if="busy" class="size-4 animate-spin" /><Search v-else class="size-4" /> Auto-detect competitors
                </button>
                <p v-if="!searchConfigured" class="mt-2 text-xs text-zinc-500">Manual competitors work now. Add DataForSEO credentials in Admin Settings to enable automatic discovery and traffic/keyword estimates.</p>
            </section>

            <section class="panel overflow-hidden">
                <div class="border-b border-zinc-200 px-5 py-4"><h2 class="font-bold text-zinc-950">Competitors ({{ competitors.length }})</h2></div>
                <div v-if="!competitors.length" class="p-8 text-center text-sm text-zinc-500">No competitors yet. Add one above or run automatic discovery.</div>
                <div v-else class="divide-y divide-zinc-200">
                    <article v-for="competitor in competitors" :key="competitor.id" class="p-5">
                        <div class="flex flex-wrap items-start justify-between gap-4">
                            <div>
                                <div class="flex flex-wrap items-center gap-2"><h3 class="font-bold text-zinc-950">{{ competitor.name || competitor.domain }}</h3><span class="badge bg-zinc-100 text-zinc-700">{{ competitor.source === 'system' ? `${competitor.confidence}% match` : 'Merchant added' }}</span></div>
                                <p class="mt-1 text-sm text-zinc-600">{{ competitor.reason }}</p>
                                <a :href="competitor.url" target="_blank" rel="noopener noreferrer" class="mt-2 inline-flex items-center gap-1 text-xs font-semibold text-teal-800">{{ competitor.domain }} <ExternalLink class="size-3" /></a>
                            </div>
                            <div class="flex gap-2">
                                <button class="btn btn-secondary" type="button" :disabled="!searchConfigured" @click="router.post(`/competitors/${competitor.id}/analyze`, {}, { preserveScroll: true })"><RefreshCw class="size-4" /> Analyze</button>
                                <button class="editor-tool" type="button" aria-label="Remove competitor" @click="router.delete(`/competitors/${competitor.id}`, { preserveScroll: true })"><Trash2 class="size-4" /></button>
                            </div>
                        </div>
                        <div class="mt-4 grid grid-cols-2 gap-2 md:grid-cols-4">
                            <div class="rounded-md bg-zinc-50 p-3"><div class="text-xs text-zinc-500">Shared keywords</div><div class="font-bold text-zinc-950">{{ metric(competitor, 'shared_keywords') }}</div></div>
                            <div class="rounded-md bg-zinc-50 p-3"><div class="text-xs text-zinc-500">Ranking keywords</div><div class="font-bold text-zinc-950">{{ metric(competitor, 'ranking_keywords') }}</div></div>
                            <div class="rounded-md bg-zinc-50 p-3"><div class="text-xs text-zinc-500">Est. organic traffic</div><div class="font-bold text-zinc-950">{{ metric(competitor, 'estimated_organic_traffic') }}</div></div>
                            <div class="rounded-md bg-zinc-50 p-3"><div class="text-xs text-zinc-500">Avg. position</div><div class="font-bold text-zinc-950">{{ metric(competitor, 'average_position') }}</div></div>
                        </div>
                        <p v-if="competitor.analysis?.interpretation" class="mt-3 text-sm text-zinc-700">{{ competitor.analysis.interpretation }}</p>
                    </article>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
