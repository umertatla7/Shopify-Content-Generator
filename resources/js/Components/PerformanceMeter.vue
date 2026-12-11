<script setup>
import { computed } from 'vue';

const props = defineProps({
    score: { type: [Number, String], default: 0 },
    trend: { type: [Number, String], default: null },
    title: { type: String, default: 'Performance' },
    segments: { type: [Number, String], default: 5 },
});

const value = computed(() => Math.max(0, Math.min(100, Number(props.score) || 0)));
const color = computed(() => value.value >= 80 ? '#059669' : value.value >= 40 ? '#f59e0b' : '#e11d48');
const verdict = computed(() => value.value >= 85 ? 'WOW' : value.value >= 70 ? 'GOOD' : value.value >= 50 ? 'IMPROVE' : 'NEEDS WORK');
const trendValue = computed(() => Number(props.trend));
const hasTrend = computed(() => props.trend !== null && props.trend !== '' && Number.isFinite(trendValue.value));
const segmentMarkers = computed(() => {
    const count = Math.max(1, Math.min(10, Number(props.segments) || 5));

    return Array.from({ length: Math.max(0, count - 1) }, (_, index) => {
        const angle = (135 + ((index + 1) * 270 / count)) * Math.PI / 180;
        const inner = 64;
        const outer = 84;

        return {
            x1: 95 + inner * Math.cos(angle),
            y1: 95 + inner * Math.sin(angle),
            x2: 95 + outer * Math.cos(angle),
            y2: 95 + outer * Math.sin(angle),
        };
    });
});
</script>

<template>
    <div class="text-center">
        <h3 v-if="title" class="font-black text-zinc-950">{{ title }}</h3>
        <div class="relative mx-auto mt-3 size-[190px]">
            <svg class="size-full" viewBox="0 0 190 190" aria-hidden="true">
                <path d="M42.7 147.3 A74 74 0 1 1 147.3 147.3" fill="none" stroke="#dce6f4" stroke-width="18" stroke-linecap="round" pathLength="100" />
                <path d="M42.7 147.3 A74 74 0 1 1 147.3 147.3" fill="none" :stroke="color" stroke-width="18" stroke-linecap="round" pathLength="100" :stroke-dasharray="`${value} 100`" />
                <line v-for="(marker, index) in segmentMarkers" :key="index" v-bind="marker" stroke="white" stroke-width="4" stroke-linecap="round" />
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
