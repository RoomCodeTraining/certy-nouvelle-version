<script setup>
/**
 * En-tête d'une fiche détail : vignette, surtitre (badges), titre, sous-titre, actions,
 * puis une bande de faits clés (slot facts, une cellule par enfant direct).
 */
defineProps({
    title: { type: String, required: true },
    /** Colonnes de la bande de faits sur grand écran. */
    factColumns: { type: Number, default: 4 },
});
</script>

<template>
    <section
        class="relative overflow-hidden rounded-2xl bg-white shadow-[0_0_0_1px_var(--color-slate-200),0_1px_3px_rgba(0,0,0,0.04)]"
    >
        <div
            class="pointer-events-none absolute inset-x-0 top-0 h-40"
            style="
                background:
                    radial-gradient(60% 120% at 0% 0%, rgb(var(--color-brand-primary) / 0.09), transparent 70%),
                    radial-gradient(40% 90% at 100% 0%, rgb(var(--color-brand-primary) / 0.05), transparent 70%);
            "
            aria-hidden="true"
        />
        <div class="relative px-5 sm:px-7 pt-6 sm:pt-7">
            <div class="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-5">
                <div class="flex flex-col sm:flex-row sm:items-start gap-4 min-w-0">
                    <div v-if="$slots.media" class="shrink-0">
                        <slot name="media" />
                    </div>
                    <div class="min-w-0">
                        <div v-if="$slots.eyebrow" class="flex flex-wrap items-center gap-x-2.5 gap-y-1.5 mb-2">
                            <slot name="eyebrow" />
                        </div>
                        <h1 class="text-[22px] sm:text-[28px] leading-tight font-semibold text-slate-900 tracking-[-0.03em] break-words">
                            {{ title }}
                        </h1>
                        <p v-if="$slots.subtitle" class="mt-1.5 text-sm sm:text-[15px] text-slate-600 flex flex-wrap items-center gap-x-2 gap-y-1">
                            <slot name="subtitle" />
                        </p>
                    </div>
                </div>
                <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2 lg:justify-end shrink-0">
                    <slot name="actions" />
                </div>
            </div>
        </div>
        <dl
            v-if="$slots.facts"
            class="relative mt-6 grid grid-cols-1 gap-px border-t border-slate-100 bg-slate-100 [&>*]:bg-[#fbfbfa] [&>*]:px-5 sm:[&>*]:px-7 [&>*]:py-4 [&>*]:min-w-0"
            :class="factColumns === 3 ? 'sm:grid-cols-3' : 'sm:grid-cols-2 lg:grid-cols-4'"
        >
            <slot name="facts" />
        </dl>
    </section>
</template>
