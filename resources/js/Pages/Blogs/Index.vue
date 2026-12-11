<script setup>
import { reactive, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import ContentOptimizationTabs from '@/Components/ContentOptimizationTabs.vue';
import ScoreRing from '@/Components/ScoreRing.vue';
import { CheckCircle, Edit3, RefreshCw, Send, Trash2 } from 'lucide-vue-next';

const props = defineProps({
    blogs: Object,
    stores: Array,
    filters: Object,
    statuses: Array,
});

const selected = ref([]);
const filters = reactive({
    status: props.filters.status ?? '',
    keyword: props.filters.keyword ?? '',
});

const applyFilters = () => router.get('/blogs', filters, { preserveState: true, preserveScroll: true });
const approve = (blog) => router.post(`/blogs/${blog.id}/approve`, {}, { preserveScroll: true });
const publish = (blog) => router.post(`/blogs/${blog.id}/publish`, {}, { preserveScroll: true });
const syncFromShopify = (blog) => router.post(`/blogs/${blog.id}/sync-shopify`, {}, { preserveScroll: true });
const syncCatalog = () => router.post('/blogs/sync-shopify', {
    store_id: null,
}, { preserveScroll: true });
const canPublish = (blog) => ['approved', 'scheduled', 'published'].includes(blog.status);
const remove = (blog) => {
    if (confirm(`Delete ${blog.title}?`)) router.delete(`/blogs/${blog.id}`, { preserveScroll: true });
};
const publishSelected = () => router.post('/blogs/publish-selected', { blog_ids: selected.value }, { preserveScroll: true });
const publishApproved = () => router.post('/blogs/publish-approved', {}, { preserveScroll: true });
</script>

<template>
    <Head title="Content Optimization · Blogs" />
    <AppLayout>
        <template #title>Content Optimization</template>

        <ContentOptimizationTabs active="blogs" />

        <section class="panel mb-6">
            <div class="panel-header">
                <div><h2 class="text-sm font-bold text-zinc-950">Blogs</h2><p class="mt-1 text-xs text-zinc-500">Drafts remain here until you are ready to publish; published articles stay available for future optimization.</p></div>
                <div class="flex flex-wrap gap-2">
                    <button class="btn btn-secondary" @click="syncCatalog"><RefreshCw class="size-4" />Sync Shopify</button>
                    <button class="btn btn-secondary" :disabled="!selected.length" @click="publishSelected"><Send class="size-4" />Selected</button>
                    <button class="btn btn-primary" @click="publishApproved"><Send class="size-4" />Approved</button>
                </div>
            </div>
            <div class="panel-body grid gap-3 md:grid-cols-[240px_minmax(0,1fr)_auto]">
                <div>
                    <label>Status</label>
                    <select v-model="filters.status" @change="applyFilters">
                        <option value="">All</option>
                        <option v-for="status in props.statuses" :key="status" :value="status">{{ status.replace('_', ' ') }}</option>
                    </select>
                </div>
                <div>
                    <label>Search title or primary keyword</label>
                    <input v-model="filters.keyword" placeholder="e.g. used snowboard" @keydown.enter="applyFilters" />
                </div>
                <button type="button" class="btn btn-secondary self-end" @click="applyFilters">Apply</button>
            </div>
        </section>

        <section class="panel">
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th class="w-10"></th>
                            <th>Title</th>
                            <th>Status</th>
                            <th>Primary keyword</th>
                            <th>KD</th>
                            <th>SEO score</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="blog in props.blogs.data" :key="blog.id">
                            <td><input v-model="selected" type="checkbox" :value="blog.id" :disabled="!canPublish(blog)" class="size-4 rounded border-zinc-300 p-0" /></td>
                            <td>
                                <Link
                                    :href="`/blogs/${blog.id}/edit`"
                                    :title="blog.title"
                                    class="two-line-title min-w-64 max-w-96 font-semibold text-zinc-950 hover:text-teal-700"
                                >
                                    {{ blog.title }}
                                </Link>
                                <div class="mt-1 max-w-96 truncate text-xs text-zinc-500">{{ blog.primary_keyword ?? 'No primary keyword' }}</div>
                            </td>
                            <td><span class="badge" :class="`badge-${blog.status}`">{{ blog.status.replace('_', ' ') }}</span></td>
                            <td class="max-w-64 font-medium text-zinc-700">{{ blog.primary_keyword ?? '—' }}</td>
                            <td><span class="inline-flex min-w-9 justify-center rounded-full bg-zinc-100 px-2 py-1 text-xs font-black text-zinc-700">{{ blog.keyword_difficulty ?? '—' }}</span></td>
                            <td>
                                <ScoreRing v-if="blog.seo_score !== null && blog.seo_score !== undefined" :score="blog.seo_score" :size="52" :stroke-width="7" label="Blog SEO score" />
                                <span v-else class="text-zinc-400">—</span>
                            </td>
                            <td>
                                <div class="flex gap-2">
                                    <Link class="btn btn-secondary" title="Edit" :href="`/blogs/${blog.id}/edit`"><Edit3 class="size-4" /></Link>
                                    <button class="btn btn-secondary" title="Approve" @click="approve(blog)"><CheckCircle class="size-4" /></button>
                                    <button class="btn btn-primary" :title="blog.status === 'published' ? 'Update Shopify' : 'Publish'" :disabled="!canPublish(blog)" @click="publish(blog)"><Send class="size-4" /></button>
                                    <button v-if="blog.shopify_article_id" class="btn btn-secondary" title="Sync from Shopify" @click="syncFromShopify(blog)"><RefreshCw class="size-4" /></button>
                                    <button class="btn btn-danger" title="Delete" @click="remove(blog)"><Trash2 class="size-4" /></button>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!props.blogs.data.length">
                            <td colspan="7" class="text-zinc-500">No blogs match the current filters.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </AppLayout>
</template>
