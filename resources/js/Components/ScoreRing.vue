<script setup>
import { computed } from 'vue';

const props = defineProps({
    score: { type: [Number, String], default: 0 },
    size: { type: [Number, String], default: 58 },
    strokeWidth: { type: [Number, String], default: 7 },
    label: { type: String, default: 'score' },
});

const value = computed(() => Math.max(0, Math.min(100, Number(props.score) || 0)));
const dimension = computed(() => Number(props.size) || 58);
const stroke = computed(() => Number(props.strokeWidth) || 7);
const color = computed(() => value.value >= 80 ? '#059669' : value.value >= 40 ? '#f59e0b' : '#e11d48');
</script>

<template>
    <div
        class="relative inline-grid shrink-0 place-items-center"
        :style="{ width: `${dimension}px`, height: `${dimension}px` }"
        role="img"
        :aria-label="`${Math.round(value)} out of 100 ${label}`"
    >
        <svg class="absolute inset-0 size-full -rotate-90" viewBox="0 0 100 100" aria-hidden="true">
            <circle cx="50" cy="50" r="43" fill="none" stroke="#e4e4e7" :stroke-width="stroke" />
            <circle
                cx="50"
                cy="50"
                r="43"
                fill="none"
                :stroke="color"
                :stroke-width="stroke"
                stroke-linecap="round"
                pathLength="100"
                :stroke-dasharray="`${value} 100`"
            />
        </svg>
        <strong class="relative text-sm font-black tabular-nums" :style="{ color }">{{ Math.round(value) }}</strong>
    </div>
</template>
