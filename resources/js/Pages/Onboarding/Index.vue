<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import {
    ArrowLeft, ArrowRight, BadgeCheck, BookOpenText, Check, CheckCircle2, ChevronRight,
    CircleAlert, FileSearch, Gauge, LoaderCircle, Search, ShieldCheck, Sparkles, Store,
    Tags, Target, WandSparkles, X,
} from 'lucide-vue-next';

const props = defineProps({
    primaryStore: Object,
    checklist: Object,
    wizard: Object,
    profileSuggestions: Object,
    auditPreview: Object,
    plans: Array,
});

const page = usePage();
const brandLogo = '/images/growshophigh-app-icon.png';
const auditError = computed(() => page.props.errors?.audit ?? null);
const selectedGoal = ref(props.wizard?.goal ?? null);
const localStep = ref(props.checklist?.catalog_synced ? (props.wizard?.step ?? 'goal') : 'prepare');
const connecting = ref(false);
const auditRunning = ref(false);
const auditPhase = ref(0);
const profileAnalysisRunning = ref(false);
const tagDrafts = reactive({ primary_products: '', attributes: '', audience: '' });
let syncPoll = null;
let auditTimer = null;

const savedProfile = props.wizard?.profile ?? {};
const initialSuggestions = props.profileSuggestions ?? {};
const suggestions = computed(() => props.profileSuggestions ?? {});
const profileForm = useForm({
    brand_name: savedProfile.brand_name ?? initialSuggestions.brand_name ?? '',
    country: savedProfile.country ?? initialSuggestions.country ?? '',
    language: savedProfile.language ?? initialSuggestions.language ?? 'en',
    brand_voice: savedProfile.brand_voice ?? initialSuggestions.brand_voice ?? '',
    primary_products: [...(savedProfile.primary_products ?? initialSuggestions.primary_products ?? [])],
    attributes: [...(savedProfile.attributes ?? initialSuggestions.attributes ?? [])],
    audience: [...(savedProfile.audience ?? initialSuggestions.audience ?? [])],
});

const syncReady = computed(() => Boolean(props.checklist?.catalog_synced));
const activeStep = computed(() => syncReady.value ? localStep.value : 'prepare');
const latestSyncStatus = computed(() => props.primaryStore?.latest_sync_log?.status ?? null);
const paidPlan = computed(() => props.plans?.find((plan) => plan.key === 'growth' || plan.key === 'starter' && Number(plan.monthly_price) > 0)
    ?? props.plans?.find((plan) => Number(plan.monthly_price) > 0));
const freePlan = computed(() => props.plans?.find((plan) => plan.key === 'free'));
const destination = computed(() => selectedGoal.value === 'content' ? '/products' : '/store-audit');

const progressIndex = computed(() => ({ goal: 1, seo_result: 2, profile: 2, plan: 3, complete: 4 }[activeStep.value] ?? 0));
const progressLabel = computed(() => ({
    prepare: 'Preparing your workspace', goal: 'Choose your first goal', seo_result: 'Your SEO snapshot',
    profile: 'Confirm your business', plan: 'Choose how to begin', complete: 'Setup complete',
}[activeStep.value]));

const syncStages = computed(() => {
    const status = latestSyncStatus.value;
    return [
        { label: 'Secure Shopify connection', done: true, active: false },
        { label: 'Import products and collections', done: syncReady.value, active: ['pending', 'running'].includes(status) || connecting.value },
        { label: 'Learn your store structure', done: syncReady.value, active: false },
        { label: 'Prepare your workspace', done: syncReady.value, active: false },
    ];
});

const auditStages = [
    { title: 'Reading your storefront', note: 'Checking the homepage and search signals.' },
    { title: 'Reviewing important pages', note: 'Measuring product and collection readiness.' },
    { title: 'Checking technical health', note: 'Testing performance and crawl signals.' },
    { title: 'Prioritizing your fixes', note: 'Putting the highest-impact work first.' },
];

watch(() => props.wizard?.step, (step) => { if (step) localStep.value = step; });
watch(syncReady, (ready) => {
    if (ready && localStep.value === 'prepare') {
        localStep.value = props.wizard?.goal ? (props.wizard.step ?? 'goal') : 'goal';
        stopSyncPolling();
    }
});

const startSyncPolling = () => {
    if (syncPoll) return;
    syncPoll = window.setInterval(() => router.reload({ only: ['primaryStore', 'checklist', 'wizard', 'profileSuggestions'] }), 3500);
};
const stopSyncPolling = () => {
    if (syncPoll) window.clearInterval(syncPoll);
    syncPoll = null;
};

const connectStore = () => {
    if (!props.primaryStore?.id || connecting.value) return;
    connecting.value = true;
    startSyncPolling();
    router.post(`/stores/${props.primaryStore.id}/sync`, {}, {
        preserveScroll: true,
        onFinish: () => { connecting.value = false; },
    });
};

const persist = (payload, options = {}) => router.patch('/onboarding', payload, {
    preserveScroll: true,
    ...options,
});

const runAudit = () => {
    auditRunning.value = true;
    auditPhase.value = 0;
    auditTimer = window.setInterval(() => { auditPhase.value = Math.min(3, auditPhase.value + 1); }, 4500);
    router.post('/onboarding/audit', {}, {
        preserveScroll: true,
        onSuccess: () => { localStep.value = 'seo_result'; },
        onFinish: () => {
            auditRunning.value = false;
            if (auditTimer) window.clearInterval(auditTimer);
            auditTimer = null;
        },
    });
};

const continueGoal = () => {
    if (!selectedGoal.value) return;
    if (selectedGoal.value === 'content') {
        profileAnalysisRunning.value = true;
        router.post('/onboarding/profile-suggestions', {}, {
            preserveScroll: true,
            onSuccess: () => { localStep.value = 'profile'; },
            onFinish: () => { profileAnalysisRunning.value = false; },
        });
        return;
    }

    persist({ goal: 'seo', step: 'seo_result' }, {
        onSuccess: runAudit,
    });
};

const addTag = (field) => {
    const value = tagDrafts[field].trim().replace(/,$/, '');
    if (!value || profileForm[field].includes(value)) return;
    const limits = { primary_products: 6, attributes: 8, audience: 6 };
    if (profileForm[field].length < limits[field]) profileForm[field].push(value);
    tagDrafts[field] = '';
};
const removeTag = (field, index) => profileForm[field].splice(index, 1);
const addSuggestion = (field, value) => {
    if (!value || profileForm[field].includes(value)) return;
    const limits = { primary_products: 6, attributes: 8, audience: 6 };
    if (profileForm[field].length < limits[field]) profileForm[field].push(value);
};
const availableSuggestions = (field) => (suggestions.value.options?.[field] ?? [])
    .filter((value) => !profileForm[field].includes(value));
const handleTagKey = (field, event) => {
    if (event.key === 'Enter' || event.key === ',') {
        event.preventDefault();
        addTag(field);
    }
};

const refreshProfileSuggestions = () => {
    profileAnalysisRunning.value = true;
    router.post('/onboarding/profile-suggestions', { force: true }, {
        preserveScroll: true,
        onFinish: () => { profileAnalysisRunning.value = false; },
    });
};

const saveProfile = () => {
    ['primary_products', 'attributes', 'audience'].forEach((field) => addTag(field));
    profileForm.transform((data) => ({ goal: 'content', step: 'plan', profile: data }))
        .patch('/onboarding', {
            preserveScroll: true,
            onSuccess: () => { localStep.value = 'plan'; },
        });
};

const goToPlan = () => {
    localStep.value = 'plan';
    persist({ goal: selectedGoal.value, step: 'plan' });
};
const goBack = () => {
    if (activeStep.value === 'plan') localStep.value = selectedGoal.value === 'content' ? 'profile' : 'seo_result';
    else if (['profile', 'seo_result'].includes(activeStep.value)) localStep.value = 'goal';
    persist({ goal: selectedGoal.value, step: localStep.value });
};

const finishFree = () => persist({
    goal: selectedGoal.value, step: 'complete', selected_plan: freePlan.value?.key ?? 'free', completed: true,
}, { onSuccess: () => router.visit(destination.value) });

const choosePaid = () => {
    if (!paidPlan.value) return;
    persist({ goal: selectedGoal.value, step: 'plan', selected_plan: paidPlan.value.key }, {
        onSuccess: () => router.post(`/billing/plans/${paidPlan.value.id}/subscribe`),
    });
};

onMounted(() => {
    if (['pending', 'running'].includes(latestSyncStatus.value)) startSyncPolling();
});
onBeforeUnmount(() => {
    stopSyncPolling();
    if (auditTimer) window.clearInterval(auditTimer);
});
</script>

<template>
    <Head title="Set up GrowShopHigh" />

    <main class="onboarding-shell relative min-h-screen overflow-hidden bg-[#f7f8fc] text-slate-950">
        <div class="pointer-events-none absolute inset-0 overflow-hidden" aria-hidden="true">
            <div class="absolute -right-32 -top-48 size-[34rem] rounded-full bg-gradient-to-br from-violet-200/55 via-indigo-100/50 to-transparent blur-3xl"></div>
            <div class="absolute -bottom-64 -left-32 size-[38rem] rounded-full bg-gradient-to-tr from-cyan-100/70 via-sky-100/35 to-transparent blur-3xl"></div>
            <div class="absolute inset-0 opacity-[0.035]" style="background-image: radial-gradient(#172554 1px, transparent 1px); background-size: 28px 28px;"></div>
        </div>

        <header class="relative z-10 flex min-h-20 items-center justify-between border-b border-white/80 bg-white/75 px-5 backdrop-blur-xl sm:px-8">
            <div class="flex items-center gap-3">
                <img :src="brandLogo" alt="" class="size-10 rounded-xl shadow-sm" />
                <div>
                    <p class="font-bold tracking-tight">GrowShopHigh</p>
                    <p class="text-xs text-slate-500">Store growth workspace</p>
                </div>
            </div>
            <div v-if="activeStep !== 'prepare'" class="hidden items-center gap-3 sm:flex">
                <span class="text-sm font-medium text-slate-500">{{ progressLabel }}</span>
                <div class="flex gap-1.5" aria-label="Setup progress">
                    <span v-for="index in 4" :key="index" class="h-1.5 rounded-full transition-all duration-300"
                        :class="index <= progressIndex ? 'w-8 bg-indigo-600' : 'w-4 bg-slate-200'"></span>
                </div>
            </div>
            <span class="rounded-full border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-600">
                {{ props.primaryStore?.name ?? 'Shopify store' }}
            </span>
        </header>

        <div class="relative z-10 mx-auto flex min-h-[calc(100vh-5rem)] max-w-7xl items-center justify-center px-4 py-10 sm:px-6 lg:px-8">
            <!-- Preparation -->
            <section v-if="activeStep === 'prepare'" class="grid w-full max-w-5xl overflow-hidden rounded-[2rem] border border-white bg-white shadow-[0_30px_90px_-35px_rgba(30,41,59,.28)] lg:grid-cols-[1.08fr_.92fr]">
                <div class="relative overflow-hidden bg-gradient-to-br from-[#172554] via-[#312e81] to-[#6d28d9] p-8 text-white sm:p-12">
                    <div class="absolute -right-20 -top-20 size-64 rounded-full border border-white/15"></div>
                    <div class="absolute -right-8 top-20 size-40 rounded-full border border-white/10"></div>
                    <Sparkles class="size-10 text-cyan-300" aria-hidden="true" />
                    <p class="mt-8 text-sm font-semibold uppercase tracking-[.22em] text-indigo-200">Your store, understood</p>
                    <h1 class="mt-3 max-w-lg text-4xl font-black leading-tight tracking-[-.04em] sm:text-5xl">A clearer path to better growth.</h1>
                    <p class="mt-5 max-w-md text-base leading-7 text-indigo-100">We’ll learn from your real Shopify data, then help you choose the first improvement that matters.</p>
                    <div class="mt-10 flex items-center gap-3 text-sm text-indigo-100">
                        <ShieldCheck class="size-5 text-emerald-300" />
                        Your store stays in your control.
                    </div>
                </div>
                <div class="p-8 sm:p-12">
                    <span class="inline-flex items-center gap-2 rounded-full bg-indigo-50 px-3 py-1.5 text-xs font-bold text-indigo-700">
                        <LoaderCircle v-if="connecting || ['pending', 'running'].includes(latestSyncStatus)" class="size-4 animate-spin" />
                        <Store v-else class="size-4" />
                        {{ connecting || ['pending', 'running'].includes(latestSyncStatus) ? 'Import in progress' : 'Ready to begin' }}
                    </span>
                    <h2 class="mt-5 text-3xl font-black tracking-[-.035em]">Prepare your workspace</h2>
                    <p class="mt-3 text-slate-600">One secure import gives every recommendation the right context.</p>

                    <ol class="mt-8 space-y-4">
                        <li v-for="(stage, index) in syncStages" :key="stage.label" class="flex items-center gap-4">
                            <span class="grid size-9 shrink-0 place-items-center rounded-full border text-sm font-bold"
                                :class="stage.done ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : stage.active ? 'border-indigo-300 bg-indigo-50 text-indigo-700' : 'border-slate-200 bg-white text-slate-400'">
                                <Check v-if="stage.done" class="size-4" />
                                <LoaderCircle v-else-if="stage.active" class="size-4 animate-spin" />
                                <span v-else>{{ index + 1 }}</span>
                            </span>
                            <span class="font-semibold" :class="stage.done || stage.active ? 'text-slate-900' : 'text-slate-500'">{{ stage.label }}</span>
                        </li>
                    </ol>

                    <button type="button" class="mt-9 inline-flex min-h-12 w-full items-center justify-center gap-2 rounded-xl bg-indigo-600 px-5 font-bold text-white shadow-lg shadow-indigo-200 transition hover:-translate-y-0.5 hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-60"
                        :disabled="!props.primaryStore?.id || connecting || ['pending', 'running'].includes(latestSyncStatus)" @click="connectStore">
                        {{ connecting || ['pending', 'running'].includes(latestSyncStatus) ? 'Preparing your store…' : 'Prepare my store' }}
                        <ArrowRight v-if="!connecting" class="size-4" />
                    </button>
                    <p v-if="latestSyncStatus === 'failed'" class="mt-3 flex items-center gap-2 text-sm font-medium text-rose-700"><CircleAlert class="size-4" />The import paused. Try again to continue.</p>
                </div>
            </section>

            <!-- Goal selection -->
            <section v-else-if="activeStep === 'goal'" class="w-full max-w-5xl">
                <div class="text-center">
                    <span class="inline-flex items-center gap-2 rounded-full border border-indigo-100 bg-white px-3 py-1.5 text-xs font-bold text-indigo-700 shadow-sm"><Sparkles class="size-4" />Personalized for {{ props.primaryStore?.name }}</span>
                    <h1 class="mx-auto mt-5 max-w-2xl text-4xl font-black tracking-[-.045em] sm:text-5xl">What should we improve first?</h1>
                    <p class="mx-auto mt-4 max-w-xl text-lg text-slate-600">Pick one starting point. You can use every available tool later.</p>
                </div>

                <div class="mt-10 grid gap-5 md:grid-cols-2" role="radiogroup" aria-label="Choose your first goal">
                    <button type="button" role="radio" :aria-checked="selectedGoal === 'seo'" @click="selectedGoal = 'seo'"
                        class="group relative overflow-hidden rounded-[1.75rem] border-2 bg-white p-7 text-left shadow-[0_20px_50px_-35px_rgba(30,41,59,.45)] transition duration-300 hover:-translate-y-1"
                        :class="selectedGoal === 'seo' ? 'border-indigo-500 ring-4 ring-indigo-100' : 'border-white hover:border-indigo-200'">
                        <span class="grid size-14 place-items-center rounded-2xl bg-gradient-to-br from-indigo-500 to-violet-600 text-white shadow-lg shadow-indigo-200"><FileSearch class="size-7" /></span>
                        <CheckCircle2 v-if="selectedGoal === 'seo'" class="absolute right-6 top-6 size-6 text-indigo-600" />
                        <h2 class="mt-8 text-2xl font-black tracking-tight">Find what’s holding SEO back</h2>
                        <p class="mt-3 max-w-sm leading-6 text-slate-600">Get a clear health score and the issues worth fixing first.</p>
                        <span class="mt-7 inline-flex items-center gap-2 text-sm font-bold text-indigo-700">Explore store health <ChevronRight class="size-4 transition group-hover:translate-x-1" /></span>
                        <div class="absolute -bottom-20 -right-20 size-48 rounded-full bg-indigo-50 transition group-hover:scale-110"></div>
                    </button>

                    <button type="button" role="radio" :aria-checked="selectedGoal === 'content'" @click="selectedGoal = 'content'"
                        class="group relative overflow-hidden rounded-[1.75rem] border-2 bg-white p-7 text-left shadow-[0_20px_50px_-35px_rgba(30,41,59,.45)] transition duration-300 hover:-translate-y-1"
                        :class="selectedGoal === 'content' ? 'border-cyan-500 ring-4 ring-cyan-100' : 'border-white hover:border-cyan-200'">
                        <span class="grid size-14 place-items-center rounded-2xl bg-gradient-to-br from-cyan-500 to-blue-600 text-white shadow-lg shadow-cyan-200"><WandSparkles class="size-7" /></span>
                        <CheckCircle2 v-if="selectedGoal === 'content'" class="absolute right-6 top-6 size-6 text-cyan-600" />
                        <h2 class="mt-8 text-2xl font-black tracking-tight">Create content customers trust</h2>
                        <p class="mt-3 max-w-sm leading-6 text-slate-600">Build accurate product and collection content around your brand.</p>
                        <span class="mt-7 inline-flex items-center gap-2 text-sm font-bold text-cyan-700">Shape my content <ChevronRight class="size-4 transition group-hover:translate-x-1" /></span>
                        <div class="absolute -bottom-20 -right-20 size-48 rounded-full bg-cyan-50 transition group-hover:scale-110"></div>
                    </button>
                </div>

                <div class="mt-8 flex justify-center">
                    <button type="button" class="inline-flex min-h-12 items-center gap-2 rounded-xl bg-slate-950 px-7 font-bold text-white shadow-xl shadow-slate-300 transition hover:-translate-y-0.5 hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-40" :disabled="!selectedGoal" @click="continueGoal">
                        Continue <ArrowRight class="size-4" />
                    </button>
                </div>
            </section>

            <!-- SEO result -->
            <section v-else-if="activeStep === 'seo_result'" class="w-full max-w-5xl">
                <div v-if="!props.auditPreview && auditError" class="mx-auto max-w-xl rounded-[2rem] border border-rose-100 bg-white p-10 text-center shadow-[0_30px_90px_-35px_rgba(30,41,59,.3)]">
                    <div class="mx-auto grid size-20 place-items-center rounded-3xl bg-rose-50 text-rose-600"><CircleAlert class="size-9" /></div>
                    <h1 class="mt-6 text-3xl font-black tracking-tight">The check paused unexpectedly.</h1>
                    <p class="mt-3 text-slate-600">{{ auditError }}</p>
                    <button type="button" class="mt-7 inline-flex min-h-12 items-center gap-2 rounded-xl bg-slate-950 px-7 font-bold text-white hover:bg-indigo-700" @click="runAudit"><Search class="size-4" />Try again</button>
                </div>
                <div v-else-if="!props.auditPreview" class="mx-auto max-w-xl rounded-[2rem] border border-white bg-white p-10 text-center shadow-[0_30px_90px_-35px_rgba(30,41,59,.3)]">
                    <div class="mx-auto grid size-20 place-items-center rounded-3xl bg-gradient-to-br from-indigo-500 to-violet-600 text-white shadow-xl shadow-indigo-200"><Search class="size-9" /></div>
                    <p class="mt-7 text-sm font-bold uppercase tracking-[.18em] text-indigo-600">Store health check</p>
                    <h1 class="mt-3 text-3xl font-black tracking-tight">Ready to check your store.</h1>
                    <p class="mt-3 text-slate-600">We’ll measure storefront, content and technical signals.</p>
                    <button type="button" class="mt-7 inline-flex min-h-12 items-center gap-2 rounded-xl bg-slate-950 px-7 font-bold text-white hover:bg-indigo-700" @click="runAudit"><Search class="size-4" />Run my first check</button>
                </div>

                <template v-else>
                    <div class="text-center">
                        <span class="inline-flex items-center gap-2 rounded-full bg-white px-3 py-1.5 text-xs font-bold text-indigo-700 shadow-sm"><BadgeCheck class="size-4" />First check complete</span>
                        <h1 class="mt-5 text-4xl font-black tracking-[-.045em]">Your SEO starting point is clear.</h1>
                        <p class="mt-3 text-slate-600">Only measured checks are included in this score.</p>
                    </div>
                    <div class="mt-9 grid gap-5 lg:grid-cols-[.82fr_1.18fr]">
                        <article class="rounded-[2rem] bg-gradient-to-br from-[#172554] via-[#312e81] to-[#6d28d9] p-8 text-white shadow-xl shadow-indigo-200/60">
                            <p class="text-sm font-bold uppercase tracking-[.18em] text-indigo-200">Store health</p>
                            <div class="mt-7 flex items-end gap-3"><span class="text-7xl font-black tracking-[-.06em]">{{ props.auditPreview.score }}</span><span class="mb-2 text-xl text-indigo-200">/100</span></div>
                            <div class="mt-6 h-2.5 overflow-hidden rounded-full bg-white/15"><div class="h-full rounded-full bg-gradient-to-r from-cyan-300 to-emerald-300" :style="{ width: `${props.auditPreview.score}%` }"></div></div>
                            <p class="mt-5 text-sm leading-6 text-indigo-100">A practical readiness score—not a ranking or traffic prediction.</p>
                        </article>
                        <div class="grid gap-4 sm:grid-cols-3 lg:grid-cols-1">
                            <article class="flex items-center justify-between rounded-2xl border border-rose-100 bg-white p-5"><div><p class="text-sm font-semibold text-slate-500">Fix first</p><p class="mt-1 text-3xl font-black">{{ props.auditPreview.critical }}</p></div><span class="grid size-11 place-items-center rounded-xl bg-rose-50 text-rose-600"><CircleAlert class="size-5" /></span></article>
                            <article class="flex items-center justify-between rounded-2xl border border-amber-100 bg-white p-5"><div><p class="text-sm font-semibold text-slate-500">Improve</p><p class="mt-1 text-3xl font-black">{{ props.auditPreview.improvements }}</p></div><span class="grid size-11 place-items-center rounded-xl bg-amber-50 text-amber-600"><Gauge class="size-5" /></span></article>
                            <article class="flex items-center justify-between rounded-2xl border border-emerald-100 bg-white p-5"><div><p class="text-sm font-semibold text-slate-500">Passed</p><p class="mt-1 text-3xl font-black">{{ props.auditPreview.passed }}</p></div><span class="grid size-11 place-items-center rounded-xl bg-emerald-50 text-emerald-600"><CheckCircle2 class="size-5" /></span></article>
                        </div>
                    </div>
                    <div v-if="props.auditPreview.top_fixes?.length" class="mt-5 rounded-2xl border border-slate-200 bg-white p-5">
                        <p class="text-sm font-bold text-slate-900">Your first priorities</p>
                        <div class="mt-3 grid gap-3 md:grid-cols-3">
                            <div v-for="fix in props.auditPreview.top_fixes" :key="fix.id" class="rounded-xl bg-slate-50 p-4"><p class="text-xs font-bold uppercase tracking-wide text-indigo-600">{{ fix.group }}</p><p class="mt-2 font-bold">{{ fix.label }}</p></div>
                        </div>
                    </div>
                    <div class="mt-7 flex items-center justify-between"><button type="button" class="inline-flex items-center gap-2 rounded-xl px-4 py-3 font-bold text-slate-600 hover:bg-white" @click="goBack"><ArrowLeft class="size-4" />Back</button><button type="button" class="inline-flex min-h-12 items-center gap-2 rounded-xl bg-slate-950 px-7 font-bold text-white hover:bg-indigo-700" @click="goToPlan">Choose how to begin <ArrowRight class="size-4" /></button></div>
                </template>
            </section>

            <!-- Business profile -->
            <section v-else-if="activeStep === 'profile'" class="w-full max-w-5xl">
                <div class="text-center"><span class="inline-flex items-center gap-2 rounded-full bg-white px-3 py-1.5 text-xs font-bold text-cyan-700 shadow-sm"><BookOpenText class="size-4" />Store intelligence</span><h1 class="mt-5 text-4xl font-black tracking-[-.045em]">Make sure we understand your business.</h1><p class="mx-auto mt-3 max-w-2xl text-slate-600">Confirm these details once. We’ll use them to keep future content accurate.</p></div>
                <form class="mt-9 rounded-[2rem] border border-white bg-white p-6 shadow-[0_30px_90px_-40px_rgba(30,41,59,.3)] sm:p-8" @submit.prevent="saveProfile">
                    <div class="mb-6 flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-gradient-to-r from-indigo-50 via-violet-50 to-cyan-50 p-4">
                        <div><p class="text-sm font-bold text-slate-900">Suggestions prepared from your Shopify store</p><p class="mt-1 text-xs text-slate-600">Selected values are editable. Tap any suggestion below to add it.</p></div>
                        <button type="button" class="inline-flex items-center gap-2 rounded-xl border border-indigo-200 bg-white px-4 py-2.5 text-sm font-bold text-indigo-700 shadow-sm transition hover:border-indigo-300 hover:bg-indigo-50" :disabled="profileAnalysisRunning" @click="refreshProfileSuggestions"><Sparkles class="size-4" />Refresh suggestions</button>
                    </div>
                    <p v-if="page.props.errors?.profile_suggestions" class="mb-5 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{{ page.props.errors.profile_suggestions }}</p>
                    <div class="grid gap-5 md:grid-cols-3">
                        <div><div class="mb-2 flex items-center justify-between"><label for="brand-name">Brand name</label><span class="text-[11px] font-bold text-indigo-600">{{ suggestions.sources?.brand_name }}</span></div><input id="brand-name" v-model="profileForm.brand_name" required /></div>
                        <div><div class="mb-2 flex items-center justify-between"><label for="country">Primary market</label><span class="text-[11px] font-bold text-indigo-600">{{ suggestions.sources?.country }}</span></div><input id="country" v-model="profileForm.country" placeholder="e.g. United States" /></div>
                        <div><div class="mb-2 flex items-center justify-between"><label for="language">Content language</label><span class="text-[11px] font-bold text-indigo-600">{{ suggestions.sources?.language }}</span></div><input id="language" v-model="profileForm.language" placeholder="English" /></div>
                    </div>
                    <div class="mt-5">
                        <div class="mb-2 flex items-center justify-between"><label for="brand-voice">Brand voice</label><span class="text-[11px] font-bold text-violet-600">{{ suggestions.sources?.brand_voice }}</span></div>
                        <input id="brand-voice" v-model="profileForm.brand_voice" placeholder="e.g. Warm, expert and straightforward" />
                        <div v-if="suggestions.options?.brand_voice?.length" class="mt-2 flex flex-wrap gap-2">
                            <button v-for="option in suggestions.options.brand_voice" :key="option" type="button" class="rounded-full border px-3 py-1.5 text-xs font-bold transition" :class="profileForm.brand_voice === option ? 'border-violet-500 bg-violet-100 text-violet-800' : 'border-violet-200 bg-white text-violet-700 hover:border-violet-400 hover:bg-violet-50'" @click="profileForm.brand_voice = option">
                                <Check v-if="profileForm.brand_voice === option" class="mr-1 inline size-3" />{{ option }}
                            </button>
                        </div>
                    </div>

                    <div v-for="field in [{ key: 'primary_products', label: 'Primary products', source: suggestions.sources?.primary_products, icon: Tags }, { key: 'attributes', label: 'Important product attributes', source: suggestions.sources?.attributes, icon: Sparkles }, { key: 'audience', label: 'Target customers', source: suggestions.sources?.audience, icon: Target }]" :key="field.key" class="mt-5">
                        <div class="mb-2 flex items-center justify-between"><label :for="`tags-${field.key}`" class="flex items-center gap-2"><component :is="field.icon" class="size-4" />{{ field.label }}</label><span class="text-[11px] font-bold" :class="field.source === 'AI suggestion' ? 'text-violet-600' : 'text-indigo-600'">{{ field.source }}</span></div>
                        <div class="flex min-h-12 flex-wrap items-center gap-2 rounded-xl border border-slate-300 bg-white p-2 shadow-sm focus-within:border-indigo-500 focus-within:ring-2 focus-within:ring-indigo-100">
                            <span v-for="(tag, index) in profileForm[field.key]" :key="tag" class="inline-flex items-center gap-1 rounded-lg bg-indigo-50 px-2.5 py-1.5 text-sm font-semibold text-indigo-800">{{ tag }}<button type="button" class="rounded p-0.5 hover:bg-indigo-100" :aria-label="`Remove ${tag}`" @click="removeTag(field.key, index)"><X class="size-3.5" /></button></span>
                            <input :id="`tags-${field.key}`" v-model="tagDrafts[field.key]" class="!min-h-8 !min-w-40 flex-1 !border-0 !p-1 !shadow-none focus:!ring-0" placeholder="Type and press Enter" @keydown="handleTagKey(field.key, $event)" @blur="addTag(field.key)" />
                        </div>
                        <div v-if="availableSuggestions(field.key).length" class="mt-2 flex flex-wrap items-center gap-2">
                            <span class="text-[11px] font-bold uppercase tracking-wide text-slate-400">Suggestions</span>
                            <button v-for="option in availableSuggestions(field.key)" :key="option" type="button" class="inline-flex items-center gap-1 rounded-full border border-cyan-200 bg-cyan-50 px-3 py-1.5 text-xs font-bold text-cyan-800 transition hover:border-cyan-400 hover:bg-cyan-100" @click="addSuggestion(field.key, option)"><span class="text-base leading-none">+</span>{{ option }}</button>
                        </div>
                    </div>
                    <p class="mt-5 flex items-center gap-2 text-xs text-slate-500"><ShieldCheck class="size-4 text-emerald-600" />AI suggestions are never treated as facts until you confirm them.</p>
                    <div class="mt-7 flex items-center justify-between"><button type="button" class="inline-flex items-center gap-2 rounded-xl px-4 py-3 font-bold text-slate-600 hover:bg-slate-50" @click="goBack"><ArrowLeft class="size-4" />Back</button><button type="submit" class="inline-flex min-h-12 items-center gap-2 rounded-xl bg-slate-950 px-7 font-bold text-white hover:bg-indigo-700" :disabled="profileForm.processing">Looks right <ArrowRight class="size-4" /></button></div>
                </form>
            </section>

            <!-- Plan -->
            <section v-else-if="activeStep === 'plan'" class="w-full max-w-4xl">
                <div class="text-center"><span class="inline-flex items-center gap-2 rounded-full bg-white px-3 py-1.5 text-xs font-bold text-indigo-700 shadow-sm"><Sparkles class="size-4" />Your workspace is ready</span><h1 class="mt-5 text-4xl font-black tracking-[-.045em]">Choose how you want to begin.</h1><p class="mt-3 text-slate-600">Start free or unlock more work with a Shopify-approved trial.</p></div>
                <div class="mt-9 grid gap-5 md:grid-cols-2">
                    <article class="rounded-[1.75rem] border border-slate-200 bg-white p-7"><p class="text-sm font-bold text-slate-500">FREE</p><h2 class="mt-2 text-3xl font-black">Explore at your pace</h2><p class="mt-3 text-slate-600">Use the essentials and upgrade whenever you’re ready.</p><ul class="mt-7 space-y-3 text-sm font-semibold"><li class="flex gap-2"><Check class="size-5 text-emerald-600" />Confirmed store profile</li><li class="flex gap-2"><Check class="size-5 text-emerald-600" />Core content workspace</li><li class="flex gap-2"><Check class="size-5 text-emerald-600" />No card required</li></ul><button type="button" class="mt-8 min-h-12 w-full rounded-xl border border-slate-300 bg-white font-bold hover:bg-slate-50" @click="finishFree">Continue free</button></article>
                    <article v-if="paidPlan" class="relative overflow-hidden rounded-[1.75rem] bg-gradient-to-br from-[#172554] via-[#312e81] to-[#6d28d9] p-7 text-white shadow-xl shadow-indigo-200"><span class="absolute right-5 top-5 rounded-full bg-cyan-300 px-3 py-1 text-xs font-black text-slate-950">RECOMMENDED</span><p class="text-sm font-bold text-indigo-200">{{ paidPlan.name.toUpperCase() }}</p><div class="mt-2 flex items-end gap-2"><span class="text-4xl font-black">${{ Number(paidPlan.monthly_price).toFixed(0) }}</span><span class="mb-1 text-indigo-200">/ month</span></div><p class="mt-3 text-indigo-100">Move from insight to action with higher monthly limits.</p><ul class="mt-7 space-y-3 text-sm font-semibold"><li class="flex gap-2"><Check class="size-5 text-cyan-300" />{{ paidPlan.monthly_seo_report_limit }} store health checks</li><li class="flex gap-2"><Check class="size-5 text-cyan-300" />{{ paidPlan.product_description_limit }} product improvements</li><li class="flex gap-2"><Check class="size-5 text-cyan-300" />{{ paidPlan.trial_days }}-day free trial</li></ul><button type="button" class="mt-8 min-h-12 w-full rounded-xl bg-white font-black text-indigo-800 hover:bg-cyan-50" @click="choosePaid">Start free trial</button></article>
                </div>
                <button type="button" class="mx-auto mt-6 flex items-center gap-2 rounded-xl px-4 py-3 font-bold text-slate-600 hover:bg-white" @click="goBack"><ArrowLeft class="size-4" />Back</button>
                <p class="mt-4 text-center text-xs text-slate-500">Paid plans are approved and managed securely through Shopify.</p>
            </section>
        </div>

        <div v-if="auditRunning" class="fixed inset-0 z-50 grid place-items-center bg-slate-950/55 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-label="Checking your store">
            <div class="w-full max-w-lg rounded-[2rem] bg-white p-8 shadow-2xl"><div class="flex items-start gap-4"><span class="grid size-12 shrink-0 place-items-center rounded-2xl bg-indigo-600 text-white"><LoaderCircle class="size-6 animate-spin" /></span><div><p class="text-sm font-bold uppercase tracking-[.16em] text-indigo-600">Building your SEO snapshot</p><h2 class="mt-2 text-2xl font-black">{{ auditStages[auditPhase].title }}</h2><p class="mt-2 text-slate-600">{{ auditStages[auditPhase].note }}</p></div></div><div class="mt-7 h-2.5 overflow-hidden rounded-full bg-slate-100"><div class="h-full rounded-full bg-gradient-to-r from-indigo-500 via-violet-500 to-cyan-400 transition-all duration-700" :style="{ width: `${(auditPhase + 1) * 25}%` }"></div></div><div class="mt-5 grid grid-cols-4 gap-2"><span v-for="(_, index) in auditStages" :key="index" class="h-1.5 rounded-full" :class="index <= auditPhase ? 'bg-indigo-500' : 'bg-slate-200'"></span></div></div>
        </div>
        <div v-if="profileAnalysisRunning" class="fixed inset-0 z-50 grid place-items-center bg-slate-950/55 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-label="Analyzing your store profile">
            <div class="w-full max-w-md rounded-[2rem] bg-white p-8 text-center shadow-2xl">
                <span class="mx-auto grid size-16 place-items-center rounded-2xl bg-gradient-to-br from-violet-600 to-cyan-500 text-white shadow-xl shadow-violet-200"><Sparkles class="size-8 animate-pulse" /></span>
                <p class="mt-6 text-sm font-bold uppercase tracking-[.16em] text-violet-600">Store intelligence</p>
                <h2 class="mt-2 text-2xl font-black">Learning your brand and customers</h2>
                <p class="mt-3 text-sm leading-6 text-slate-600">We’re analyzing your synced products, collections, and store content to prepare suggestions you can confirm.</p>
                <div class="mt-6 h-2 overflow-hidden rounded-full bg-slate-100"><div class="h-full w-2/3 animate-pulse rounded-full bg-gradient-to-r from-violet-500 to-cyan-400"></div></div>
            </div>
        </div>
    </main>
</template>
