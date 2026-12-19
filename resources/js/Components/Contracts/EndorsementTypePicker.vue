<script setup>
import { Link } from '@inertiajs/vue3';
import Icon from '@/Components/Icon.vue';
import EndorsementIllustration from '@/Components/Contracts/EndorsementIllustration.vue';
import { endorsementDisplay } from '@/utils/endorsements';
import { route } from '@/route';

/**
 * Choix d'un type d'avenant en cartes illustrées.
 * Avec v-model : boutons radio (formulaire d'avenant). Avec contractId seul : liens vers le formulaire, type présélectionné.
 */
const props = defineProps({
    types: { type: Array, required: true },
    modelValue: { type: String, default: null },
    contractId: { type: [Number, String], default: null },
    name: { type: String, default: 'type' },
    /** Colonnes sur grand écran : 3 dans une colonne de fiche, 4 en pleine largeur. */
    columns: { type: Number, default: 4 },
});
const emit = defineEmits(['update:modelValue']);

const tint = (type) => ({ backgroundColor: `${endorsementDisplay(type).accent}12` });
const cardBase =
    'group relative flex flex-col rounded-xl bg-white p-2 text-left transition-[box-shadow,transform] duration-150 hover:-translate-y-px';
const idle = 'shadow-[0_0_0_1px_var(--color-slate-200)] hover:shadow-[0_0_0_1px_var(--color-slate-300),0_4px_12px_rgba(0,0,0,0.06)]';
const active = 'shadow-[0_0_0_2px_var(--color-slate-900),0_4px_12px_rgba(0,0,0,0.08)]';
</script>

<template>
    <div
        class="grid grid-cols-2 sm:grid-cols-3 gap-3"
        :class="columns === 4 ? 'lg:grid-cols-4' : ''"
        :role="contractId == null ? 'radiogroup' : undefined"
        :aria-label="contractId == null ? 'Type d’avenant' : undefined"
    >
        <template v-for="item in types" :key="item.value">
            <!-- Raccourci : lien vers le formulaire -->
            <Link
                v-if="contractId != null"
                :href="`${route('contracts.endorse', contractId)}?type=${item.value}`"
                :class="[cardBase, idle, 'focus-visible:outline-none focus-visible:shadow-[0_0_0_2px_var(--color-slate-900)]']"
            >
                <span class="block h-[68px] rounded-lg px-4 py-1.5" :style="tint(item.value)">
                    <EndorsementIllustration :type="item.value" />
                </span>
                <span class="flex items-start justify-between gap-2 px-1.5 pt-2.5 pb-1">
                    <span class="min-w-0">
                        <span class="block text-sm font-medium text-slate-900 leading-snug">{{ item.label }}</span>
                        <span class="block mt-0.5 text-xs text-slate-500 leading-snug">{{ endorsementDisplay(item.value).description }}</span>
                    </span>
                    <Icon name="arrowRight" :size="14" class="mt-0.5 text-slate-300 group-hover:text-slate-900 transition-colors" />
                </span>
            </Link>

            <!-- Formulaire : bouton radio -->
            <label
                v-else
                :class="[
                    cardBase,
                    modelValue === item.value ? active : idle,
                    'cursor-pointer has-[:focus-visible]:shadow-[0_0_0_2px_var(--color-slate-900)]',
                ]"
            >
                <input
                    type="radio"
                    class="sr-only"
                    :name="name"
                    :value="item.value"
                    :checked="modelValue === item.value"
                    @change="emit('update:modelValue', item.value)"
                />
                <span class="block h-[68px] rounded-lg px-4 py-1.5" :style="tint(item.value)">
                    <EndorsementIllustration :type="item.value" />
                </span>
                <span class="block px-1.5 pt-2.5 pb-1 pr-6">
                    <span class="block text-sm font-medium text-slate-900 leading-snug">{{ item.label }}</span>
                    <span class="block mt-0.5 text-xs text-slate-500 leading-snug">{{ endorsementDisplay(item.value).description }}</span>
                </span>
                <span
                    class="absolute right-3.5 bottom-3.5 w-4 h-4 rounded-full grid place-items-center transition-colors"
                    :class="modelValue === item.value ? 'bg-slate-900 text-white' : 'shadow-[inset_0_0_0_1.5px_var(--color-slate-300)]'"
                    aria-hidden="true"
                >
                    <Icon v-if="modelValue === item.value" name="check" :size="10" :stroke="3" />
                </span>
            </label>
        </template>
    </div>
</template>
