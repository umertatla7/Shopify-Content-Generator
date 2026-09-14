<script setup>
import { CircleHelp } from 'lucide-vue-next';

defineProps({
    text: {
        type: String,
        required: true,
    },
});
</script>

<template>
    <span class="inline-flex align-middle text-zinc-600" role="img" tabindex="0" :aria-label="text" :title="text">
        <CircleHelp class="size-4" aria-hidden="true" />
    </span>
</template>
