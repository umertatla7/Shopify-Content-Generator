<script setup>
import { computed } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { ArrowRight, Bot, Coins, FileText, Lightbulb, LockKeyhole, Search, ShoppingBag } from 'lucide-vue-next';

const props = defineProps({
    stats: Object,
    credits: Object,
    billing: Object,
    stores: Array,
    blogs: Array,
    latestAnalysis: Object,
});

const page = usePage();
const planAccess = computed(() => page.props.auth?.plan_access ?? page.props.auth?.account?.plan_access ?? {});
const primaryStore = computed(() => props.stores?.[0] ?? null);

const tools = computed(() => [
    { label: 'Store', help: 'View and refresh Shopify data.', href: '/stores', icon: ShoppingBag, available: true },
    { label: 'Store Audit', help: 'Find SEO and storefront issues.', href: '/store-audit', icon: Search, available: Boolean(planAccess.value.store_audit) },
    { label: 'AI Visibility', help: 'See how well AI answers cover your store.', href: '/ai-visibility', icon: Bot, available: Boolean(planAccess.value.ai_visibility) },
    { label: 'Blog Ideas', help: 'Create useful topics for your customers.', href: '/topics', icon: Lightbulb, available: Boolean(planAccess.value.topics) },
]);

const toolHref = (tool) => tool.available ? tool.href : '/billing';
</script>

<template>
    <Head title="Dashboard" />
    <AppLayout>
        <template #title>Dashboard</template>

        <div class="mx-auto max-w-6xl space-y-5">
            <section class="panel p-5 sm:p-6" aria-labelledby="dashboard-heading">
                <div class="flex flex-col gap-5 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <p class="text-sm font-semibold text-teal-800">{{ primaryStore?.name ?? 'Your Shopify store' }}</p>
                        <h2 id="dashboard-heading" class="mt-1 text-2xl font-bold text-zinc-950">Your store at a glance</h2>
                        <p class="mt-2 text-sm text-zinc-700">Choose a tool below to review or improve your store.</p>
                    </div>
                    <Link href="/stores" class="btn btn-primary shrink-0">
                        View store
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
                    <article v-for="blog in props.blogs.slice(0, 5)" :key="blog.id" class="flex flex-col gap-2 p-4 sm:flex-row sm:items-center sm:justify-between">
                        <div class="min-w-0">
                            <Link v-if="planAccess.blogs" :href="`/blogs/${blog.id}/edit`" class="font-semibold text-zinc-950 underline-offset-4 hover:text-teal-800 hover:underline">
                                {{ blog.title }}
                            </Link>
                            <span v-else class="font-semibold text-zinc-950">{{ blog.title }}</span>
                            <p class="mt-1 text-sm text-zinc-600">{{ blog.primary_keyword ?? 'No target keyword' }}</p>
                        </div>
                        <span class="badge shrink-0" :class="`badge-${blog.status}`">{{ blog.status.replace('_', ' ') }}</span>
                    </article>
                </div>
                <div v-else class="p-6 text-center text-sm text-zinc-600">No blogs yet.</div>
            </section>
        </div>
    </AppLayout>
</template>
