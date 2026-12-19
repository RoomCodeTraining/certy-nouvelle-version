<script setup>
import { Link } from '@inertiajs/vue3';

/**
 * Barre de recherche et filtres pour datatable (GET, préserve l’URL pour pagination).
 * action: URL du formulaire (ex: /clients)
 * resetHref: URL pour "Réinitialiser" (ex: /clients sans query)
 */
const props = defineProps({
    action: {
        type: String,
        required: true,
    },
    resetHref: {
        type: String,
        default: null,
    },
    hasActiveFilters: {
        type: Boolean,
        default: false,
    },
});

const resetUrl = props.resetHref ?? props.action;
</script>

<template>
    <form
        :action="action"
        method="get"
        class="table-filters flex flex-col sm:flex-row sm:flex-wrap sm:items-center gap-2.5 mb-4"
    >
        <slot />
        <div class="flex flex-wrap items-center gap-2">
            <button
                type="submit"
                class="inline-flex items-center justify-center h-9 px-3.5 rounded-[10px] bg-white text-[13px] font-medium text-slate-900 shadow-[0_0_0_1px_var(--color-slate-200),0_1px_2px_rgba(0,0,0,0.04)] hover:bg-slate-50 transition-colors"
            >
                Filtrer
            </button>
            <Link
                v-if="hasActiveFilters"
                :href="resetUrl"
                class="inline-flex items-center h-9 px-2.5 rounded-[10px] text-[13px] text-slate-500 hover:text-slate-900 transition-colors"
            >
                Réinitialiser
            </Link>
        </div>
    </form>
</template>
