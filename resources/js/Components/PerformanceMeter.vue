<script setup>
import { computed } from 'vue';

const props = defineProps({
    score: { type: [Number, String], default: 0 },
    trend: { type: [Number, String], default: null },
    title: { type: String, default: 'Performance' },
});

const value = computed(() => Math.max(0, Math.min(100, Number(props.score) || 0)));
const radius = 74;
const circumference = 2 * Math.PI * radius;
const arcLength = circumference * 0.75;
const progressLength = computed(() => arcLength * value.value / 100);
const color = computed(() => value.value >= 80 ? '#00c875' : value.value >= 60 ? '#f59e0b' : '#ef4444');
const verdict = computed(() => value.value >= 85 ? 'WOW' : value.value >= 70 ? 'GOOD' : value.value >= 50 ? 'IMPROVE' : 'NEEDS WORK');
const trendValue = computed(() => Number(props.trend));
const hasTrend = computed(() => props.trend !== null && props.trend !== '' && Number.isFinite(trendValue.value));
</script>

<template>
    <div class="text-center">
        <h3 v-if="title" class="font-black text-zinc-950">{{ title }}</h3>
        <div class="relative mx-auto mt-3 size-[190px]">
            <svg class="size-full" viewBox="0 0 190 190" aria-hidden="true">
                <circle cx="95" cy="95" :r="radius" fill="none" stroke="#dce6f4" stroke-width="18" stroke-linecap="round" :stroke-dasharray="`${arcLength} ${circumference}`" transform="rotate(135 95 95)" />
                <circle cx="95" cy="95" :r="radius" fill="none" :stroke="color" stroke-width="18" stroke-linecap="round" :stroke-dasharray="`${progressLength} ${circumference}`" transform="rotate(135 95 95)" />
            </svg>
            <div class="absolute inset-0 flex flex-col items-center justify-center pt-3">
                <span v-if="hasTrend" class="text-xs font-black" :class="trendValue >= 0 ? 'text-emerald-700' : 'text-rose-600'">{{ trendValue >= 0 ? '▲' : '▼' }} {{ Math.abs(trendValue) }}</span>
                <strong class="text-5xl font-medium leading-none text-zinc-950">{{ Math.round(value) }}</strong>
                <span class="mt-2 text-xs font-bold uppercase tracking-wide text-slate-400">Out of 100</span>
                <span class="mt-4 text-sm font-black" :style="{ color }">{{ verdict }}</span>
            </div>
        </div>
    </div>
</template>
