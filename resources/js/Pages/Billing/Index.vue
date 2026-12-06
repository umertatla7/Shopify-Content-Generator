<script setup>
import { computed } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { BadgeCheck, Check, CreditCard, ExternalLink, RefreshCw, ShieldCheck } from 'lucide-vue-next';

const props = defineProps({
    plans: Array,
    currentPlanKey: String,
    currentSubscription: Object,
    adminPlanOverride: Boolean,
    primaryStore: Object,
    reviewAssets: Object,
});

const visiblePlans = computed(() => props.plans.filter((plan) => Number(plan.monthly_price) > 0));
const currentPlan = computed(() => props.plans.find((plan) => plan.key === props.currentPlanKey) ?? props.plans[0] ?? null);
const subscriptionStatus = computed(() => props.currentSubscription?.status ?? 'free');
const pendingConfirmationUrl = computed(() => subscriptionStatus.value === 'pending' ? props.currentSubscription?.confirmation_url : null);
const canCancel = computed(() => ['active', 'trialing', 'pending'].includes(subscriptionStatus.value) && Number(props.currentSubscription?.amount ?? 0) > 0);

const price = (plan) => `$${Number(plan.monthly_price).toFixed(2)}`;
const limit = (value) => value === null || value === undefined ? 'Unlimited' : Number(value).toLocaleString();
const trialText = (plan) => Number(plan?.trial_days ?? 0) > 0
    ? `${Number(plan.trial_days)}-day free trial, then ${price(plan)}/month`
    : `${price(plan)}/month`;

const planBenefits = (plan) => [
    `${limit(plan.product_description_limit)} product descriptions/month`,
    `${limit(plan.monthly_blog_limit)} blogs/month`,
    `${limit(plan.monthly_seo_report_limit)} store audits/month`,
    `${limit(plan.monthly_ai_visibility_report_limit)} AI visibility reports/month`,
];

const statusText = computed(() => {
    if (props.adminPlanOverride) return 'Assigned by GrowShopHigh admin';
    if (subscriptionStatus.value === 'pending') return 'Waiting for approval in Shopify';
    if (subscriptionStatus.value === 'trialing') return 'Free trial active';
    if (subscriptionStatus.value === 'active') return 'Active';
    return 'Free plan';
});

const subscribe = (plan) => router.post(`/billing/plans/${plan.id}/subscribe`, {}, { preserveScroll: true });
const syncBilling = () => router.post('/billing/sync', {}, { preserveScroll: true });
const resumeApproval = () => {
    if (pendingConfirmationUrl.value) window.location.href = pendingConfirmationUrl.value;
};
const cancelSubscription = () => {
    if (window.confirm('Cancel this subscription and return to the Free plan?')) {
        router.post('/billing/cancel', {}, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="Plans and billing" />
    <AppLayout>
        <template #title>Plans and billing</template>

        <div class="mx-auto max-w-6xl space-y-5">
            <section class="panel p-5 sm:p-6" aria-labelledby="billing-heading">
                <div class="flex flex-col gap-5 sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex items-start gap-3">
                        <div class="grid size-11 shrink-0 place-items-center rounded-lg bg-teal-50 text-teal-800" aria-hidden="true">
                            <CreditCard class="size-5" />
                        </div>
                        <div>
                            <h2 id="billing-heading" class="text-xl font-bold text-zinc-950">Choose the plan that fits your store</h2>
                            <p class="mt-1 text-sm text-zinc-700">All charges are approved and managed securely through Shopify.</p>
                        </div>
                    </div>
                    <div class="rounded-lg border border-zinc-200 bg-zinc-50 px-4 py-3 sm:text-right">
                        <p class="text-xs font-semibold uppercase tracking-wide text-zinc-600">Current plan</p>
                        <p class="mt-1 font-bold text-zinc-950">{{ currentPlan?.name ?? 'Free' }}</p>
                        <p class="text-sm text-zinc-700">{{ statusText }}</p>
                    </div>
                </div>

                <div v-if="pendingConfirmationUrl" role="status" class="mt-5 flex flex-col gap-3 rounded-lg border border-amber-300 bg-amber-50 p-4 sm:flex-row sm:items-center sm:justify-between">
                    <p class="text-sm font-medium text-amber-950">Finish approving your plan in Shopify.</p>
                    <button type="button" class="btn btn-primary" @click="resumeApproval">
                        Finish approval
                        <ExternalLink class="size-4" aria-hidden="true" />
                    </button>
                </div>
            </section>

            <section aria-labelledby="plans-heading">
                <div class="mb-3">
                    <h2 id="plans-heading" class="text-lg font-bold text-zinc-950">Available plans</h2>
                    <p class="mt-1 text-sm text-zinc-700">You will see the full charge before approving it in Shopify.</p>
                </div>

                <div class="grid gap-4 lg:grid-cols-3">
                    <article
                        v-for="plan in visiblePlans"
                        :key="plan.id"
                        class="panel flex flex-col p-5"
                        :class="plan.key === props.currentPlanKey ? 'border-teal-600 ring-1 ring-teal-600' : ''"
                    >
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <h3 class="text-lg font-bold text-zinc-950">{{ plan.name }}</h3>
                                <p class="mt-2"><span class="text-3xl font-bold text-zinc-950">{{ price(plan) }}</span><span class="text-sm text-zinc-600"> / month</span></p>
                            </div>
                            <span v-if="plan.key === props.currentPlanKey" class="badge bg-teal-100 text-teal-900">
                                <BadgeCheck class="mr-1 size-4" aria-hidden="true" /> Current
                            </span>
                        </div>

                        <p class="mt-3 text-sm font-medium text-zinc-800">{{ trialText(plan) }}</p>

                        <ul class="mt-5 flex-1 space-y-3 text-sm text-zinc-700">
                            <li v-for="benefit in planBenefits(plan)" :key="benefit" class="flex items-start gap-2">
                                <Check class="mt-0.5 size-4 shrink-0 text-teal-800" aria-hidden="true" />
                                <span>{{ benefit }}</span>
                            </li>
                        </ul>

                        <button
                            type="button"
                            class="btn mt-6 w-full"
                            :class="plan.key === props.currentPlanKey ? 'btn-secondary' : 'btn-primary'"
                            :disabled="plan.key === props.currentPlanKey"
                            @click="subscribe(plan)"
                        >
                            {{ plan.key === props.currentPlanKey ? 'Current plan' : 'Choose plan in Shopify' }}
                        </button>
                    </article>
                </div>
            </section>

            <section class="panel p-5" aria-labelledby="manage-heading">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <div class="flex items-center gap-2">
                            <ShieldCheck class="size-5 text-teal-800" aria-hidden="true" />
                            <h2 id="manage-heading" class="font-bold text-zinc-950">Manage your subscription</h2>
                        </div>
                        <p class="mt-2 text-sm text-zinc-700">Refresh your billing status or cancel at any time.</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" class="btn btn-secondary" @click="syncBilling">
                            <RefreshCw class="size-4" aria-hidden="true" /> Refresh status
                        </button>
                        <button v-if="canCancel" type="button" class="btn btn-secondary" @click="cancelSubscription">Cancel subscription</button>
                    </div>
                </div>
            </section>

            <p class="text-center text-sm text-zinc-600">
                Need help? <Link href="/help" class="font-semibold text-teal-800 underline underline-offset-4">Contact support</Link>.
                <a v-if="props.reviewAssets?.terms_of_service_url" :href="props.reviewAssets.terms_of_service_url" target="_blank" rel="noreferrer" class="ml-2 font-semibold text-teal-800 underline underline-offset-4">Terms</a>
                <a v-if="props.reviewAssets?.privacy_policy_url" :href="props.reviewAssets.privacy_policy_url" target="_blank" rel="noreferrer" class="ml-2 font-semibold text-teal-800 underline underline-offset-4">Privacy</a>
            </p>
        </div>
    </AppLayout>
</template>
