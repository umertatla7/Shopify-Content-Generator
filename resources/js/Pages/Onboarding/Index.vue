<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { ArrowRight, CheckCircle2, RefreshCw, ShoppingBag } from 'lucide-vue-next';

const props = defineProps({
    primaryStore: Object,
    checklist: Object,
});

const connecting = ref(false);
const syncReady = computed(() => Boolean(props.checklist?.catalog_synced));

const connectStore = () => {
    if (!props.primaryStore?.id || connecting.value) return;

    connecting.value = true;
    router.post(`/stores/${props.primaryStore.id}/sync`, {}, {
        preserveScroll: true,
        onFinish: () => { connecting.value = false; },
    });
};
</script>

<template>
    <Head title="Connect your store" />
    <AppLayout>
        <template #title>Connect your store</template>

        <div class="mx-auto flex min-h-[calc(100vh-9rem)] max-w-2xl items-center justify-center py-6">
            <section class="panel w-full p-6 text-center sm:p-10" aria-labelledby="connect-store-title">
                <div class="mx-auto grid size-14 place-items-center rounded-full bg-teal-50 text-teal-800" aria-hidden="true">
                    <ShoppingBag class="size-7" />
                </div>

                <template v-if="!syncReady">
                    <h2 id="connect-store-title" class="mt-5 text-2xl font-bold text-zinc-950">Connect your Shopify store</h2>
                    <p class="mx-auto mt-3 max-w-md text-base leading-7 text-zinc-700">
                        Import your store information so GrowShopHigh can give you accurate recommendations.
                    </p>

                    <button
                        type="button"
                        class="btn btn-primary mt-7 min-w-48"
                        :disabled="!props.primaryStore?.id || connecting"
                        :aria-busy="connecting"
                        @click="connectStore"
                    >
                        <RefreshCw class="size-4" :class="connecting ? 'animate-spin' : ''" aria-hidden="true" />
                        {{ connecting ? 'Connecting…' : 'Connect store' }}
                    </button>

                    <p class="mt-4 text-sm text-zinc-600">
                        This can take a few minutes. You can safely keep this page open.
                    </p>
                </template>

                <template v-else>
                    <CheckCircle2 class="mx-auto mt-5 size-8 text-emerald-700" aria-hidden="true" />
                    <h2 id="connect-store-title" class="mt-3 text-2xl font-bold text-zinc-950">Your store is connected</h2>
                    <p class="mx-auto mt-3 max-w-md text-base leading-7 text-zinc-700">
                        Your Shopify data is ready. You can now review your store and choose what to improve.
                    </p>
                    <Link href="/dashboard" class="btn btn-primary mt-7 min-w-48">
                        Go to dashboard
                        <ArrowRight class="size-4" aria-hidden="true" />
                    </Link>
                </template>

                <div class="mt-8 border-t border-zinc-200 pt-5 text-sm text-zinc-600">
                    <span class="font-semibold text-zinc-900">{{ props.primaryStore?.name ?? 'Shopify store' }}</span>
                    <span v-if="props.primaryStore?.shop_domain" class="block break-all">{{ props.primaryStore.shop_domain }}</span>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
