<script setup>
import { Link } from '@inertiajs/vue3';
import Icon from '@/Components/Icon.vue';
import { useNavigation } from '@/Composables/useNavigation';

const emit = defineEmits(['navigate']);
const { mainItems, groups, open, isItemActive } = useNavigation();

const itemClass = (active) =>
    active
        ? 'bg-white text-slate-900 font-medium shadow-[0_1px_2px_rgba(0,0,0,0.06),0_0_0_1px_rgba(0,0,0,0.04)]'
        : 'text-slate-600 hover:bg-black/[0.04] hover:text-slate-900';
</script>

<template>
    <nav class="flex flex-col gap-5" aria-label="Navigation principale">
        <ul class="flex flex-col gap-0.5">
            <li v-for="item in mainItems" :key="item.href">
                <Link
                    :href="item.href"
                    class="flex items-center gap-2.5 h-9 px-2.5 rounded-[10px] text-sm transition-colors"
                    :class="itemClass(isItemActive(item))"
                    :aria-current="isItemActive(item) ? 'page' : undefined"
                    @click="emit('navigate')"
                >
                    <Icon :name="item.icon" :class="isItemActive(item) ? 'text-brand-primary' : 'text-slate-500'" />
                    <span class="truncate">{{ item.label }}</span>
                </Link>
            </li>
        </ul>

        <div v-for="group in groups" :key="group.key">
            <button
                type="button"
                class="group flex items-center w-full h-7 px-2.5 rounded-lg text-xs font-medium text-slate-500 hover:text-slate-800"
                :aria-expanded="open[group.key] ? 'true' : 'false'"
                @click="open[group.key] = !open[group.key]"
            >
                {{ group.label }}
                <Icon
                    name="chevronDown"
                    :size="14"
                    class="ml-auto opacity-0 group-hover:opacity-100 transition"
                    :class="open[group.key] ? '' : '-rotate-90 opacity-100'"
                />
            </button>
            <ul v-show="open[group.key]" class="mt-0.5 flex flex-col gap-0.5">
                <li v-for="item in group.items" :key="item.href">
                    <Link
                        :href="item.href"
                        class="flex items-center gap-2.5 h-9 px-2.5 rounded-[10px] text-sm transition-colors"
                        :class="itemClass(isItemActive(item))"
                        :aria-current="isItemActive(item) ? 'page' : undefined"
                        @click="emit('navigate')"
                    >
                        <Icon :name="item.icon" :class="isItemActive(item) ? 'text-brand-primary' : 'text-slate-500'" />
                        <span class="truncate">{{ item.label }}</span>
                    </Link>
                </li>
            </ul>
        </div>
    </nav>
</template>
