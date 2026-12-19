<script setup>
import Icon from '@/Components/Icon.vue';

/** Carte de fiche détail : en-tête avec icône, titre, description et actions, puis le contenu. */
defineProps({
    title: { type: String, required: true },
    description: { type: String, default: '' },
    icon: { type: String, default: '' },
    /** Contenu sans marge intérieure (listes, tableaux bord à bord). */
    flush: { type: Boolean, default: false },
});
</script>

<template>
    <section class="rounded-2xl bg-white shadow-[0_0_0_1px_var(--color-slate-200),0_1px_2px_rgba(0,0,0,0.03)]">
        <header class="flex items-center gap-3 px-5 sm:px-6 pt-5 pb-4">
            <span
                v-if="icon"
                class="w-8 h-8 shrink-0 rounded-[9px] grid place-items-center bg-slate-50 text-slate-600 shadow-[inset_0_0_0_1px_var(--color-slate-200)]"
            >
                <Icon :name="icon" :size="16" />
            </span>
            <div class="min-w-0 flex-1">
                <h2 class="text-[15px] font-semibold text-slate-900 tracking-[-0.01em]">{{ title }}</h2>
                <p v-if="description || $slots.description" class="text-[13px] text-slate-500 truncate">
                    <slot name="description">{{ description }}</slot>
                </p>
            </div>
            <div v-if="$slots.actions" class="flex items-center gap-2 shrink-0">
                <slot name="actions" />
            </div>
        </header>
        <div :class="flush ? 'border-t border-slate-100' : 'px-5 sm:px-6 pb-5 sm:pb-6'">
            <slot />
        </div>
    </section>
</template>
