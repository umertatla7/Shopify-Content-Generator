<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { ArrowLeft, ArrowRight, Check, CheckCircle2, Circle, Coins, ExternalLink, FileText, Layers3, LoaderCircle, RefreshCw, Search, Sparkles } from 'lucide-vue-next';

const props = defineProps({
    stores: Array,
    credits: Object,
    topicPlan: Object,
    topicCreditCost: Number,
    latestGeneration: Object,
    activeTopics: Array,
    keywordSuggestions: Array,
});

const selectedStoreId = computed(() => props.stores?.[0]?.id ?? '');
const remainingAllowance = computed(() => props.topicPlan?.remaining);
const initialTopicCount = computed(() => remainingAllowance.value == null ? 4 : Math.min(4, Math.max(0, Number(remainingAllowance.value))));
const activeTopics = computed(() => props.activeTopics ?? []);
const currentStep = ref(activeTopics.value.length ? 2 : 1);
const suggestionOffset = ref(0);
const selectedTopicId = ref(activeTopics.value[0]?.id ?? null);
const selectedSourceUrls = ref([]);
const outlineTitle = ref('');
const outlineSections = ref([]);
const isResearching = ref(false);
const researchStage = ref(0);
const articleStage = ref(0);
let progressTimer = null;

const workflowSteps = [
    { number: 1, title: 'Research keyword', description: 'Analyze your store and live search results.' },
    { number: 2, title: 'Choose direction', description: 'Select a topic and reference pages.' },
    { number: 3, title: 'Shape the outline', description: 'Confirm the title and article structure.' },
    { number: 4, title: 'Generate article', description: 'Create the optimized article workspace.' },
];
const researchSteps = [
    { title: 'Understanding your store', detail: 'Reading your catalog, brand voice, and customer profile.' },
    { title: 'Analyzing search results', detail: 'Reviewing ranking pages and related search demand.' },
    { title: 'Mapping search intent', detail: 'Separating informational, collection, and product-support angles.' },
    { title: 'Selecting distinct directions', detail: 'Removing repeated ideas and prioritizing the strongest topics.' },
];
const articleSteps = [
    { title: 'Confirming your brief', detail: 'Saving the topic, sources, and outline.' },
    { title: 'Preparing SEO metadata', detail: 'Creating the title, description, and keyword plan.' },
    { title: 'Building the article workspace', detail: 'Preparing the draft for writing and optimization.' },
];

const form = useForm({
    store_id: selectedStoreId.value,
    seed_keyword: '',
    count: initialTopicCount.value,
    target_country: props.stores?.[0]?.country ?? '',
    target_language: props.stores?.[0]?.primary_locale || props.stores?.[0]?.default_language || 'en',
    timezone: props.stores?.[0]?.timezone ?? '',
});

const selectedStore = computed(() => props.stores?.find((store) => String(store.id) === String(form.store_id)));
const selectedTopic = computed(() => activeTopics.value.find((topic) => Number(topic.id) === Number(selectedTopicId.value)) ?? null);
const sources = computed(() => selectedTopic.value?.response?.research?.sources ?? []);
const generationCreditCost = computed(() => Number(form.count || 0) * Number(props.topicCreditCost || 0));
const hasEnoughCredits = computed(() => generationCreditCost.value <= Number(props.credits?.balance ?? 0));
const canResearch = computed(() => Boolean(form.store_id && form.seed_keyword.trim() && Number(form.count) > 0 && hasEnoughCredits.value && !isResearching.value));
const seedKeyword = computed(() => props.latestGeneration?.metadata?.seed_keyword || selectedTopic.value?.primary_keyword || 'your keyword');
const visibleKeywordSuggestions = computed(() => {
    const suggestions = props.keywordSuggestions ?? [];
    if (suggestions.length <= 4) return suggestions;
    return Array.from({ length: 4 }, (_, index) => suggestions[(suggestionOffset.value + index) % suggestions.length]);
});
const appBasePath = typeof window === 'undefined' ? '' : (window.location.pathname.match(/^(.*)\/topics(?:\/|$)/)?.[1] ?? '');
const appUrl = (path) => `${appBasePath}${path}`;
const intentLabel = (topic) => topic.response?.blog_intent || topic.search_intent || 'Blog';
const isRecommended = (topic) => Number(topic.id) === Number(activeTopics.value[0]?.id);

watch(selectedTopic, (topic) => {
    if (!topic) return;
    outlineTitle.value = topic.title;
    outlineSections.value = [...(topic.suggested_outline ?? [])];
    selectedSourceUrls.value = (topic.response?.research?.sources ?? []).map((source) => source.url);
}, { immediate: true });

watch(activeTopics, (topics) => {
    if (topics.length && !topics.some((topic) => Number(topic.id) === Number(selectedTopicId.value))) selectedTopicId.value = topics[0].id;
}, { immediate: true });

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
        if (!Number(response.data?.topic_count)) throw new Error('No genuinely new directions were found. Try a more specific keyword.');
        router.reload({
            only: ['credits', 'topicPlan', 'latestGeneration', 'activeTopics'],
            preserveScroll: false,
            onSuccess: () => { currentStep.value = 2; },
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
    form.seed_keyword = '';
    form.count = initialTopicCount.value;
    form.clearErrors();
    currentStep.value = 1;
};
const continueToOutline = () => {
    if (!selectedTopic.value) return;
    currentStep.value = 3;
    window.scrollTo({ top: 0, behavior: 'smooth' });
};
const updateOutlineSection = (index, event) => { outlineSections.value[index] = event.target.value; };
const generateArticle = () => {
    if (!selectedTopic.value || !outlineTitle.value.trim() || !outlineSections.value.length) return;
    currentStep.value = 4;
    startProgress(articleSteps, articleStage);
    router.post(appUrl(`/topics/${selectedTopic.value.id}/generate-blog`), {
        title: outlineTitle.value.trim(),
        suggested_outline: outlineSections.value.map((section) => section.trim()).filter(Boolean),
        selected_source_urls: selectedSourceUrls.value,
    }, {
        preserveScroll: false,
        onError: (errors) => {
            stopProgress();
            currentStep.value = 3;
            form.setError('topics', Object.values(errors).flat()[0] || 'The article workspace could not be prepared.');
        },
    });
};

onBeforeUnmount(stopProgress);
</script>

<template>
    <Head title="AI Blog Generation" />
    <AppLayout>
        <template #title>AI Blog Generation</template>

        <div class="mx-auto max-w-6xl space-y-5">
            <header class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <p class="text-xs font-black uppercase tracking-[0.2em] text-teal-700">Research → direction → outline → article</p>
                    <h1 class="mt-1 text-2xl font-black tracking-tight text-zinc-950">Build one strong blog without the clutter</h1>
                    <p class="mt-1 max-w-2xl text-sm text-zinc-500">Each keyword gets its own focused workspace. Previous research never mixes into the current article.</p>
                </div>
                <button v-if="currentStep > 1" type="button" class="btn btn-secondary" @click="beginNewResearch"><RefreshCw class="size-4" /> Research another keyword</button>
            </header>

            <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-sm lg:grid lg:grid-cols-[260px_1fr]">
                <aside class="border-b border-zinc-200 bg-gradient-to-b from-zinc-50 to-white p-5 lg:min-h-[690px] lg:border-b-0 lg:border-r">
                    <div class="mb-6 flex items-center gap-3">
                        <div class="flex size-10 items-center justify-center rounded-xl bg-teal-700 text-white shadow-sm"><Sparkles class="size-5" /></div>
                        <div><p class="text-xs font-bold uppercase tracking-wider text-teal-700">Blog studio</p><p class="font-black text-zinc-950">Step {{ currentStep }} of 4</p></div>
                    </div>
                    <ol class="space-y-1">
                        <li v-for="step in workflowSteps" :key="step.number" class="flex gap-3 rounded-xl px-3 py-3" :class="currentStep === step.number ? 'bg-white shadow-sm ring-1 ring-zinc-200' : ''">
                            <div class="mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full border text-xs font-black" :class="step.number < currentStep ? 'border-teal-700 bg-teal-700 text-white' : step.number === currentStep ? 'border-teal-700 bg-teal-50 text-teal-800 ring-4 ring-teal-50' : 'border-zinc-300 bg-white text-zinc-400'">
                                <Check v-if="step.number < currentStep" class="size-4" /><span v-else>{{ step.number }}</span>
                            </div>
                            <div><p class="text-sm font-bold" :class="step.number <= currentStep ? 'text-zinc-950' : 'text-zinc-400'">{{ step.title }}</p><p class="mt-0.5 text-xs leading-5" :class="step.number <= currentStep ? 'text-zinc-500' : 'text-zinc-400'">{{ step.description }}</p></div>
                        </li>
                    </ol>
                </aside>

                <main class="min-w-0 p-5 sm:p-8">
                    <div v-if="form.errors.topics" class="mb-5 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-800">{{ form.errors.topics }}</div>

                    <section v-if="currentStep === 1 && !isResearching" class="mx-auto max-w-3xl py-4 sm:py-10">
                        <div class="mb-8 text-center">
                            <div class="mx-auto flex size-14 items-center justify-center rounded-2xl bg-teal-50 text-teal-700"><Search class="size-7" /></div>
                            <h2 class="mt-4 text-2xl font-black text-zinc-950">What should your next blog cover?</h2>
                            <p class="mt-2 text-sm text-zinc-500">Enter one seed keyword. We’ll research it and return only distinct article directions.</p>
                        </div>
                        <form @submit.prevent="generate">
                            <div class="rounded-2xl bg-gradient-to-br from-[#073b3a] via-[#075c57] to-[#087f72] p-5 shadow-lg sm:p-7">
                                <label class="text-xs font-black uppercase tracking-[0.18em] text-emerald-100">Seed keyword</label>
                                <div class="mt-3 flex flex-col gap-3 sm:flex-row">
                                    <input v-model="form.seed_keyword" class="!h-14 flex-1 !rounded-xl !border-white/20 !bg-white !px-5 !text-base !font-semibold !text-zinc-950 shadow-lg" placeholder="e.g. used snowboards" autofocus />
                                    <button class="inline-flex h-14 items-center justify-center gap-2 rounded-xl bg-[#ffcf5c] px-6 font-black text-[#173b39] shadow-lg transition hover:bg-[#ffdc83] disabled:cursor-not-allowed disabled:opacity-50" :disabled="!canResearch"><Sparkles class="size-5" /> Research keyword</button>
                                </div>
                                <div v-if="visibleKeywordSuggestions.length" class="mt-4 flex flex-wrap items-center gap-2">
                                    <span class="text-xs font-semibold text-emerald-100">Suggested for your store</span>
                                    <button v-for="keyword in visibleKeywordSuggestions" :key="keyword" type="button" class="rounded-full border border-white/20 bg-white/10 px-3 py-1.5 text-xs font-semibold text-white hover:bg-white hover:text-teal-800" @click="form.seed_keyword = keyword">{{ keyword }}</button>
                                    <button v-if="(props.keywordSuggestions?.length ?? 0) > 4" type="button" class="rounded-full p-2 text-amber-200 hover:bg-white/10" title="Change suggestions" @click="suggestionOffset = (suggestionOffset + 4) % props.keywordSuggestions.length"><RefreshCw class="size-4" /></button>
                                </div>
                            </div>
                            <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-zinc-200 bg-zinc-50 px-4 py-3 text-sm">
                                <div class="flex items-center gap-2 text-zinc-600"><Layers3 class="size-4 text-teal-700" /><span>Up to <strong class="text-zinc-950">{{ form.count }}</strong> distinct directions</span></div>
                                <div class="flex items-center gap-2 text-zinc-600"><Coins class="size-4 text-amber-700" /><span>Up to <strong class="text-zinc-950">{{ generationCreditCost }} credits</strong></span></div>
                            </div>
                            <p v-if="form.count < 1" class="mt-3 text-center text-sm font-semibold text-rose-700">Your monthly topic research allowance has been used.</p>
                        </form>
                    </section>

                    <section v-else-if="currentStep === 1" class="mx-auto max-w-3xl py-4">
                        <div class="mb-8 text-center"><LoaderCircle class="mx-auto size-10 animate-spin text-teal-700" /><h2 class="mt-4 text-2xl font-black text-zinc-950">Researching “{{ form.seed_keyword }}”</h2><p class="mt-2 text-sm text-zinc-500">We’re building distinct directions from your store and current search results.</p></div>
                        <div class="space-y-3">
                            <div v-for="(step, index) in researchSteps" :key="step.title" class="flex gap-4 rounded-xl border p-4" :class="index === researchStage ? 'border-teal-200 bg-teal-50' : index < researchStage ? 'border-zinc-200 bg-white' : 'border-zinc-100 bg-zinc-50 opacity-60'">
                                <div class="flex size-8 shrink-0 items-center justify-center rounded-full" :class="index < researchStage ? 'bg-teal-700 text-white' : index === researchStage ? 'bg-white text-teal-700 ring-4 ring-teal-100' : 'bg-white text-zinc-400'"><Check v-if="index < researchStage" class="size-4" /><LoaderCircle v-else-if="index === researchStage" class="size-4 animate-spin" /><span v-else class="text-xs font-bold">{{ index + 1 }}</span></div>
                                <div><p class="font-bold text-zinc-950">{{ step.title }}</p><p class="mt-1 text-sm text-zinc-500">{{ step.detail }}</p></div>
                            </div>
                        </div>
                    </section>

                    <section v-else-if="currentStep === 2" class="space-y-7">
                        <div><p class="text-xs font-black uppercase tracking-[0.18em] text-teal-700">{{ seedKeyword }}</p><h2 class="mt-1 text-2xl font-black text-zinc-950">Choose the article direction</h2><p class="mt-1 text-sm text-zinc-500">Every option creates a blog. The label only describes the customer intent it supports.</p></div>
                        <div class="space-y-3">
                            <button v-for="topic in activeTopics" :key="topic.id" type="button" class="flex w-full items-center gap-4 rounded-xl border p-4 text-left transition" :class="Number(selectedTopicId) === Number(topic.id) ? 'border-teal-700 bg-teal-50/60 ring-2 ring-teal-100' : 'border-zinc-200 bg-white hover:border-teal-300'" @click="selectedTopicId = topic.id">
                                <CheckCircle2 v-if="Number(selectedTopicId) === Number(topic.id)" class="size-6 shrink-0 text-teal-700" /><Circle v-else class="size-6 shrink-0 text-zinc-300" />
                                <div class="min-w-0 flex-1"><div class="flex flex-wrap items-center gap-2"><h3 class="font-black text-zinc-950">{{ topic.title }}</h3><span class="rounded-full bg-violet-100 px-2.5 py-1 text-xs font-bold text-violet-800">{{ intentLabel(topic) }}</span></div></div>
                                <span v-if="isRecommended(topic)" class="rounded-full bg-amber-100 px-2.5 py-1 text-xs font-black text-amber-800">Recommended</span>
                            </button>
                        </div>
                        <div class="border-t border-zinc-200 pt-7">
                            <div class="mb-3 flex items-end justify-between gap-4"><div><h3 class="text-lg font-black text-zinc-950">Choose reference pages</h3><p class="mt-1 text-sm text-zinc-500">Used for coverage and structure—not for copying.</p></div><span class="text-xs font-bold text-zinc-500">{{ selectedSourceUrls.length }} / {{ sources.length }} selected</span></div>
                            <div v-if="sources.length" class="max-h-72 divide-y divide-zinc-100 overflow-y-auto rounded-xl border border-zinc-200">
                                <label v-for="source in sources" :key="source.url" class="flex cursor-pointer items-start gap-3 p-4 hover:bg-zinc-50">
                                    <input v-model="selectedSourceUrls" type="checkbox" :value="source.url" class="mt-1 size-4 rounded border-zinc-300 text-teal-700 focus:ring-teal-600" />
                                    <div class="min-w-0 flex-1"><p class="truncate text-sm font-bold text-zinc-900">{{ source.title || source.domain }}</p><p class="mt-1 truncate text-xs text-zinc-500">{{ source.domain }}</p></div>
                                    <a :href="source.url" target="_blank" rel="noopener" class="rounded-md p-1.5 text-zinc-400 hover:bg-white hover:text-teal-700" @click.stop><ExternalLink class="size-4" /></a>
                                </label>
                            </div>
                            <div v-else class="rounded-xl border border-dashed border-zinc-300 p-5 text-sm text-zinc-500">No public reference pages were available. Store data will remain the source of truth.</div>
                        </div>
                        <div class="flex justify-end"><button class="btn btn-primary" type="button" :disabled="!selectedTopic" @click="continueToOutline">Continue to outline <ArrowRight class="size-4" /></button></div>
                    </section>

                    <section v-else-if="currentStep === 3" class="space-y-6">
                        <div><p class="text-xs font-black uppercase tracking-[0.18em] text-teal-700">Selected direction</p><h2 class="mt-1 text-2xl font-black text-zinc-950">Shape the article outline</h2><p class="mt-1 text-sm text-zinc-500">Make final changes before we prepare the article workspace.</p></div>
                        <div><label class="text-sm font-bold text-zinc-800">Blog title</label><input v-model="outlineTitle" class="mt-2 !h-12 !rounded-xl !border-zinc-300 !px-4 !font-semibold" /></div>
                        <div>
                            <div class="mb-3 flex items-center justify-between"><label class="text-sm font-bold text-zinc-800">Article sections</label><button type="button" class="text-sm font-bold text-teal-700" @click="outlineSections.push('New section')">+ Add section</button></div>
                            <div class="space-y-2">
                                <div v-for="(section, index) in outlineSections" :key="index" class="flex items-center gap-3 rounded-xl border border-zinc-200 bg-white p-2.5">
                                    <span class="flex size-7 shrink-0 items-center justify-center rounded-lg bg-zinc-100 text-xs font-black text-zinc-500">{{ index + 1 }}</span>
                                    <input :value="section" class="!h-9 min-w-0 flex-1 !border-0 !bg-transparent !px-1 !font-semibold !shadow-none focus:!ring-0" @input="updateOutlineSection(index, $event)" />
                                    <button type="button" class="rounded-lg px-2 py-1 text-xs font-bold text-zinc-400 hover:bg-rose-50 hover:text-rose-700" @click="outlineSections.splice(index, 1)">Remove</button>
                                </div>
                            </div>
                        </div>
                        <div class="rounded-xl bg-teal-50 p-4 text-sm text-teal-900"><strong>{{ selectedSourceUrls.length }}</strong> reference pages and your store profile will guide this article.</div>
                        <div class="flex flex-wrap justify-between gap-3"><button class="btn btn-secondary" type="button" @click="currentStep = 2"><ArrowLeft class="size-4" /> Back</button><button class="btn btn-primary" type="button" :disabled="!outlineTitle.trim() || !outlineSections.length" @click="generateArticle"><Sparkles class="size-4" /> Prepare article <ArrowRight class="size-4" /></button></div>
                    </section>

                    <section v-else class="mx-auto max-w-3xl py-4 sm:py-10">
                        <div class="mb-8 text-center"><div class="mx-auto flex size-14 items-center justify-center rounded-2xl bg-violet-50 text-violet-700"><FileText class="size-7" /></div><h2 class="mt-4 text-2xl font-black text-zinc-950">Preparing your article</h2><p class="mt-2 text-sm text-zinc-500">Your direction, references, and outline are becoming an editable blog workspace.</p></div>
                        <div class="space-y-3">
                            <div v-for="(step, index) in articleSteps" :key="step.title" class="flex gap-4 rounded-xl border p-4" :class="index === articleStage ? 'border-violet-200 bg-violet-50' : index < articleStage ? 'border-zinc-200 bg-white' : 'border-zinc-100 bg-zinc-50 opacity-60'">
                                <div class="flex size-8 shrink-0 items-center justify-center rounded-full" :class="index < articleStage ? 'bg-violet-700 text-white' : index === articleStage ? 'bg-white text-violet-700 ring-4 ring-violet-100' : 'bg-white text-zinc-400'"><Check v-if="index < articleStage" class="size-4" /><LoaderCircle v-else-if="index === articleStage" class="size-4 animate-spin" /><span v-else class="text-xs font-bold">{{ index + 1 }}</span></div>
                                <div><p class="font-bold text-zinc-950">{{ step.title }}</p><p class="mt-1 text-sm text-zinc-500">{{ step.detail }}</p></div>
                            </div>
                        </div>
                    </section>
                </main>
            </div>
        </div>
    </AppLayout>
</template>
