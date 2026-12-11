<script setup>
import { computed } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PerformanceMeter from '@/Components/PerformanceMeter.vue';
import ScoreRing from '@/Components/ScoreRing.vue';
import { ArrowRight, Bot, Coins, FileText, Gauge, Lightbulb, LockKeyhole, Search, ShoppingBag, Sparkles, Zap } from 'lucide-vue-next';

const props = defineProps({
    stats: Object,
    credits: Object,
    billing: Object,
    stores: Array,
    blogs: Array,
    latestAnalysis: Object,
    scores: Object,
});

const page = usePage();
const planAccess = computed(() => page.props.auth?.plan_access ?? page.props.auth?.account?.plan_access ?? {});
const primaryStore = computed(() => props.stores?.[0] ?? null);

const tools = computed(() => [
    { label: 'Store Audit', help: 'Find SEO and storefront issues.', href: '/store-audit', icon: Search, available: Boolean(planAccess.value.store_audit) },
    { label: 'AI Blog Studio', help: 'Research and create useful articles for your customers.', href: '/topics', icon: Lightbulb, available: Boolean(planAccess.value.topics) },
    { label: 'AI Content Optimization', help: 'Improve blogs, products, and collections.', href: '/blogs', icon: FileText, available: Boolean(planAccess.value.blogs || planAccess.value.products || planAccess.value.collections) },
    { label: 'AI Visibility', help: 'See how well AI answers cover your store.', href: '/ai-visibility', icon: Bot, available: Boolean(planAccess.value.ai_visibility) },
]);

const toolHref = (tool) => tool.available ? tool.href : '/billing';
const scoreCards = computed(() => [
    {
        key: 'store_health',
        title: 'Store health',
        eyebrow: 'SEO performance',
        description: 'A live average of the available homepage, product, collection, and blog quality pillars.',
        href: '/store-audit',
        cta: 'Review audit',
        icon: Gauge,
        data: props.scores?.store_health ?? {},
        details: [
            ['Homepage', props.scores?.store_health?.homepage_score],
            ['Products', props.scores?.store_health?.product_score],
            ['Collections', props.scores?.store_health?.collection_score],
            ['Blogs', props.scores?.store_health?.blog_score],
        ],
    },
    {
        key: 'speed',
        title: 'Speed performance',
        eyebrow: 'Mobile PageSpeed',
        description: 'The latest measured storefront speed, with desktop shown for context.',
        href: '/store-audit',
        cta: 'View speed report',
        icon: Zap,
        data: props.scores?.speed ?? {},
        details: [
            ['Mobile', props.scores?.speed?.score],
            ['Desktop', props.scores?.speed?.desktop_score],
        ],
    },
    {
        key: 'ai_visibility',
        title: 'AI visibility',
        eyebrow: 'Answer readiness',
        description: 'How clearly AI systems can understand, cite, and recommend your store.',
        href: '/ai-visibility',
        cta: 'Open AI visibility',
        icon: Sparkles,
        data: props.scores?.ai_visibility ?? {},
        details: [
            ['AEO', props.scores?.ai_visibility?.aeo_score],
            ['GEO', props.scores?.ai_visibility?.geo_score],
            ['LLM readiness', props.scores?.ai_visibility?.llm_readiness_score],
        ],
    },
]);
</script>

<template>
    <Head title="Dashboard" />
    <AppLayout>
        <template #title>Dashboard</template>

        <div class="mx-auto max-w-7xl space-y-5">
            <section class="overflow-hidden rounded-2xl border border-teal-100 bg-gradient-to-br from-white via-white to-teal-50 shadow-sm" aria-labelledby="dashboard-heading">
                <div class="p-5 sm:p-7">
                    <div class="flex flex-col gap-5 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <p class="text-xs font-bold uppercase tracking-[0.22em] text-teal-700">{{ primaryStore?.name ?? 'Your Shopify store' }}</p>
                            <h2 id="dashboard-heading" class="mt-2 text-3xl font-bold tracking-tight text-zinc-950">Your growth command center</h2>
                            <p class="mt-2 max-w-2xl text-sm leading-6 text-zinc-600">Track SEO health, storefront speed, AI visibility, and content quality from one clear workspace.</p>
                        </div>
                        <Link href="/store-audit" class="btn btn-primary shrink-0">
                            Review store audit
                            <ArrowRight class="size-4" aria-hidden="true" />
                        </Link>
                    </div>

                    <dl class="mt-6 grid gap-3 sm:grid-cols-3">
                        <div class="rounded-lg border border-zinc-200 bg-zinc-50 p-4">
                            <dt class="flex items-center gap-2 text-sm font-medium text-zinc-700"><ShoppingBag class="size-4" aria-hidden="true" /> Products</dt>
                            <dd class="mt-2 text-2xl font-bold text-zinc-950">{{ props.stats.products ?? 0 }}</dd>
                        </div>
                        <div class="rounded-lg border border-zinc-200 bg-zinc-50 p-4">
                            <dt class="flex items-center gap-2 text-sm font-medium text-zinc-700"><FileText class="size-4" aria-hidden="true" /> Blogs</dt>
                            <dd class="mt-2 text-2xl font-bold text-zinc-950">{{ props.stats.blogs ?? 0 }}</dd>
                        </div>
                        <div class="rounded-lg border border-zinc-200 bg-zinc-50 p-4">
                            <dt class="flex items-center gap-2 text-sm font-medium text-zinc-700"><Coins class="size-4" aria-hidden="true" /> Credits available</dt>
                            <dd class="mt-2 text-2xl font-bold text-zinc-950">{{ props.credits.balance.toLocaleString() }}</dd>
                        </div>
                    </dl>
                </div>
            </section>

            <section aria-labelledby="performance-heading">
                <div class="mb-3 flex items-end justify-between gap-4">
                    <div>
                        <p class="text-xs font-bold uppercase tracking-[0.2em] text-teal-700">Latest measurements</p>
                        <h2 id="performance-heading" class="mt-1 text-xl font-bold text-zinc-950">Performance overview</h2>
                    </div>
                    <span class="hidden text-xs text-zinc-500 sm:block">Content health recalculates from current saved data</span>
                </div>

                <div class="grid gap-4 lg:grid-cols-3">
                    <article v-for="card in scoreCards" :key="card.key" class="panel flex min-h-[470px] flex-col overflow-hidden">
                        <div class="flex items-start gap-3 border-b border-zinc-100 p-5">
                            <div class="grid size-10 shrink-0 place-items-center rounded-xl bg-teal-50 text-teal-800">
                                <component :is="card.icon" class="size-5" aria-hidden="true" />
                            </div>
                            <div>
                                <p class="text-[11px] font-bold uppercase tracking-[0.16em] text-teal-700">{{ card.eyebrow }}</p>
                                <h3 class="mt-1 text-lg font-bold text-zinc-950">{{ card.title }}</h3>
                            </div>
                        </div>

                        <div v-if="card.data.available" class="flex flex-1 flex-col p-5">
                            <PerformanceMeter :score="card.data.score" title="" :segments="5" />
                            <p class="mt-1 text-center text-sm leading-6 text-zinc-600">{{ card.description }}</p>
                            <dl class="mt-4 grid grid-cols-2 gap-2">
                                <div v-for="detail in card.details.filter((item) => item[1] !== null && item[1] !== undefined)" :key="detail[0]" class="rounded-xl bg-zinc-50 px-3 py-2.5">
                                    <dt class="text-xs font-semibold text-zinc-500">{{ detail[0] }}</dt>
                                    <dd class="mt-1 text-base font-bold text-zinc-950">{{ detail[1] }}/100</dd>
                                </div>
                            </dl>
                            <details v-if="card.key === 'store_health' && card.data.methodology" class="mt-3 rounded-xl border border-zinc-200 bg-white px-3 py-2 text-left">
                                <summary class="cursor-pointer text-xs font-semibold text-teal-800">How this score is calculated</summary>
                                <p class="mt-2 text-xs leading-5 text-zinc-600">{{ card.data.methodology }}</p>
                                <p class="mt-2 text-xs text-zinc-500">
                                    Current data: {{ card.data.counts?.products ?? 0 }} products,
                                    {{ card.data.counts?.collections ?? 0 }} collections, and
                                    {{ card.data.counts?.scored_blogs ?? 0 }} scored blogs.
                                </p>
                            </details>
                        </div>
                        <div v-else class="flex flex-1 flex-col items-center justify-center p-7 text-center">
                            <div class="grid size-20 place-items-center rounded-full border-8 border-zinc-100 text-zinc-400">
                                <component :is="card.icon" class="size-7" aria-hidden="true" />
                            </div>
                            <h4 class="mt-5 font-bold text-zinc-950">No score yet</h4>
                            <p class="mt-2 max-w-xs text-sm leading-6 text-zinc-600">Run the relevant analysis to create a measured score for this store.</p>
                        </div>

                        <div class="border-t border-zinc-100 p-4">
                            <Link :href="card.href" class="inline-flex items-center gap-2 text-sm font-bold text-teal-800 hover:text-teal-950">
                                {{ card.data.available ? card.cta : 'Run analysis' }}
                                <ArrowRight class="size-4" aria-hidden="true" />
                            </Link>
                        </div>
                    </article>
                </div>
            </section>

            <section class="panel overflow-hidden" aria-labelledby="tools-heading">
                <div class="panel-header">
                    <div>
                        <h2 id="tools-heading" class="text-base font-bold text-zinc-950">What would you like to do?</h2>
                        <p class="mt-1 text-sm text-zinc-600">Each tool explains the result before making changes.</p>
                    </div>
                    <Link href="/billing" class="btn btn-secondary">Plan: {{ props.billing.plan_key }}</Link>
                </div>

                <div class="grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-4">
                    <Link
                        v-for="tool in tools"
                        :key="tool.label"
                        :href="toolHref(tool)"
                        class="group rounded-lg border p-4 transition focus-visible:ring-2 focus-visible:ring-teal-700"
                        :class="tool.available ? 'border-zinc-200 hover:border-teal-400 hover:bg-teal-50' : 'border-amber-300 bg-amber-50 hover:bg-amber-100'"
                        :aria-label="tool.available ? tool.label : `${tool.label}. Upgrade your plan to access this feature.`"
                    >
                        <div class="flex items-start justify-between gap-3">
                            <div class="grid size-10 place-items-center rounded-lg bg-white text-teal-800 shadow-sm" aria-hidden="true">
                                <component :is="tool.icon" class="size-5" />
                            </div>
                            <LockKeyhole v-if="!tool.available" class="size-4 text-amber-800" aria-hidden="true" />
                        </div>
                        <h3 class="mt-4 font-bold text-zinc-950">{{ tool.label }}</h3>
                        <p class="mt-1 text-sm leading-6 text-zinc-700">{{ tool.help }}</p>
                        <span class="mt-4 inline-flex items-center gap-2 text-sm font-semibold text-teal-800">
                            {{ tool.available ? 'Open' : 'Upgrade to access' }}
                            <ArrowRight class="size-4" aria-hidden="true" />
                        </span>
                    </Link>
                </div>
            </section>

            <section class="panel overflow-hidden" aria-labelledby="recent-heading">
                <div class="panel-header">
                    <div>
                        <h2 id="recent-heading" class="text-base font-bold text-zinc-950">Recent blogs</h2>
                        <p class="mt-1 text-sm text-zinc-600">Your latest drafts and published posts.</p>
                    </div>
                    <Link :href="planAccess.blogs ? '/blogs' : '/billing'" class="btn btn-secondary">
                        {{ planAccess.blogs ? 'View all' : 'Upgrade to access' }}
                    </Link>
                </div>

                <div v-if="props.blogs.length" class="divide-y divide-zinc-200">
                    <article v-for="blog in props.blogs.slice(0, 5)" :key="blog.id" class="flex flex-col gap-3 p-4 sm:flex-row sm:items-center">
                        <div class="flex shrink-0 items-center gap-3">
                            <ScoreRing v-if="blog.seo_score !== null && blog.seo_score !== undefined" :score="blog.seo_score" :size="54" :stroke-width="7" label="Blog SEO score" />
                            <div v-else class="grid size-[54px] place-items-center rounded-full border-4 border-dashed border-zinc-200 text-[10px] font-bold text-zinc-400">N/A</div>
                        </div>
                        <div class="min-w-0 flex-1">
                            <Link v-if="planAccess.blogs" :href="`/blogs/${blog.id}/edit`" class="font-semibold text-zinc-950 underline-offset-4 hover:text-teal-800 hover:underline">
                                {{ blog.title }}
                            </Link>
                            <span v-else class="font-semibold text-zinc-950">{{ blog.title }}</span>
                            <p class="mt-1 text-sm text-zinc-600">{{ blog.primary_keyword ?? 'No target keyword' }}</p>
                        </div>
                        <div class="flex shrink-0 items-center gap-3">
                            <span v-if="blog.seo_score !== null && blog.seo_score !== undefined" class="text-xs font-semibold text-zinc-500">SEO {{ blog.seo_score }}/100</span>
                            <span class="badge" :class="`badge-${blog.status}`">{{ blog.status.replace('_', ' ') }}</span>
                        </div>
                    </article>
                </div>
                <div v-else class="p-6 text-center text-sm text-zinc-600">No blogs yet.</div>
            </section>
        </div>
    </AppLayout>
</template>
