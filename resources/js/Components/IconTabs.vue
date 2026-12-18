<script setup>
/**
 * Choix entre quelques modes, en cartes avec icône (v-model).
 * tabs : Array<{ value, label, icon, description? }> ; icon : une clé de ICONS ci-dessous.
 */
const model = defineModel({ type: String, required: true });

defineProps({
    label: { type: String, required: true },
    tabs: { type: Array, required: true },
});

/* Tracés d'icônes (24×24, trait). */
const ICONS = {
    shieldCheck: 'M9 12.75 11.25 15 15 9.75m-3-7.04A11.96 11.96 0 0 1 3.6 6 12 12 0 0 0 3 9.75c0 5.6 3.82 10.3 9 11.62 5.18-1.33 9-6.03 9-11.62 0-1.31-.21-2.57-.6-3.75h-.15c-3.2 0-6.1-1.25-8.25-3.29Z',
    sliders: 'M10.5 6h9.75M10.5 6a1.5 1.5 0 1 1-3 0m3 0a1.5 1.5 0 1 0-3 0M3.75 6H7.5m3 12h9.75m-9.75 0a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m-3.75 0H7.5m9-6h3.75m-3.75 0a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m-9.75 0h9.75',
    search: 'm21 21-5.2-5.2m0 0A7.5 7.5 0 1 0 5.2 5.2a7.5 7.5 0 0 0 10.6 10.6Z',
    pencil: 'm16.86 4.49 1.69-1.69a1.88 1.88 0 1 1 2.65 2.65L10.58 16.07a4.5 4.5 0 0 1-1.9 1.13L6 18l.8-2.68a4.5 4.5 0 0 1 1.13-1.9l8.93-8.93Zm0 0L19.5 7.13',
};

/* Flèches gauche/droite entre les onglets, comme un groupe d'onglets natif. */
function move(event, tabs, index) {
    const step = event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0;
    if (!step) return;
    event.preventDefault();
    const next = (index + step + tabs.length) % tabs.length;
    model.value = tabs[next].value;
    event.currentTarget.parentElement.children[next]?.focus();
}
</script>

<template>
    <div class="grid gap-2 rounded-xl bg-slate-100 p-1.5" :style="{ gridTemplateColumns: `repeat(${tabs.length}, minmax(0, 1fr))` }" role="tablist" :aria-label="label">
        <button
            v-for="(tab, index) in tabs"
            :key="tab.value"
            type="button"
            role="tab"
            :aria-selected="model === tab.value"
            :tabindex="model === tab.value ? 0 : -1"
            class="flex min-w-0 items-center gap-3 rounded-lg px-3 py-2.5 text-left transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-900"
            :class="model === tab.value ? 'bg-white shadow-sm ring-1 ring-slate-900/5' : 'text-slate-600 hover:bg-white/60 hover:text-slate-900'"
            @click="model = tab.value"
            @keydown="move($event, tabs, index)"
        >
            <span
                v-if="ICONS[tab.icon]"
                class="grid size-9 shrink-0 place-items-center rounded-lg transition-colors"
                :class="model === tab.value ? 'bg-slate-900 text-white' : 'bg-white text-slate-500 ring-1 ring-slate-200'"
            >
                <svg class="size-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS[tab.icon]" />
                </svg>
            </span>
            <span class="min-w-0">
                <span class="block truncate text-sm font-semibold" :class="model === tab.value ? 'text-slate-900' : ''">{{ tab.label }}</span>
                <span v-if="tab.description" class="hidden truncate text-xs text-slate-500 sm:block">{{ tab.description }}</span>
            </span>
        </button>
    </div>
</template>
