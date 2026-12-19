<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';

/**
 * breadcrumbs: Array<{ label: string, href?: string }>
 * title: string (optional, defaults to last breadcrumb label)
 */
const props = defineProps({
    breadcrumbs: {
        type: Array,
        default: () => [],
    },
    title: {
        type: String,
        default: '',
    },
    /** Fil d'Ariane seul : le titre est porté par l'en-tête de la fiche (DetailHero). */
    crumbsOnly: {
        type: Boolean,
        default: false,
    },
});

const displayTitle = computed(() => {
    if (props.title) return props.title;
    const last = props.breadcrumbs[props.breadcrumbs.length - 1];
    return last?.label ?? '';
});
</script>

<template>
    <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-4">
        <div class="min-w-0">
            <nav
                v-if="breadcrumbs.length > 1"
                class="flex items-center gap-1.5 text-[13px] text-slate-500"
                :class="crumbsOnly ? '' : 'mb-2'"
                aria-label="Fil d'Ariane"
            >
                <template v-for="(crumb, i) in breadcrumbs" :key="i">
                    <span v-if="i > 0" class="text-slate-300 select-none" aria-hidden="true">/</span>
                    <Link
                        v-if="crumb.href"
                        :href="crumb.href"
                        class="hover:text-slate-900 transition-colors truncate max-w-[160px] sm:max-w-none"
                    >
                        {{ crumb.label }}
                    </Link>
                    <span v-else class="text-slate-700 truncate" aria-current="page">{{ crumb.label }}</span>
                </template>
            </nav>
            <h1 v-if="!crumbsOnly" class="text-2xl sm:text-[28px] leading-tight font-semibold text-slate-900 tracking-[-0.03em] truncate">
                {{ displayTitle }}
            </h1>
            <p v-if="$slots.subtitle" class="mt-1.5 text-[15px] text-slate-600">
                <slot name="subtitle" />
            </p>
        </div>
        <div v-if="$slots.actions" class="w-full sm:w-auto flex flex-wrap items-center gap-2 shrink-0">
            <slot name="actions" />
        </div>
    </div>
</template>
