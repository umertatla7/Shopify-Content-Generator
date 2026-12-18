<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PerformanceMeter from '@/Components/PerformanceMeter.vue';
import { ArrowLeft, ArrowRight, Check, ChevronDown, ChevronRight, Coins, ExternalLink, FileText, Layers3, LoaderCircle, RefreshCw, Save, Search, Send, Sparkles } from 'lucide-vue-next';

const props = defineProps({
    stores: Array,
    credits: Object,
    topicPlan: Object,
    topicCreditCost: Number,
    latestGeneration: Object,
    activeTopics: Array,
    keywordSuggestions: Array,
    researchProject: Object,
    resumeTopic: Object,
});

const selectedStoreId = computed(() => props.stores?.[0]?.id ?? '');
const remainingAllowance = computed(() => props.topicPlan?.remaining);
const initialTopicCount = computed(() => remainingAllowance.value == null ? 4 : Math.min(4, Math.max(0, Number(remainingAllowance.value))));
const activeTopics = computed(() => props.activeTopics ?? []);
const preparedTopic = ref(null);
const savedWorkflowStep = () => {
    if (typeof window === 'undefined' || !props.researchProject?.id) return props.resumeTopic ? 2 : 1;
    const saved = Number(window.localStorage.getItem(`blog-studio-step-${props.researchProject.id}`));
    if (props.resumeTopic && [1, 2, 3].includes(saved)) return saved;
    return props.resumeTopic ? 2 : 1;
};
const currentStep = ref(savedWorkflowStep());
const showResearchForm = ref(!props.researchProject);
const selectedClusterId = ref(props.researchProject?.clusters?.[0]?.id ?? null);
const expandedPageId = ref(null);
const suggestionOffset = ref(0);
const selectedTopicId = ref(props.resumeTopic?.id ?? null);
const selectedSourceUrls = ref([]);
const outlineTitle = ref('');
const outlineSections = ref([]);
const metaTitle = ref('');
const metaDescription = ref('');
const articleSlug = ref('');
const articleResult = ref(null);
const isGeneratingArticle = ref(false);
const editableTitle = ref('');
const editableBody = ref('');
const editableMetaTitle = ref('');
const editableMetaDescription = ref('');
const editableSlug = ref('');
const isSavingArticle = ref(false);
const isPublishingArticle = ref(false);
const articleMessage = ref('');
const articleError = ref('');
const isResearching = ref(false);
const isPreparingPage = ref(false);
const researchStage = ref(0);
const prepareStage = ref(0);
const articleStage = ref(0);
let progressTimer = null;

const workflowSteps = [
    { number: 1, title: 'Topical overview', description: 'Research clusters, planned pages, and keyword groups.' },
    { number: 2, title: 'Review opportunity', description: 'Confirm the SERP recommendation, title, and evidence.' },
    { number: 3, title: 'Build outline', description: 'Shape article sections and verified store links.' },
    { number: 4, title: 'Generate blog post', description: 'Create the optimized article workspace.' },
];
const researchSteps = [
    { title: 'Discovering keyword opportunities', detail: 'Collecting measured suggestions and related keywords from DataForSEO.' },
    { title: 'Measuring demand and difficulty', detail: 'Keeping factual volume, KD, CPC, trends, and intent attached to every keyword.' },
    { title: 'Filtering for store relevance', detail: 'Removing category drift using your products, collections, and existing content.' },
    { title: 'Building topical clusters', detail: 'Organizing planned pages and their supporting keyword groups.' },
];
const prepareSteps = [
    { title: 'Analyze SERP Data', detail: 'Collecting the complete first organic page for the selected primary keyword.' },
    { title: 'Classify search intent', detail: 'Checking whether Google favors blogs, collections, products, or mixed results.' },
    { title: 'Set Blog Topic', detail: 'Creating the evidence-based title, metadata, and content brief.' },
    { title: 'Prepare editable outline', detail: 'Mapping coverage, internal links, and supporting keywords into sections.' },
];
const form = useForm({
    store_id: selectedStoreId.value,
    seed_keyword: '',
    count: initialTopicCount.value >= 2 ? initialTopicCount.value : 0,
    target_country: 'United States',
    target_language: props.stores?.[0]?.primary_locale || props.stores?.[0]?.default_language || 'en',
    timezone: props.stores?.[0]?.timezone ?? '',
});

const selectedStore = computed(() => props.stores?.find((store) => String(store.id) === String(form.store_id)));
const selectedTopic = computed(() => preparedTopic.value
    ?? (Number(props.resumeTopic?.id) === Number(selectedTopicId.value) ? props.resumeTopic : null)
    ?? null);
const project = computed(() => props.researchProject ?? null);
const isTopicalOverview = computed(() => currentStep.value === 1 && Boolean(project.value) && !showResearchForm.value && !isResearching.value);
const selectedCluster = computed(() => project.value?.clusters?.find((cluster) => Number(cluster.id) === Number(selectedClusterId.value)) ?? project.value?.clusters?.[0] ?? null);
const sources = computed(() => selectedTopic.value?.response?.research?.sources ?? []);
const generationCreditCost = computed(() => Number(form.count || 0) * Number(props.topicCreditCost || 0));
const hasEnoughCredits = computed(() => generationCreditCost.value <= Number(props.credits?.balance ?? 0));
const canResearch = computed(() => Boolean(form.store_id && form.seed_keyword.trim() && Number(form.count) > 0 && hasEnoughCredits.value && !isResearching.value));
const seedKeyword = computed(() => project.value?.seed_keyword || props.latestGeneration?.metadata?.seed_keyword || selectedTopic.value?.primary_keyword || 'your keyword');
const visibleKeywordSuggestions = computed(() => {
    const suggestions = props.keywordSuggestions ?? [];
    if (suggestions.length <= 4) return suggestions;
    return Array.from({ length: 4 }, (_, index) => suggestions[(suggestionOffset.value + index) % suggestions.length]);
});
const appBasePath = typeof window === 'undefined' ? '' : (window.location.pathname.match(/^(.*)\/topics(?:\/|$)/)?.[1] ?? '');
const appUrl = (path) => `${appBasePath}${path}`;
const intentLabel = (topic) => topic.response?.blog_intent || topic.search_intent || 'Blog';
const isRecommended = (topic) => Number(topic.id) === Number(activeTopics.value[0]?.id);
const keywordMetrics = (page) => [
    {
        keyword: page.primary_keyword,
        keyword_difficulty: page.keyword_difficulty,
        search_volume: page.search_volume,
        role: 'Primary',
    },
    ...((page.metrics?.supporting_keyword_metrics?.length
        ? page.metrics.supporting_keyword_metrics
        : (page.supporting_keywords ?? []).map((keyword) => ({ keyword })))
        .map((keyword) => ({ ...keyword, role: 'Supporting' }))),
];
const kdClass = (difficulty) => {
    if (!Number.isFinite(Number(difficulty))) return 'bg-zinc-100 text-zinc-500';
    if (Number(difficulty) <= 29) return 'bg-emerald-100 text-emerald-800';
    if (Number(difficulty) <= 69) return 'bg-amber-100 text-amber-800';
    return 'bg-rose-100 text-rose-800';
};
const volumeClass = (volume) => {
    const value = Number(volume);
    if (!Number.isFinite(value) || value <= 0) return 'bg-zinc-100 text-zinc-500';
    if (value >= 10000) return 'bg-emerald-100 text-emerald-800';
    if (value >= 1000) return 'bg-sky-100 text-sky-800';
    if (value >= 100) return 'bg-amber-100 text-amber-800';
    return 'bg-zinc-100 text-zinc-700';
};
const slugify = (value) => String(value || '').toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
const normalizeOutline = (outline) => (outline ?? []).map((section) => {
    if (typeof section === 'string') return { heading: section, word_count: 160, bullet_points: [] };
    return { heading: section?.heading || '', word_count: Number(section?.word_count || 160), bullet_points: [...(section?.bullet_points ?? [])] };
}).filter((section) => section.heading.trim());
const researchIssue = computed(() => selectedTopic.value?.response?.research?.error || null);
const recommendedContentType = computed(() => {
    const mix = selectedTopic.value?.response?.serp_mix ?? {};
    const blogs = Number(mix.blogs ?? 0);
    const collections = Number(mix.collections ?? 0);
    const products = Number(mix.products ?? 0);
    if (collections >= 2 && collections >= blogs && collections >= products) return 'collection';
    if (products >= 2 && products > blogs && products > collections) {
        return selectedTopic.value?.response?.recommended_content_type === 'product' ? 'product' : 'collection';
    }
    if (blogs >= 2 && blogs > collections && blogs >= products) return 'blog';
    if ((collections + products) > blogs && collections > 0) return 'collection';
    return selectedTopic.value?.response?.recommended_content_type || 'blog';
});
const supportingAsset = computed(() => selectedTopic.value?.response?.supporting_asset ?? {
    type: recommendedContentType.value,
    title: selectedTopic.value?.primary_keyword || seedKeyword.value,
    exists_in_store: false,
    reason: `Use this blog to explain the ${recommendedContentType.value} topic and guide readers to the matching store page.`,
    internal_link_anchor: selectedTopic.value?.primary_keyword || seedKeyword.value,
});
const intentExplanation = computed(() => selectedTopic.value?.response?.intent_explanation || 'Based on the pages ranking for this keyword.');
const serpMix = computed(() => selectedTopic.value?.response?.serp_mix ?? {});
const shortIntentExplanation = computed(() => {
    const words = String(intentExplanation.value).trim().split(/\s+/).filter(Boolean);
    return `${words.slice(0, 18).join(' ')}${words.length > 18 ? '…' : ''}`;
});
const serpFacts = computed(() => {
    const facts = [{ value: Number(serpMix.value.results_analyzed ?? sources.value.length), label: 'results checked' }];
    if (Object.keys(serpMix.value).length) facts.push(
        { value: Number(serpMix.value.blogs ?? 0), label: 'blogs' },
        { value: Number(serpMix.value.collections ?? 0), label: 'collections' },
        { value: Number(serpMix.value.products ?? 0), label: 'products' },
    );
    return facts;
});
const outlineWordCount = computed(() => outlineSections.value.reduce((total, section) => total + Number(section.word_count || 0), 0));
const verifiedInternalLinks = computed(() => (selectedTopic.value?.response?.internal_link_suggestions ?? [])
    .filter((link) => link && typeof link === 'object' && ['product', 'collection'].includes(link.type) && link.url));
const opportunityRecommendation = computed(() => {
    if (recommendedContentType.value === 'blog') return 'Publish the article as the primary organic asset.';
    const action = supportingAsset.value.exists_in_store ? 'Optimize the existing' : 'Create a dedicated';
    return `${action} ${recommendedContentType.value} and make it the primary ranking asset.`;
});
const recommendationTitle = computed(() => recommendedContentType.value === 'blog'
    ? 'Lead with an editorial article'
    : `${supportingAsset.value.exists_in_store ? 'Optimize' : 'Create'} a ${recommendedContentType.value} page`);
const articleRole = computed(() => recommendedContentType.value === 'blog'
    ? 'Primary asset'
    : `Supporting guide that links shoppers to the ${recommendedContentType.value}`);
const dominantSerpFormat = computed(() => {
    const formats = [
        { label: 'Collection pages', value: Number(serpMix.value.collections ?? 0) },
        { label: 'Product pages', value: Number(serpMix.value.products ?? 0) },
        { label: 'Blog articles', value: Number(serpMix.value.blogs ?? 0) },
        { label: 'Other results', value: Number(serpMix.value.other ?? 0) },
    ];
    return formats.sort((left, right) => right.value - left.value)[0];
});
const generationActivities = computed(() => [
    {
        title: 'Validating the approved brief',
        detail: `Checking ${selectedSourceUrls.value.length} SERP references, the selected title, and article metadata.`,
    },
    ...outlineSections.value.map((section, index) => ({
        title: `Writing section ${index + 1}: ${section.heading}`,
        detail: `Drafting about ${Number(section.word_count || 0).toLocaleString()} words across ${section.bullet_points?.length || 0} approved key points.`,
    })),
    {
        title: 'Building FAQs and semantic coverage',
        detail: 'Answering follow-up questions and adding relevant entities, specifications, and technical terms.',
    },
    {
        title: 'Resolving verified internal links',
        detail: `Adding ${verifiedInternalLinks.value.length} synced Shopify product or collection links where they naturally help readers.`,
    },
    {
        title: 'Applying on-page SEO',
        detail: 'Finalizing the heading hierarchy, meta title, description, slug, and keyword placement.',
    },
    {
        title: 'Running article quality checks',
        detail: 'Checking readability, intent coverage, duplication, technical SEO, and link integrity.',
    },
]);

watch(selectedTopic, (topic) => {
    if (!topic) return;
    outlineTitle.value = topic.title;
    outlineSections.value = normalizeOutline(topic.suggested_outline);
    selectedSourceUrls.value = (topic.response?.research?.sources ?? []).map((source) => source.url);
    metaTitle.value = String(topic.response?.draft_metadata?.meta_title || topic.title).slice(0, 70);
    metaDescription.value = String(topic.response?.draft_metadata?.meta_description || `Learn about ${topic.primary_keyword || topic.title} with practical guidance, useful comparisons, and expert tips from our store.`).slice(0, 160);
    articleSlug.value = topic.response?.draft_metadata?.slug || slugify(topic.title);
    if (typeof window !== 'undefined') {
        try {
            const draft = JSON.parse(window.localStorage.getItem(`blog-studio-draft-${topic.id}`) || 'null');
            if (draft) {
                outlineTitle.value = draft.outlineTitle || outlineTitle.value;
                outlineSections.value = normalizeOutline(draft.outlineSections?.length ? draft.outlineSections : outlineSections.value);
                selectedSourceUrls.value = Array.isArray(draft.selectedSourceUrls) ? draft.selectedSourceUrls : selectedSourceUrls.value;
                metaTitle.value = draft.metaTitle || metaTitle.value;
                metaDescription.value = draft.metaDescription || metaDescription.value;
                articleSlug.value = draft.articleSlug || articleSlug.value;
            }
        } catch {
            window.localStorage.removeItem(`blog-studio-draft-${topic.id}`);
        }
    }
    articleResult.value = null;
}, { immediate: true });

watch(currentStep, (step) => {
    if (typeof window !== 'undefined' && project.value?.id && [1, 2, 3].includes(Number(step))) {
        window.localStorage.setItem(`blog-studio-step-${project.value.id}`, String(step));
    }
});

watch([outlineTitle, outlineSections, selectedSourceUrls, metaTitle, metaDescription, articleSlug], () => {
    if (typeof window === 'undefined' || !selectedTopic.value?.id) return;
    window.localStorage.setItem(`blog-studio-draft-${selectedTopic.value.id}`, JSON.stringify({
        outlineTitle: outlineTitle.value,
        outlineSections: outlineSections.value,
        selectedSourceUrls: selectedSourceUrls.value,
        metaTitle: metaTitle.value,
        metaDescription: metaDescription.value,
        articleSlug: articleSlug.value,
    }));
}, { deep: true });

watch(outlineTitle, (title, previousTitle) => {
    if (!metaTitle.value || metaTitle.value === previousTitle) metaTitle.value = title.slice(0, 70);
    if (!articleSlug.value || articleSlug.value === slugify(previousTitle)) articleSlug.value = slugify(title);
});

watch(() => props.resumeTopic?.id, (topicId) => {
    if (!preparedTopic.value) selectedTopicId.value = topicId ?? null;
});

const startProgress = (stages, target) => {
    clearInterval(progressTimer);
    target.value = 0;
    progressTimer = window.setInterval(() => { target.value = Math.min(stages.length - 1, target.value + 1); }, 3200);
};
const stopProgress = () => {
    clearInterval(progressTimer);
    progressTimer = null;
};

const generate = async () => {
    const action = selectedStore.value?.topic_generation_url;
    if (!action) {
        form.setError('topics', 'The research action is unavailable. Refresh the app and try again.');
        return;
    }

    isResearching.value = true;
    form.clearErrors();
    startProgress(researchSteps, researchStage);

    try {
        const response = await window.axios.post(action, form.data(), { headers: { Accept: 'application/json' } });
        if (!Number(response.data?.planned_page_count)) throw new Error('No measurable planned pages were found. Try a more specific keyword.');
        router.reload({
            only: ['credits', 'topicPlan', 'researchProject', 'resumeTopic', 'activeTopics', 'latestGeneration'],
            preserveScroll: false,
            onSuccess: () => {
                preparedTopic.value = null;
                selectedTopicId.value = props.resumeTopic?.id ?? null;
                showResearchForm.value = false;
                selectedClusterId.value = props.researchProject?.clusters?.[0]?.id ?? null;
                currentStep.value = 1;
            },
        });
    } catch (error) {
        const errors = error.response?.data?.errors;
        const message = errors ? Object.values(errors).flat()[0] : error.response?.data?.message || error.message;
        form.setError('topics', message || 'Keyword research failed. Please try again.');
    } finally {
        isResearching.value = false;
        stopProgress();
    }
};

const beginNewResearch = () => {
    form.seed_keyword = project.value?.seed_keyword || '';
    form.count = initialTopicCount.value;
    form.target_country = 'United States';
    form.clearErrors();
    articleResult.value = null;
    preparedTopic.value = null;
    selectedTopicId.value = null;
    showResearchForm.value = true;
    currentStep.value = 1;
};
const preparePage = async (page) => {
    if (!page?.prepare_url || isPreparingPage.value) return;
    isPreparingPage.value = true;
    currentStep.value = 2;
    form.clearErrors();
    startProgress(prepareSteps, prepareStage);
    try {
        const response = await window.axios.post(page.prepare_url, {}, { headers: { Accept: 'application/json' } });
        preparedTopic.value = response.data?.topic || null;
        selectedTopicId.value = preparedTopic.value?.id ?? null;
        if (!preparedTopic.value) throw new Error('The SERP brief could not be prepared.');
        currentStep.value = 2;
        window.scrollTo({ top: 0, behavior: 'smooth' });
    } catch (error) {
        form.setError('topics', error.response?.data?.message || error.message || 'SERP analysis failed.');
        currentStep.value = 1;
    } finally {
        isPreparingPage.value = false;
        stopProgress();
    }
};
const addSection = () => outlineSections.value.push({ heading: 'New section', word_count: 160, bullet_points: ['Add the key point this section should explain.'] });
const addBullet = (section) => section.bullet_points.push('New point');
const generateArticle = async () => {
    if (!selectedTopic.value || !outlineTitle.value.trim() || !outlineSections.value.length) return;
    currentStep.value = 4;
    isGeneratingArticle.value = true;
    articleResult.value = null;
    form.clearErrors();
    startProgress(generationActivities.value, articleStage);
    try {
        const response = await window.axios.post(appUrl(`/topics/${selectedTopic.value.id}/generate-blog`), {
            title: outlineTitle.value.trim(),
            suggested_outline: outlineSections.value.map((section) => ({
                heading: section.heading.trim(),
                word_count: Math.max(60, Math.min(600, Number(section.word_count || 160))),
                bullet_points: section.bullet_points.map((point) => point.trim()).filter(Boolean),
            })).filter((section) => section.heading),
            meta_title: metaTitle.value.trim(),
            meta_description: metaDescription.value.trim(),
            slug: slugify(articleSlug.value),
            selected_source_urls: selectedSourceUrls.value,
            generate_full_body: true,
        }, { headers: { Accept: 'application/json' } });
        articleResult.value = response.data?.article || null;
        editableTitle.value = articleResult.value?.title || '';
        editableBody.value = articleResult.value?.body || '';
        editableMetaTitle.value = articleResult.value?.meta_title || '';
        editableMetaDescription.value = articleResult.value?.meta_description || '';
        editableSlug.value = articleResult.value?.slug || '';
        articleStage.value = generationActivities.value.length;
    } catch (error) {
        const errors = error.response?.data?.errors;
        const message = errors ? Object.values(errors).flat()[0] : error.response?.data?.message || error.message;
        form.setError('topics', message || 'The article could not be generated.');
        currentStep.value = 3;
    } finally {
        isGeneratingArticle.value = false;
        stopProgress();
    }
};

const articlePayload = () => ({
    title: editableTitle.value.trim(),
    body: editableBody.value,
    meta_title: editableMetaTitle.value.trim(),
    meta_description: editableMetaDescription.value.trim(),
    slug: slugify(editableSlug.value),
});

const saveArticle = async () => {
    if (!articleResult.value) return;
    isSavingArticle.value = true;
    articleMessage.value = '';
    articleError.value = '';
    try {
        const response = await window.axios.patch(articleResult.value.save_url, articlePayload(), { headers: { Accept: 'application/json' } });
        const savedBlog = response.data?.blog || {};
        articleResult.value = {
            ...articleResult.value,
            ...savedBlog,
            score: Math.round((Number(savedBlog.seo_score ?? articleResult.value.seo_score) + Number(savedBlog.readability_score ?? articleResult.value.readability_score)) / 2),
        };
        articleMessage.value = response.data?.message || 'Article changes saved.';
    } catch (error) {
        articleError.value = error.response?.data?.message || 'The article could not be saved.';
    } finally {
        isSavingArticle.value = false;
    }
};

const publishArticle = async () => {
    if (!articleResult.value) return;
    isPublishingArticle.value = true;
    articleMessage.value = '';
    articleError.value = '';
    try {
        const response = await window.axios.post(articleResult.value.publish_url, {
            ...articlePayload(),
            publish_from_studio: true,
        }, { headers: { Accept: 'application/json' } });
        articleMessage.value = response.data?.message || 'Article sent to Shopify.';
        articleResult.value = {
            ...articleResult.value,
            status: response.data?.status || articleResult.value.status,
            published_url: response.data?.published_url || articleResult.value.published_url,
        };
    } catch (error) {
        const errors = error.response?.data?.errors;
        articleError.value = errors ? Object.values(errors).flat()[0] : error.response?.data?.message || 'The article could not be published.';
    } finally {
        isPublishingArticle.value = false;
    }
};

onBeforeUnmount(stopProgress);
</script>

<template>
    <Head title="AI Blog Generation" />
    <AppLayout>
        <template #title>AI Blog Generation</template>

        <div class="mx-auto space-y-5" :class="isTopicalOverview ? 'max-w-[1500px]' : 'max-w-6xl'">
            <header class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <p class="text-xs font-bold uppercase tracking-[0.2em] text-teal-700">Research → clusters → SERP → topic → outline → article</p>
                    <h1 class="mt-1 text-2xl font-bold tracking-tight text-zinc-950">Plan the opportunity before writing the blog</h1>
                    <p class="mt-1 max-w-2xl text-sm text-zinc-500">DataForSEO measures the market, AI organizes the opportunity, and you choose the planned page to create.</p>
                </div>
                <button v-if="project && !showResearchForm" type="button" class="btn btn-secondary" @click="beginNewResearch"><ArrowLeft class="size-4" /> Change keyword</button>
            </header>

            <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-sm" :class="isTopicalOverview ? '' : 'lg:grid lg:grid-cols-[260px_1fr]'">
                <aside v-if="!isTopicalOverview" class="border-b border-zinc-200 bg-gradient-to-b from-zinc-50 to-white p-5 lg:min-h-[690px] lg:border-b-0 lg:border-r">
                    <div class="mb-6 flex items-center gap-3">
                        <div class="flex size-10 items-center justify-center rounded-xl bg-teal-700 text-white shadow-sm"><Sparkles class="size-5" /></div>
                        <div><p class="text-xs font-bold uppercase tracking-wider text-teal-700">Blog studio</p><p class="font-black text-zinc-950">Step {{ currentStep }} of 4</p></div>
                    </div>
                    <ol class="space-y-1">
                        <li v-for="step in workflowSteps" :key="step.number" class="relative flex gap-3 rounded-xl px-3 py-3" :class="currentStep === step.number ? 'bg-white shadow-sm ring-1 ring-zinc-200' : ''">
                            <span v-if="step.number < workflowSteps.length" class="pointer-events-none absolute left-[26px] top-10 h-[calc(100%-24px)] border-l-2 border-dotted" :class="step.number < currentStep ? 'border-teal-500' : 'border-zinc-300'"></span>
                            <div class="mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full border text-xs font-black" :class="step.number < currentStep ? 'border-teal-700 bg-teal-700 text-white' : step.number === currentStep ? 'border-teal-700 bg-teal-50 text-teal-800 ring-4 ring-teal-50' : 'border-zinc-300 bg-white text-zinc-400'">
                                <Check v-if="step.number < currentStep" class="size-4" /><span v-else>{{ step.number }}</span>
                            </div>
                            <div><p class="text-sm font-bold" :class="step.number <= currentStep ? 'text-zinc-950' : 'text-zinc-400'">{{ step.title }}</p><p class="mt-0.5 text-xs leading-5" :class="step.number <= currentStep ? 'text-zinc-500' : 'text-zinc-400'">{{ step.description }}</p></div>
                        </li>
                    </ol>
                </aside>

                <main class="min-w-0 p-5 sm:p-8">
                    <div v-if="form.errors.topics" class="mb-5 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-800">{{ form.errors.topics }}</div>

                    <section v-if="currentStep === 1 && !isResearching && showResearchForm" class="mx-auto max-w-3xl py-4 sm:py-10">
                        <div class="mb-8 text-center">
                            <div class="mx-auto flex size-14 items-center justify-center rounded-2xl bg-teal-50 text-teal-700"><Search class="size-7" /></div>
                            <h2 class="mt-4 text-2xl font-bold text-zinc-950">What market should we map?</h2>
                            <p class="mt-2 text-sm text-zinc-500">Enter one seed keyword. We’ll discover measured keywords, build clusters, and create reusable planned pages.</p>
                        </div>
                        <form @submit.prevent="generate">
                            <div class="rounded-2xl bg-gradient-to-br from-[#073b3a] via-[#075c57] to-[#087f72] p-5 shadow-lg sm:p-7">
                                <label class="text-xs font-black uppercase tracking-[0.18em] text-emerald-100">Seed keyword</label>
                                <div class="mt-3 flex flex-col gap-3 sm:flex-row">
                                    <input v-model="form.seed_keyword" class="!h-14 flex-1 !rounded-xl !border-white/20 !bg-white !px-5 !text-base !font-semibold !text-zinc-950 shadow-lg" placeholder="e.g. used snowboards" autofocus />
                                    <button class="inline-flex h-14 items-center justify-center gap-2 rounded-xl bg-[#ffcf5c] px-6 font-black text-[#173b39] shadow-lg transition hover:bg-[#ffdc83] disabled:cursor-not-allowed disabled:opacity-50" :disabled="!canResearch"><Sparkles class="size-5" /> Research keyword</button>
                                </div>
                                <div class="mt-4 flex flex-wrap items-center gap-3 rounded-xl border border-white/15 bg-black/10 px-4 py-3">
                                    <label for="research-market" class="text-xs font-bold uppercase tracking-wider text-emerald-100">Research market</label>
                                    <select id="research-market" v-model="form.target_country" class="!h-10 min-w-48 !rounded-lg !border-white/20 !bg-white !px-3 !text-sm !font-bold !text-zinc-900">
                                        <option>United States</option>
                                        <option>United Kingdom</option>
                                        <option>Canada</option>
                                        <option>Australia</option>
                                        <option>Pakistan</option>
                                        <option>India</option>
                                    </select>
                                    <span class="text-xs text-emerald-50/80">United States is recommended for the broadest English-language keyword and SERP coverage.</span>
                                </div>
                                <div v-if="visibleKeywordSuggestions.length" class="mt-4 flex flex-wrap items-center gap-2">
                                    <span class="text-xs font-semibold text-emerald-100">Suggested for your store</span>
                                    <button v-for="keyword in visibleKeywordSuggestions" :key="keyword" type="button" class="rounded-full border border-white/20 bg-white/10 px-3 py-1.5 text-xs font-semibold text-white hover:bg-white hover:text-teal-800" @click="form.seed_keyword = keyword">{{ keyword }}</button>
                                    <button v-if="(props.keywordSuggestions?.length ?? 0) > 4" type="button" class="rounded-full p-2 text-amber-200 hover:bg-white/10" title="Change suggestions" @click="suggestionOffset = (suggestionOffset + 4) % props.keywordSuggestions.length"><RefreshCw class="size-4" /></button>
                                </div>
                            </div>
                            <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-zinc-200 bg-zinc-50 px-4 py-3 text-sm">
                                <div class="flex items-center gap-2 text-zinc-600"><Layers3 class="size-4 text-teal-700" /><span>Up to <strong class="text-zinc-950">{{ form.count }}</strong> topical clusters</span></div>
                                <div class="flex items-center gap-2 text-zinc-600"><Coins class="size-4 text-amber-700" /><span>Up to <strong class="text-zinc-950">{{ generationCreditCost }} credits</strong></span></div>
                            </div>
                            <p v-if="form.count < 1" class="mt-3 text-center text-sm font-semibold text-rose-700">Your monthly topic research allowance has been used.</p>
                        </form>
                    </section>

                    <section v-else-if="currentStep === 1 && isResearching" class="mx-auto max-w-3xl py-4">
                        <div class="mb-8 text-center"><LoaderCircle class="mx-auto size-10 animate-spin text-teal-700" /><h2 class="mt-4 text-2xl font-bold text-zinc-950">Mapping “{{ form.seed_keyword }}”</h2><p class="mt-2 text-sm text-zinc-500">We’re measuring keywords before AI organizes them into planned pages.</p></div>
                        <div class="space-y-3">
                            <div v-for="(step, index) in researchSteps" :key="step.title" class="flex gap-4 rounded-xl border p-4" :class="index === researchStage ? 'border-teal-200 bg-teal-50' : index < researchStage ? 'border-zinc-200 bg-white' : 'border-zinc-100 bg-zinc-50 opacity-60'">
                                <div class="flex size-8 shrink-0 items-center justify-center rounded-full" :class="index < researchStage ? 'bg-teal-700 text-white' : index === researchStage ? 'bg-white text-teal-700 ring-4 ring-teal-100' : 'bg-white text-zinc-400'"><Check v-if="index < researchStage" class="size-4" /><LoaderCircle v-else-if="index === researchStage" class="size-4 animate-spin" /><span v-else class="text-xs font-bold">{{ index + 1 }}</span></div>
                                <div><p class="font-bold text-zinc-950">{{ step.title }}</p><p class="mt-1 text-sm text-zinc-500">{{ step.detail }}</p></div>
                            </div>
                        </div>
                    </section>

                    <section v-else-if="currentStep === 1 && project" class="space-y-6">
                        <div class="flex flex-wrap items-start justify-between gap-4">
                            <div><p class="text-xs font-bold uppercase tracking-[0.18em] text-teal-700">Topical overview</p><h2 class="mt-1 text-2xl font-bold text-zinc-950">{{ project.seed_keyword }}</h2><p class="mt-1 text-sm text-zinc-500">{{ project.cluster_count }} clusters · {{ project.summary?.planned_page_count || 0 }} planned pages · {{ project.candidate_keyword_count }} measured candidates</p></div>
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="rounded-full bg-teal-50 px-3 py-1.5 text-xs font-bold text-teal-800">{{ project.target_country || 'United States' }} · {{ project.target_language || 'en' }}</span>
                                <button type="button" class="btn btn-secondary" @click="beginNewResearch"><RefreshCw class="size-4" /> Research another keyword</button>
                            </div>
                        </div>

                        <div v-if="!['united states', 'us', 'usa'].includes(String(project.target_country || '').toLowerCase())" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-950">
                            <div><strong>This project uses the {{ project.target_country }} search market.</strong> Sparse volume and KD are common in smaller datasets. Use United States research for broader SEO planning comparable to the reference tool.</div>
                            <button type="button" class="btn btn-secondary !bg-white" @click="beginNewResearch">Rebuild in United States</button>
                        </div>

                        <div class="grid gap-5 lg:grid-cols-[230px_minmax(0,1fr)]">
                            <div class="space-y-2">
                                <button v-for="cluster in project.clusters" :key="cluster.id" type="button" class="w-full rounded-xl border px-4 py-3 text-left transition" :class="Number(selectedCluster?.id) === Number(cluster.id) ? 'border-teal-600 bg-teal-50 ring-2 ring-teal-100' : 'border-zinc-200 hover:border-teal-300'" @click="selectedClusterId = cluster.id">
                                    <span class="block font-bold text-zinc-950">{{ cluster.name }}</span>
                                    <span class="mt-1 block text-xs text-zinc-500">{{ cluster.pages?.length || 0 }} pages · {{ Number(cluster.combined_search_volume || 0).toLocaleString() }} volume</span>
                                </button>
                            </div>

                            <div class="min-w-0 overflow-hidden rounded-xl border border-zinc-200">
                                <div class="border-b border-zinc-200 bg-zinc-50 px-4 py-3"><div class="flex flex-wrap items-center justify-between gap-3"><div><h3 class="font-bold text-zinc-950">{{ selectedCluster?.name }}</h3><p class="mt-1 text-xs text-zinc-500">{{ selectedCluster?.description }}</p></div><span class="rounded-full bg-white px-2.5 py-1 text-xs font-bold text-zinc-600">{{ selectedCluster?.search_intent || 'mixed intent' }}</span></div></div>
                                <div class="hidden grid-cols-[minmax(260px,1fr)_70px_90px_110px_150px] gap-4 border-b border-zinc-200 bg-zinc-50/70 px-5 py-2.5 text-xs font-bold uppercase tracking-wide text-zinc-500 xl:grid">
                                    <span>Keyword opportunity</span><span>KD</span><span>Volume</span><span>Keywords</span><span class="text-right">Action</span>
                                </div>
                                <div class="divide-y divide-zinc-100">
                                    <div v-for="page in selectedCluster?.pages" :key="page.id" class="p-4">
                                        <div class="grid items-center gap-3 xl:grid-cols-[minmax(260px,1fr)_70px_90px_110px_150px] xl:gap-4">
                                            <div class="flex min-w-0 items-center gap-3">
                                                <button type="button" class="rounded p-1 text-zinc-400 hover:bg-zinc-100 hover:text-teal-700" @click="expandedPageId = Number(expandedPageId) === Number(page.id) ? null : page.id"><ChevronDown v-if="Number(expandedPageId) === Number(page.id)" class="size-4" /><ChevronRight v-else class="size-4" /></button>
                                                <div class="min-w-0 flex-1"><div class="flex flex-wrap items-center gap-2"><p class="text-base font-black text-zinc-950">{{ page.primary_keyword }}</p><span class="rounded-full px-2 py-0.5 text-[11px] font-bold" :class="page.recommended_content_type === 'blog' ? 'bg-violet-100 text-violet-800' : 'bg-amber-100 text-amber-800'" :title="`${page.recommended_content_type} companion opportunity; the generated output is still a blog article`">{{ page.recommended_content_type }}</span></div><p class="mt-1 truncate text-xs text-zinc-500"><span class="font-semibold">Suggested blog angle:</span> {{ page.name }}</p></div>
                                            </div>
                                            <div class="text-sm font-bold text-zinc-800"><span class="mr-1 text-xs font-normal text-zinc-500 xl:hidden">KD</span><span class="inline-flex min-w-10 justify-center rounded-full px-2.5 py-1 text-xs font-bold" :class="kdClass(page.keyword_difficulty)">{{ page.keyword_difficulty ?? 'N/A' }}</span></div>
                                            <div class="text-sm font-semibold text-zinc-700"><span class="mr-1 text-xs font-normal text-zinc-500 xl:hidden">Volume</span><span class="inline-flex rounded-full px-2.5 py-1 text-xs font-bold" :class="volumeClass(page.search_volume)">{{ Number(page.search_volume || 0).toLocaleString() }}</span></div>
                                            <div class="text-sm font-semibold text-zinc-700"><span class="mr-1 text-xs font-normal text-zinc-500 xl:hidden">Keywords</span>{{ 1 + (page.supporting_keywords?.length || 0) }}</div>
                                            <button type="button" class="btn btn-primary xl:justify-self-end" :disabled="isPreparingPage" @click="preparePage(page)">{{ page.blog_topic_id ? 'Open brief' : 'Create Blog' }} <ArrowRight class="size-4" /></button>
                                        </div>
                                        <div v-if="Number(expandedPageId) === Number(page.id)" class="ml-9 mt-3 overflow-hidden rounded-lg border border-zinc-200 bg-zinc-50">
                                            <div class="grid grid-cols-[minmax(0,1fr)_80px_100px_90px] gap-3 border-b border-zinc-200 px-4 py-2 text-[11px] font-bold uppercase tracking-wide text-zinc-500"><span>Keyword</span><span>KD</span><span>Volume</span><span>Role</span></div>
                                            <div v-for="keyword in keywordMetrics(page)" :key="`${page.id}-${keyword.keyword}`" class="grid grid-cols-[minmax(0,1fr)_80px_100px_90px] items-center gap-3 border-b border-zinc-100 px-4 py-2.5 text-sm last:border-b-0">
                                                <span class="truncate font-semibold text-zinc-800">{{ keyword.keyword }}</span>
                                                <span><span class="inline-flex min-w-9 justify-center rounded-full px-2 py-1 text-xs font-bold" :class="kdClass(keyword.keyword_difficulty)">{{ keyword.keyword_difficulty ?? 'N/A' }}</span></span>
                                                <span><span class="inline-flex rounded-full px-2 py-1 text-xs font-bold" :class="volumeClass(keyword.search_volume)">{{ keyword.search_volume == null ? 'N/A' : Number(keyword.search_volume).toLocaleString() }}</span></span>
                                                <span class="text-xs font-bold" :class="keyword.role === 'Primary' ? 'text-teal-700' : 'text-zinc-500'">{{ keyword.role }}</span>
                                            </div>
                                            <div class="flex flex-wrap gap-4 border-t border-zinc-200 px-4 py-3 text-xs text-zinc-500"><span>Opportunity <strong class="text-zinc-800">{{ page.opportunity_score }}/100</strong></span><span>Store relevance <strong class="text-zinc-800">{{ page.store_relevance_score }}/100</strong></span><span>Coverage <strong class="text-zinc-800">{{ page.coverage_status }}</strong></span></div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </section>

                    <section v-else-if="currentStep === 2 && isPreparingPage" class="mx-auto max-w-3xl py-4 sm:py-8">
                        <div class="mb-8 text-center"><LoaderCircle class="mx-auto size-10 animate-spin text-teal-700" /><h2 class="mt-4 text-2xl font-bold text-zinc-950">Preparing the evidence-based blog brief</h2><p class="mt-2 text-sm text-zinc-500">No outline is created until the selected keyword’s SERP has been analyzed.</p></div>
                        <div class="space-y-3">
                            <div v-for="(step, index) in prepareSteps" :key="step.title" class="flex gap-4 rounded-xl border p-4" :class="index === prepareStage ? 'border-teal-200 bg-teal-50' : index < prepareStage ? 'border-zinc-200 bg-white' : 'border-zinc-100 bg-zinc-50 opacity-60'">
                                <div class="flex size-8 shrink-0 items-center justify-center rounded-full" :class="index < prepareStage ? 'bg-teal-700 text-white' : index === prepareStage ? 'bg-white text-teal-700 ring-4 ring-teal-100' : 'bg-white text-zinc-400'"><Check v-if="index < prepareStage" class="size-4" /><LoaderCircle v-else-if="index === prepareStage" class="size-4 animate-spin" /><span v-else class="text-xs font-bold">{{ index + 1 }}</span></div>
                                <div><p class="font-bold text-zinc-950">{{ step.title }}</p><p class="mt-1 text-sm text-zinc-500">{{ step.detail }}</p></div>
                            </div>
                        </div>
                    </section>

                    <section v-else-if="currentStep === 2" class="space-y-6">
                        <div><p class="text-xs font-bold uppercase tracking-[0.18em] text-teal-700">SERP analyzed · opportunity ready</p><h2 class="mt-1 text-2xl font-bold text-zinc-950">Review the keyword opportunity</h2><p class="mt-1 text-sm text-zinc-500">Confirm the recommendation, article title, and evidence before shaping the outline.</p></div>

                        <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-sm">
                            <div class="flex flex-wrap items-center justify-between gap-4 bg-zinc-950 px-5 py-4 text-white sm:px-6">
                                <div><p class="text-[11px] font-black uppercase tracking-[0.2em] text-teal-300">Evidence-based SEO decision</p><h3 class="mt-1 text-xl font-black">{{ selectedTopic?.primary_keyword }}</h3></div>
                                <span class="rounded-full bg-white/10 px-3 py-1.5 text-xs font-bold text-zinc-100 ring-1 ring-white/15">{{ selectedTopic?.search_intent || 'mixed intent' }}</span>
                            </div>
                            <div class="grid gap-4 p-5 sm:p-6 lg:grid-cols-[1.35fr_.8fr]">
                                <div class="rounded-2xl border p-5" :class="recommendedContentType === 'blog' ? 'border-teal-200 bg-teal-50' : 'border-amber-200 bg-amber-50'">
                                    <div class="flex items-start gap-4">
                                        <div class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-white shadow-sm ring-1 ring-black/5" :class="recommendedContentType === 'blog' ? 'text-teal-700' : 'text-amber-700'"><FileText v-if="recommendedContentType === 'blog'" class="size-5" /><Layers3 v-else class="size-5" /></div>
                                        <div><p class="text-[11px] font-black uppercase tracking-[0.16em]" :class="recommendedContentType === 'blog' ? 'text-teal-700' : 'text-amber-800'">Primary ranking asset</p><h4 class="mt-1 text-lg font-black text-zinc-950">{{ recommendationTitle }}</h4><p class="mt-2 text-sm font-semibold leading-6 text-zinc-700">{{ opportunityRecommendation }}</p></div>
                                    </div>
                                    <div v-if="recommendedContentType !== 'blog'" class="mt-4 flex flex-wrap items-center justify-between gap-2 rounded-xl bg-white px-4 py-3 ring-1 ring-black/5"><div><p class="text-xs font-bold text-zinc-500">Suggested page</p><p class="mt-0.5 text-sm font-black text-zinc-900">{{ supportingAsset.title }}</p></div><span class="rounded-full px-3 py-1 text-xs font-bold" :class="supportingAsset.exists_in_store ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'">{{ supportingAsset.exists_in_store ? 'Already in Shopify' : 'Create in Shopify' }}</span></div>
                                </div>
                                <div class="space-y-3">
                                    <div class="rounded-xl border border-zinc-200 bg-zinc-50 p-4"><p class="text-[11px] font-black uppercase tracking-wide text-zinc-500">Why this decision</p><div class="mt-2 flex items-end gap-2"><strong class="text-3xl text-zinc-950">{{ dominantSerpFormat.value }}</strong><span class="pb-1 text-sm font-bold text-zinc-600">{{ dominantSerpFormat.label }}</span></div><p class="mt-2 text-xs leading-5 text-zinc-500">Dominant format across {{ serpMix.results_analyzed || sources.length }} first-page results.</p></div>
                                    <div class="rounded-xl border border-violet-200 bg-violet-50 p-4"><p class="text-[11px] font-black uppercase tracking-wide text-violet-700">Role of this blog</p><p class="mt-2 text-sm font-black leading-5 text-zinc-900">{{ articleRole }}</p></div>
                                </div>
                            </div>
                            <div class="grid grid-cols-2 border-t border-zinc-200 bg-zinc-50 sm:grid-cols-4"><div v-for="fact in serpFacts" :key="fact.label" class="border-r border-zinc-200 px-3 py-3 text-center last:border-r-0"><strong class="block text-lg text-zinc-950">{{ fact.value }}</strong><span class="text-[10px] font-bold uppercase tracking-wide text-zinc-500">{{ fact.label }}</span></div></div>
                            <div class="border-t border-zinc-200 px-5 py-3 text-sm font-medium text-zinc-600 sm:px-6">{{ shortIntentExplanation }}</div>
                        </div>

                        <div v-if="selectedTopic?.response?.title_options?.length" class="rounded-xl border border-zinc-200 bg-zinc-50 p-4"><p class="text-sm font-bold text-zinc-800">Suggested article titles</p><div class="mt-3 flex flex-wrap gap-2"><button v-for="title in selectedTopic.response.title_options" :key="title" type="button" class="rounded-lg border bg-white px-3 py-2 text-left text-sm font-semibold transition" :class="outlineTitle === title ? 'border-teal-600 text-teal-800 ring-2 ring-teal-100' : 'border-zinc-200 text-zinc-700 hover:border-teal-300'" @click="outlineTitle = title">{{ title }}</button></div></div>
                        <div><label class="text-sm font-bold text-zinc-800">Selected blog title</label><input v-model="outlineTitle" class="mt-2 !h-12 !rounded-xl !border-zinc-300 !px-4 !font-semibold" /></div>

                        <div class="rounded-xl border border-zinc-200 bg-white">
                            <div class="flex flex-wrap items-end justify-between gap-3 border-b border-zinc-200 px-4 py-3"><div><h3 class="font-bold text-zinc-950">First-page SERP references</h3><p class="mt-1 text-xs text-zinc-500">Select the evidence the article should use.</p></div><span class="text-xs font-bold text-zinc-500">{{ selectedSourceUrls.length }} / {{ sources.length }} selected</span></div>
                            <div v-if="sources.length" class="max-h-72 divide-y divide-zinc-100 overflow-y-auto">
                                <label v-for="(source, index) in sources" :key="source.url" class="flex cursor-pointer items-start gap-3 p-4 hover:bg-zinc-50">
                                    <input v-model="selectedSourceUrls" type="checkbox" :value="source.url" class="mt-1 size-4 rounded border-zinc-300 text-teal-700 focus:ring-teal-600" />
                                    <span class="mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-full bg-zinc-100 text-xs font-bold text-zinc-600">{{ index + 1 }}</span>
                                    <div class="min-w-0 flex-1"><p class="truncate text-sm font-bold text-zinc-900">{{ source.title || source.site_name || source.domain }}</p><p class="mt-1 truncate text-xs font-semibold uppercase tracking-wide text-zinc-500">{{ source.site_name || source.domain }}<span v-if="source.site_name && source.domain"> · {{ source.domain }}</span></p></div>
                                    <a :href="source.url" target="_blank" rel="noopener" class="rounded-md p-1.5 text-zinc-400 hover:bg-white hover:text-teal-700" @click.stop><ExternalLink class="size-4" /></a>
                                </label>
                            </div>
                            <div v-else class="p-5 text-sm text-amber-900"><p class="font-bold">No public reference pages are available.</p><p class="mt-1">{{ researchIssue || 'DataForSEO returned no organic pages for this keyword.' }}</p></div>
                        </div>

                        <div class="rounded-xl border border-zinc-200 bg-zinc-50 p-4">
                            <div class="mb-4"><h3 class="font-black text-zinc-950">Search preview details</h3><p class="mt-1 text-sm text-zinc-500">These fields belong to the blog article, even when a collection or product is recommended.</p></div>
                            <div class="space-y-4">
                                <div><div class="flex justify-between gap-3"><label class="text-sm font-bold text-zinc-800">Meta title</label><span class="text-xs text-zinc-500">{{ metaTitle.length }}/70</span></div><input v-model="metaTitle" maxlength="70" class="mt-2 !h-11 !rounded-xl !border-zinc-300 !px-4" /></div>
                                <div><div class="flex justify-between gap-3"><label class="text-sm font-bold text-zinc-800">Meta description</label><span class="text-xs text-zinc-500">{{ metaDescription.length }}/160</span></div><textarea v-model="metaDescription" maxlength="160" rows="3" class="mt-2 w-full rounded-xl border-zinc-300 px-4 py-3"></textarea></div>
                                <div><label class="text-sm font-bold text-zinc-800">Article slug</label><div class="mt-2 flex items-center rounded-xl border border-zinc-300 bg-white px-4"><span class="text-sm text-zinc-400">/blogs/</span><input v-model="articleSlug" class="!h-11 min-w-0 flex-1 !border-0 !px-1 !shadow-none focus:!ring-0" @blur="articleSlug = slugify(articleSlug)" /></div></div>
                            </div>
                        </div>
                        <div class="flex flex-wrap justify-between gap-3"><button class="btn btn-secondary" type="button" @click="currentStep = 1"><ArrowLeft class="size-4" /> Back to planner</button><button class="btn btn-primary" type="button" :disabled="!outlineTitle.trim() || !metaTitle.trim() || !metaDescription.trim() || !articleSlug.trim()" @click="currentStep = 3">Continue to outline <ArrowRight class="size-4" /></button></div>
                    </section>

                    <section v-else-if="currentStep === 3" class="space-y-6">
                        <div><p class="text-xs font-bold uppercase tracking-[0.18em] text-teal-700">Step 3 · article structure</p><h2 class="mt-1 text-2xl font-bold text-zinc-950">Build the article outline</h2><p class="mt-1 text-sm text-zinc-500">Keep this screen focused on sections, key points, and real Shopify links.</p></div>
                        <div>
                            <div class="mb-3 flex flex-wrap items-center justify-between gap-3"><div><label class="text-sm font-bold text-zinc-800">Article sections & key points</label><p class="mt-1 text-xs text-zinc-500">Planned article length: <strong>{{ outlineWordCount.toLocaleString() }} words</strong></p></div><button type="button" class="text-sm font-bold text-teal-700" @click="addSection">+ Add section</button></div>
                            <div class="space-y-3">
                                <div v-for="(section, index) in outlineSections" :key="index" class="rounded-xl border border-zinc-200 bg-white p-4">
                                    <div class="flex items-center gap-3">
                                        <span class="flex size-7 shrink-0 items-center justify-center rounded-lg bg-zinc-100 text-xs font-black text-zinc-500">{{ index + 1 }}</span>
                                        <input v-model="section.heading" class="!h-9 min-w-0 flex-1 !border-0 !bg-transparent !px-1 !font-semibold !shadow-none focus:!ring-0" />
                                        <label class="flex shrink-0 items-center gap-1 rounded-lg bg-teal-50 px-2 py-1 text-xs font-bold text-teal-800"><input v-model.number="section.word_count" type="number" min="60" max="600" step="10" class="!h-7 !w-16 !rounded-md !border-teal-200 !px-2 !text-right !text-xs" /> words</label>
                                        <button type="button" class="rounded-lg px-2 py-1 text-xs font-bold text-zinc-400 hover:bg-rose-50 hover:text-rose-700" @click="outlineSections.splice(index, 1)">Remove</button>
                                    </div>
                                    <div class="ml-10 mt-2 space-y-2">
                                        <div v-for="(point, pointIndex) in section.bullet_points" :key="pointIndex" class="flex items-center gap-2">
                                            <span class="text-teal-700">•</span>
                                            <input v-model="section.bullet_points[pointIndex]" class="!h-8 min-w-0 flex-1 !rounded-lg !border-zinc-200 !px-3 !text-sm" placeholder="What should this section explain?" />
                                            <button type="button" class="text-zinc-400 hover:text-rose-600" @click="section.bullet_points.splice(pointIndex, 1)">×</button>
                                        </div>
                                        <button type="button" class="text-xs font-bold text-teal-700" @click="addBullet(section)">+ Add key point</button>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div v-if="verifiedInternalLinks.length" class="rounded-xl border border-emerald-200 bg-emerald-50 p-4">
                            <div><h3 class="font-bold text-zinc-950">Verified Shopify links</h3><p class="mt-1 text-xs text-zinc-600">Only synced products and collections can be inserted into the article.</p></div>
                            <div class="mt-3 flex flex-wrap gap-2"><a v-for="link in verifiedInternalLinks" :key="`${link.type}-${link.id}`" :href="link.url" target="_blank" rel="noopener" class="inline-flex items-center gap-2 rounded-full bg-white px-3 py-1.5 text-xs font-semibold text-emerald-800 ring-1 ring-emerald-200"><span class="capitalize">{{ link.type }}</span> · {{ link.title }} <ExternalLink class="size-3" /></a></div>
                        </div>
                        <div v-else class="rounded-xl border border-zinc-200 bg-zinc-50 p-4 text-sm text-zinc-600"><strong class="text-zinc-900">No matching store link found.</strong> The article will not invent a product or collection URL.</div>
                        <div class="flex flex-wrap justify-between gap-3"><button class="btn btn-secondary" type="button" @click="currentStep = 2"><ArrowLeft class="size-4" /> Back to brief</button><button class="btn btn-primary" type="button" :disabled="!outlineTitle.trim() || !outlineSections.length || !metaTitle.trim() || !metaDescription.trim() || !articleSlug.trim()" @click="generateArticle"><Sparkles class="size-4" /> Generate blog post <ArrowRight class="size-4" /></button></div>
                    </section>

                    <section v-else-if="isGeneratingArticle" class="mx-auto max-w-3xl py-4 sm:py-10">
                        <div class="mb-8 text-center"><div class="mx-auto flex size-14 items-center justify-center rounded-2xl bg-violet-50 text-violet-700"><FileText class="size-7" /></div><h2 class="mt-4 text-2xl font-black text-zinc-950">Writing your complete article</h2><p class="mt-2 text-sm text-zinc-500">You can see exactly what the system is working on while the body is created.</p></div>
                        <div class="space-y-3">
                            <div v-for="(step, index) in generationActivities" :key="`${index}-${step.title}`" class="flex gap-4 rounded-xl border p-4" :class="index === articleStage ? 'border-violet-200 bg-violet-50' : index < articleStage ? 'border-zinc-200 bg-white' : 'border-zinc-100 bg-zinc-50 opacity-60'">
                                <div class="flex size-8 shrink-0 items-center justify-center rounded-full" :class="index < articleStage ? 'bg-violet-700 text-white' : index === articleStage ? 'bg-white text-violet-700 ring-4 ring-violet-100' : 'bg-white text-zinc-400'"><Check v-if="index < articleStage" class="size-4" /><LoaderCircle v-else-if="index === articleStage" class="size-4 animate-spin" /><span v-else class="text-xs font-bold">{{ index + 1 }}</span></div>
                                <div><p class="font-bold text-zinc-950">{{ step.title }}</p><p class="mt-1 text-sm text-zinc-500">{{ step.detail }}</p></div>
                            </div>
                        </div>
                    </section>

                    <section v-else-if="articleResult" class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_280px]">
                        <article class="min-w-0">
                            <div class="border-b border-zinc-200 pb-6">
                                <div class="flex flex-wrap items-center justify-between gap-3"><p class="text-xs font-black uppercase tracking-[0.18em] text-teal-700">Article complete · click the content to edit</p><div class="flex gap-2"><button type="button" class="btn btn-secondary" :disabled="isSavingArticle || isPublishingArticle" @click="saveArticle"><LoaderCircle v-if="isSavingArticle" class="size-4 animate-spin" /><Save v-else class="size-4" /> Save changes</button><button type="button" class="btn btn-primary" :disabled="isSavingArticle || isPublishingArticle" @click="publishArticle"><LoaderCircle v-if="isPublishingArticle" class="size-4 animate-spin" /><Send v-else class="size-4" /> Publish to Shopify</button></div></div>
                                <input v-model="editableTitle" class="mt-3 !h-auto w-full !border-0 !p-0 text-3xl font-black tracking-tight text-zinc-950 !shadow-none focus:!ring-0" aria-label="Article title" />
                                <div class="mt-2 flex items-center text-sm font-medium text-teal-700"><span>/blogs/</span><input v-model="editableSlug" class="!h-8 min-w-0 flex-1 !border-0 !p-0 text-sm font-medium text-teal-700 !shadow-none focus:!ring-0" aria-label="Article slug" @blur="editableSlug = slugify(editableSlug)" /></div>
                                <p v-if="articleMessage" class="mt-3 rounded-lg bg-emerald-50 px-3 py-2 text-sm font-semibold text-emerald-800">{{ articleMessage }} <a v-if="articleResult.published_url" :href="articleResult.published_url" target="_blank" rel="noopener" class="underline">View on Shopify</a></p>
                                <p v-if="articleError" class="mt-3 rounded-lg bg-rose-50 px-3 py-2 text-sm font-semibold text-rose-800">{{ articleError }}</p>
                            </div>
                            <div class="article-preview my-7 min-h-80 rounded-xl border border-transparent px-3 py-2 transition hover:border-zinc-200 hover:bg-zinc-50 focus:border-teal-300 focus:bg-white focus:outline-none focus:ring-4 focus:ring-teal-50" contenteditable="true" role="textbox" aria-label="Article body" @input="editableBody = $event.currentTarget.innerHTML" v-html="editableBody"></div>
                            <div class="space-y-4 border-t border-zinc-200 pt-6">
                                <div><div class="flex justify-between gap-3"><label class="text-xs font-black uppercase tracking-wider text-zinc-500">Meta title</label><span class="text-xs text-zinc-400">{{ editableMetaTitle.length }}/70</span></div><input v-model="editableMetaTitle" maxlength="70" class="mt-2 !h-11 !rounded-xl !border-zinc-300 !px-4 !font-semibold" /></div>
                                <div><div class="flex justify-between gap-3"><label class="text-xs font-black uppercase tracking-wider text-zinc-500">Meta description</label><span class="text-xs text-zinc-400">{{ editableMetaDescription.length }}/160</span></div><textarea v-model="editableMetaDescription" maxlength="160" rows="3" class="mt-2 w-full rounded-xl border-zinc-300 px-4 py-3 text-sm leading-6"></textarea></div>
                                <div class="pt-2"><a :href="articleResult.edit_url" class="btn btn-secondary">Open full editor <ExternalLink class="size-4" /></a></div>
                            </div>
                        </article>

                        <aside class="h-fit space-y-4 xl:sticky xl:top-5">
                            <div class="rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm">
                                <PerformanceMeter :score="articleResult.score" title="Article quality" />
                                <div class="mt-5 grid grid-cols-2 gap-2 text-center text-xs"><div class="rounded-lg bg-teal-50 p-2"><strong class="block text-base text-teal-800">{{ articleResult.seo_score }}</strong><span class="text-teal-700">SEO</span></div><div class="rounded-lg bg-violet-50 p-2"><strong class="block text-base text-violet-800">{{ articleResult.readability_score }}</strong><span class="text-violet-700">Readability</span></div></div>
                            </div>
                            <div v-for="group in [{ key: 'page_overview', title: 'Page overview' }, { key: 'technical', title: 'Technical' }, { key: 'ai_coverage', title: 'AI visibility coverage' }]" :key="group.key" class="rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm">
                                <div class="flex items-center justify-between gap-3"><h3 class="font-black text-zinc-950">{{ group.title }}</h3><span class="rounded-full bg-zinc-100 px-2.5 py-1 text-xs font-black text-zinc-700">{{ articleResult[group.key].passed }}/{{ articleResult[group.key].total }}</span></div>
                                <div class="mt-4 space-y-2.5"><div v-for="check in articleResult[group.key].checks" :key="check.label" class="flex items-start gap-2 text-sm"><span class="mt-0.5 flex size-4 shrink-0 items-center justify-center rounded-full" :class="check.passed ? 'bg-teal-100 text-teal-700' : 'bg-zinc-100 text-zinc-400'"><Check class="size-3" /></span><span :class="check.passed ? 'text-zinc-700' : 'text-zinc-400'">{{ check.label }}</span></div></div>
                            </div>
                        </aside>
                    </section>
                </main>
            </div>
        </div>
    </AppLayout>
</template>

<style scoped>
.article-preview :deep(h1) { margin: 0 0 1.5rem; font-size: 1.875rem; font-weight: 900; line-height: 1.2; color: #09090b; }
.article-preview :deep(h2) { margin: 2rem 0 .75rem; font-size: 1.5rem; font-weight: 900; line-height: 1.3; color: #18181b; }
.article-preview :deep(h3) { margin: 1.5rem 0 .6rem; font-size: 1.15rem; font-weight: 800; color: #27272a; }
.article-preview :deep(p), .article-preview :deep(li) { color: #3f3f46; line-height: 1.8; }
.article-preview :deep(p) { margin: .75rem 0; }
.article-preview :deep(ul), .article-preview :deep(ol) { margin: .75rem 0; padding-left: 1.4rem; }
.article-preview :deep(ul) { list-style: disc; }
.article-preview :deep(ol) { list-style: decimal; }
.article-preview :deep(a) { color: #0f766e; text-decoration: underline; }
</style>
