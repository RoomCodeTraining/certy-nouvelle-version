<script setup>
defineProps({
    label: { type: String, required: true },
    error: { type: String, default: '' },
    hint: { type: String, default: '' },
    required: Boolean,
});
</script>

<template>
    <label class="block">
        <span class="block text-sm font-medium text-slate-700 mb-1">
            {{ label }}<span v-if="required" class="text-red-500"> *</span>
        </span>
        <slot />
        <span v-if="error" class="block mt-1 text-sm text-red-600">{{ error }}</span>
        <span v-else-if="hint" class="block mt-1 text-xs text-slate-500">{{ hint }}</span>
    </label>
</template>
