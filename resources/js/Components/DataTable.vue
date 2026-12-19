<script setup>
import { Link } from '@inertiajs/vue3';

/**
 * data: Array - rows
 * columns: Array<{ key, label, type?, getValue?, href?, class?, cellClass? }>
 * rowKey: string | (row)=>string - default 'id'
 * emptyMessage: string
 * Slots: toolbar-left, toolbar-right, actions { row }, empty, cell-<key> { row } pour remplacer une cellule
 */
const props = defineProps({
    data: {
        type: Array,
        default: () => [],
    },
    columns: {
        type: Array,
        required: true,
    },
    sortKey: { type: String, default: null },
    sortOrder: { type: String, default: 'desc' },
    sortBaseUrl: { type: String, default: '' },
    sortQueryParams: { type: Object, default: () => ({}) },
    rowKey: {
        type: [String, Function],
        default: 'id',
    },
    emptyMessage: {
        type: String,
        default: 'Aucune donnée.',
    },
    /** Fonction optionnelle (row) => string pour des classes CSS sur chaque ligne */
    rowClass: {
        type: [String, Function],
        default: null,
    },
});

function getRowKey(row) {
    if (typeof props.rowKey === 'function') return props.rowKey(row);
    return row[props.rowKey] ?? row.id ?? Math.random();
}

function getCellValue(row, col) {
    if (col.getValue && typeof col.getValue === 'function') return col.getValue(row);
    const val = row[col.key];
    return val != null ? val : '—';
}

function getBadgeClass(row, col) {
    if (col.getBadgeClass && typeof col.getBadgeClass === 'function') return col.getBadgeClass(row);
    return col.badgeClass ?? 'bg-slate-100 text-slate-800';
}

function getImageAlt(row, col) {
    if (col.getAlt && typeof col.getAlt === 'function') return col.getAlt(row);
    return '';
}

function buildSortUrl(col) {
    if (!props.sortBaseUrl || !col.sortKey) return null;
    const nextOrder = (props.sortKey === col.sortKey && props.sortOrder === 'desc') ? 'asc' : 'desc';
    const params = { ...props.sortQueryParams, sort: col.sortKey, order: nextOrder };
    const qs = new URLSearchParams();
    Object.entries(params).forEach(([k, v]) => { if (v != null && v !== '') qs.set(k, String(v)); });
    return `${props.sortBaseUrl}?${qs.toString()}`;
}

function isSorted(col) {
    return props.sortKey && col.sortKey === props.sortKey;
}

function getRowClass(row) {
    if (!props.rowClass) return '';
    if (typeof props.rowClass === 'function') return props.rowClass(row);
    return props.rowClass;
}
</script>

<template>
    <div class="bg-white text-[13px]">
        <div
            v-if="$slots['toolbar-left'] || $slots['toolbar-right']"
            class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 px-4 py-3 border-b border-slate-100"
        >
            <div class="flex items-center gap-3 min-w-0">
                <slot name="toolbar-left" />
            </div>
            <div class="flex items-center gap-2 shrink-0">
                <slot name="toolbar-right" />
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full caption-bottom">
                <thead>
                    <tr class="bg-slate-50/70 border-b border-slate-100">
                        <th
                            v-for="col in columns"
                            :key="col.key"
                            scope="col"
                            class="h-10 px-3 first:pl-5 text-left align-middle text-xs font-medium text-slate-500 whitespace-nowrap"
                            :class="col.class ?? ''"
                            :aria-sort="isSorted(col) ? (sortOrder === 'asc' ? 'ascending' : 'descending') : undefined"
                        >
                            <Link
                                v-if="col.sortKey && sortBaseUrl"
                                :href="buildSortUrl(col)"
                                class="inline-flex items-center gap-1 hover:text-slate-900"
                                :class="isSorted(col) ? 'text-slate-900' : ''"
                                preserve-scroll
                            >
                                {{ col.label }}
                                <span v-if="isSorted(col)" aria-hidden="true">{{ sortOrder === 'asc' ? '↑' : '↓' }}</span>
                            </Link>
                            <span v-else>{{ col.label }}</span>
                        </th>
                        <th v-if="$slots.actions" scope="col" class="h-10 w-[1%] pl-3 pr-4 text-right">
                            <span class="sr-only">Actions</span>
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <tr
                        v-for="row in data"
                        :key="getRowKey(row)"
                        :class="['transition-colors hover:bg-slate-50/70', getRowClass(row)]"
                    >
                        <td
                            v-for="col in columns"
                            :key="col.key"
                            class="px-3 first:pl-5 py-3 align-middle"
                            :class="col.cellClass ?? ''"
                        >
                            <slot v-if="$slots[`cell-${col.key}`]" :name="`cell-${col.key}`" :row="row" />
                            <template v-else-if="col.type === 'link' && col.href && col.href(row)">
                                <Link :href="col.href(row)" class="font-medium text-slate-900 hover:underline underline-offset-4">
                                    {{ getCellValue(row, col) }}
                                </Link>
                            </template>
                            <template v-else-if="col.type === 'badge'">
                                <span
                                    class="inline-flex items-center shrink-0 rounded-md px-2 py-0.5 text-xs font-medium whitespace-nowrap"
                                    :class="getBadgeClass(row, col)"
                                >
                                    {{ getCellValue(row, col) }}
                                </span>
                            </template>
                            <template v-else-if="col.type === 'image'">
                                <img
                                    v-if="getCellValue(row, col)"
                                    :src="getCellValue(row, col)"
                                    :alt="getImageAlt(row, col)"
                                    class="h-8 w-8 rounded-lg object-contain bg-white shadow-[inset_0_0_0_1px_rgba(0,0,0,0.07)]"
                                />
                                <span v-else class="text-slate-400">—</span>
                            </template>
                            <template v-else>
                                <span class="text-slate-700">{{ getCellValue(row, col) }}</span>
                            </template>
                        </td>
                        <td v-if="$slots.actions" class="pl-3 pr-4 py-3 align-middle text-right whitespace-nowrap">
                            <div class="flex items-center justify-end gap-0.5">
                                <slot name="actions" :row="row" />
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="!data.length" class="flex flex-col items-center justify-center px-4 py-12 text-center text-sm text-slate-500">
            <slot name="empty">
                {{ emptyMessage }}
            </slot>
        </div>
    </div>
</template>
