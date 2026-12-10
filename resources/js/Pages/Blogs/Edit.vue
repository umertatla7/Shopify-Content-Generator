<script setup>
import { computed, onMounted, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PerformanceMeter from '@/Components/PerformanceMeter.vue';
import { ArrowLeft, Check, ExternalLink, LoaderCircle, Save, Send } from 'lucide-vue-next';

const props = defineProps({ blog: Object, maxBlogWordCount: Number });
const title = ref(props.blog.title ?? '');
const slug = ref(props.blog.slug ?? '');
const body = ref(props.blog.body ?? '');
const metaTitle = ref(props.blog.meta_title ?? '');
const metaDescription = ref(props.blog.meta_description ?? '');
const seoScore = ref(Number(props.blog.seo_score ?? 0));
const readabilityScore = ref(Number(props.blog.readability_score ?? 0));
const status = ref(props.blog.status ?? 'draft');
const publishedUrl = ref(props.blog.published_url ?? '');
const editor = ref(null);
const isSaving = ref(false);
const isPublishing = ref(false);
const message = ref('');
const error = ref('');

const slugify = (value) => String(value || '').toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
const plainText = computed(() => String(body.value || '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim());
const wordCount = computed(() => plainText.value ? plainText.value.split(' ').filter(Boolean).length : 0);
const headingCount = computed(() => (String(body.value || '').match(/<h[2-4]\b/gi) || []).length);
const score = computed(() => Math.round((seoScore.value + readabilityScore.value) / 2));
const secondaryKeywords = computed(() => (props.blog.secondary_keywords ?? []).filter(Boolean));
const semanticMatches = computed(() => secondaryKeywords.value.filter((keyword) => plainText.value.toLowerCase().includes(String(keyword).toLowerCase())).length);
const groups = computed(() => [
    { title: 'Page overview', checks: [
        { label: 'Clear article title', passed: Boolean(title.value.trim()) },
        { label: 'Complete article body', passed: wordCount.value > 0 },
        { label: 'Structured section headings', passed: headingCount.value > 0 },
        { label: 'Useful long-form depth', passed: wordCount.value >= 700 },
        { label: 'FAQ coverage', passed: (props.blog.faq ?? []).length > 0 },
        { label: 'Internal linking opportunities', passed: (props.blog.internal_links ?? []).length > 0 },
    ] },
    { title: 'Technical', checks: [
        { label: 'Meta title added', passed: metaTitle.value.length > 0 && metaTitle.value.length <= 70 },
        { label: 'Meta description added', passed: metaDescription.value.length > 0 && metaDescription.value.length <= 160 },
        { label: 'Search-friendly URL slug', passed: Boolean(slug.value) && slugify(slug.value) === slug.value },
        { label: 'Primary keyword assigned', passed: Boolean(props.blog.primary_keyword) },
        { label: 'Readable content score', passed: readabilityScore.value >= 60 },
    ] },
    { title: 'AI visibility coverage', checks: [
        { label: 'Answer-first introduction', passed: wordCount.value >= 100 },
        { label: 'Question-focused headings', passed: /<h[2-4][^>]*>\s*(what|why|how|when|where|which|can|is|are|should)\b/i.test(body.value) },
        { label: 'FAQ answers for AI search', passed: (props.blog.faq ?? []).length > 0 },
        { label: 'Related semantic terms covered', passed: !secondaryKeywords.value.length || semanticMatches.value >= Math.min(2, secondaryKeywords.value.length) },
        { label: 'Store entities and links included', passed: (props.blog.product_links ?? []).length > 0 || (props.blog.internal_links ?? []).length > 0 },
        { label: 'Scannable answer structure', passed: headingCount.value >= 3 },
    ] },
].map((group) => ({ ...group, passed: group.checks.filter((check) => check.passed).length, total: group.checks.length })));

onMounted(() => { if (editor.value) editor.value.innerHTML = body.value; });

const payload = () => ({
    title: title.value.trim(), body: body.value, meta_title: metaTitle.value.trim(), meta_description: metaDescription.value.trim(), slug: slugify(slug.value),
    primary_keyword: props.blog.primary_keyword, secondary_keywords: props.blog.secondary_keywords ?? [], faq: props.blog.faq ?? [], internal_links: props.blog.internal_links ?? [], product_links: props.blog.product_links ?? [], status: status.value,
});
const readError = (requestError, fallback) => {
    const errors = requestError.response?.data?.errors;
    return errors ? Object.values(errors).flat()[0] : requestError.response?.data?.message || fallback;
};
const save = async () => {
    isSaving.value = true; message.value = ''; error.value = '';
    try {
        const response = await window.axios.patch(`/blogs/${props.blog.id}`, payload(), { headers: { Accept: 'application/json' } });
        const saved = response.data?.blog ?? {};
        seoScore.value = Number(saved.seo_score ?? seoScore.value); readabilityScore.value = Number(saved.readability_score ?? readabilityScore.value); slug.value = saved.slug ?? slugify(slug.value);
        message.value = response.data?.message || 'Article changes saved.';
    } catch (requestError) { error.value = readError(requestError, 'The article could not be saved.'); } finally { isSaving.value = false; }
};
const publish = async () => {
    isPublishing.value = true; message.value = ''; error.value = '';
    try {
        const response = await window.axios.post(`/blogs/${props.blog.id}/publish`, { ...payload(), publish_from_studio: true }, { headers: { Accept: 'application/json' } });
        status.value = response.data?.status ?? status.value; publishedUrl.value = response.data?.published_url ?? publishedUrl.value; message.value = response.data?.message || 'Article sent to Shopify.';
    } catch (requestError) { error.value = readError(requestError, 'The article could not be published.'); } finally { isPublishing.value = false; }
};
</script>

<template>
    <Head :title="`${title} · Content Optimization`" />
    <AppLayout>
        <template #title>Content Optimization</template>
        <div class="mx-auto max-w-[1500px]">
            <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <Link href="/blogs" class="inline-flex items-center gap-2 text-sm font-bold text-teal-700"><ArrowLeft class="size-4" /> Back to blogs</Link>
                    <div class="mt-2 flex flex-wrap items-center gap-2"><span class="badge" :class="`badge-${status}`">{{ status.replace('_', ' ') }}</span><span class="text-sm text-zinc-500">{{ props.blog.primary_keyword || 'No primary keyword' }}</span></div>
                </div>
                <div class="flex gap-2">
                    <button type="button" class="btn btn-secondary" :disabled="isSaving || isPublishing" @click="save"><LoaderCircle v-if="isSaving" class="size-4 animate-spin" /><Save v-else class="size-4" /> Save changes</button>
                    <button type="button" class="btn btn-primary" :disabled="isSaving || isPublishing || !wordCount" @click="publish"><LoaderCircle v-if="isPublishing" class="size-4 animate-spin" /><Send v-else class="size-4" /> {{ status === 'published' ? 'Update Shopify' : 'Publish to Shopify' }}</button>
                </div>
            </div>

            <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_300px]">
                <article class="min-w-0 rounded-2xl border border-zinc-200 bg-white p-6 shadow-sm md:p-8">
                    <div class="border-b border-zinc-200 pb-6">
                        <p class="text-xs font-black uppercase tracking-[0.18em] text-teal-700">Article workspace · click the content to edit</p>
                        <input v-model="title" class="mt-3 !h-auto w-full !border-0 !p-0 text-3xl font-black tracking-tight text-zinc-950 !shadow-none focus:!ring-0" aria-label="Article title" />
                        <div class="mt-2 flex items-center text-sm font-medium text-teal-700"><span>/blogs/</span><input v-model="slug" class="!h-8 min-w-0 flex-1 !border-0 !p-0 text-sm font-medium text-teal-700 !shadow-none focus:!ring-0" aria-label="Article slug" @blur="slug = slugify(slug)" /></div>
                        <p class="mt-3 text-xs font-semibold text-zinc-500">{{ wordCount.toLocaleString() }} words</p>
                        <p v-if="message" class="mt-3 rounded-lg bg-emerald-50 px-3 py-2 text-sm font-semibold text-emerald-800">{{ message }} <a v-if="publishedUrl" :href="publishedUrl" target="_blank" rel="noopener" class="inline-flex items-center gap-1 underline">View on Shopify <ExternalLink class="size-3" /></a></p>
                        <p v-if="error" class="mt-3 rounded-lg bg-rose-50 px-3 py-2 text-sm font-semibold text-rose-800">{{ error }}</p>
                    </div>
                    <div ref="editor" class="article-preview my-7 min-h-[500px] rounded-xl border border-transparent px-3 py-2 text-base leading-8 transition hover:border-zinc-200 hover:bg-zinc-50 focus:border-teal-300 focus:bg-white focus:outline-none focus:ring-4 focus:ring-teal-50" contenteditable="true" role="textbox" aria-label="Article body" @input="body = $event.currentTarget.innerHTML" />
                    <div class="space-y-4 border-t border-zinc-200 pt-6">
                        <div><div class="flex justify-between gap-3"><label class="text-xs font-black uppercase tracking-wider text-zinc-500">Meta title</label><span class="text-xs text-zinc-400">{{ metaTitle.length }}/70</span></div><input v-model="metaTitle" maxlength="70" class="mt-2 !h-11 !rounded-xl !border-zinc-300 !px-4 !font-semibold" /></div>
                        <div><div class="flex justify-between gap-3"><label class="text-xs font-black uppercase tracking-wider text-zinc-500">Meta description</label><span class="text-xs text-zinc-400">{{ metaDescription.length }}/160</span></div><textarea v-model="metaDescription" maxlength="160" rows="3" class="mt-2 w-full rounded-xl border-zinc-300 px-4 py-3 text-sm leading-6"></textarea></div>
                    </div>
                </article>
                <aside class="h-fit space-y-4 xl:sticky xl:top-20">
                    <div class="rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm">
                        <PerformanceMeter :score="score" title="Article quality" />
                        <div class="mt-3 grid grid-cols-2 gap-2 text-center text-xs"><div class="rounded-lg bg-teal-50 p-2"><strong class="block text-base text-teal-800">{{ seoScore }}</strong><span class="text-teal-700">SEO</span></div><div class="rounded-lg bg-violet-50 p-2"><strong class="block text-base text-violet-800">{{ readabilityScore }}</strong><span class="text-violet-700">Readability</span></div></div>
                    </div>
                    <div v-for="group in groups" :key="group.title" class="rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm">
                        <div class="flex items-center justify-between gap-3"><h3 class="font-black text-zinc-950">{{ group.title }}</h3><span class="rounded-full bg-zinc-100 px-2.5 py-1 text-xs font-black text-zinc-700">{{ group.passed }}/{{ group.total }}</span></div>
                        <div class="mt-4 space-y-2.5"><div v-for="check in group.checks" :key="check.label" class="flex items-start gap-2 text-sm"><span class="mt-0.5 flex size-4 shrink-0 items-center justify-center rounded-full" :class="check.passed ? 'bg-teal-100 text-teal-700' : 'bg-zinc-100 text-zinc-400'"><Check class="size-3" /></span><span :class="check.passed ? 'text-zinc-700' : 'text-zinc-400'">{{ check.label }}</span></div></div>
                    </div>
                </aside>
            </div>
        </div>
    </AppLayout>
</template>

<style scoped>
.article-preview :deep(h1) { margin: 0 0 1.5rem; font-size: 1.875rem; font-weight: 900; line-height: 1.2; color: #09090b; }
.article-preview :deep(h2) { margin: 2rem 0 1rem; font-size: 1.5rem; font-weight: 900; line-height: 1.25; color: #18181b; }
.article-preview :deep(h3) { margin: 1.5rem 0 .75rem; font-size: 1.2rem; font-weight: 800; color: #27272a; }
.article-preview :deep(p) { margin: 0 0 1.25rem; color: #3f3f46; }
.article-preview :deep(ul), .article-preview :deep(ol) { margin: 0 0 1.25rem; padding-left: 1.5rem; color: #3f3f46; }
.article-preview :deep(ul) { list-style: disc; }
.article-preview :deep(ol) { list-style: decimal; }
.article-preview :deep(a) { color: #0f766e; text-decoration: underline; }
</style>
