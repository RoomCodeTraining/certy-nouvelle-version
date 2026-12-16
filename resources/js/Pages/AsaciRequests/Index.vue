<script setup>
import { Link } from '@inertiajs/vue3';
import DashboardLayout from '@/Layouts/DashboardLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Paginator from '@/Components/Paginator.vue';
import { route } from '@/route';
import { formatDate } from '@/utils/formatDate';
import { money, primaryButton, requestStatusClass, secondaryButton } from '@/utils/asaci';

defineProps({
    requests: { type: Object, required: true },
    view: { type: String, default: 'open' },
});

const breadcrumbs = [{ label: 'Contrats', href: '/contracts' }, { label: 'Demandes en cours' }];
const tabs = [
    { value: 'open', label: 'En cours', href: '/asaci-requests' },
    { value: 'all', label: 'Toutes', href: '/asaci-requests?view=all' },
];
</script>

<template>
    <DashboardLayout>
        <template #header>
            <PageHeader :breadcrumbs="breadcrumbs" title="Demandes en cours">
                <template #actions>
                    <Link :href="route('contracts.endorse.select')" :class="secondaryButton">Nouvel avenant</Link>
                    <Link :href="route('contracts.create')" :class="primaryButton">Nouvelle affaire</Link>
                </template>
            </PageHeader>
        </template>

        <div class="mb-4 flex gap-2">
            <Link
                v-for="tab in tabs"
                :key="tab.value"
                :href="tab.href"
                class="inline-flex min-h-[40px] items-center rounded-lg px-3 py-2 text-sm font-medium"
                :class="view === tab.value ? 'bg-slate-900 text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50'"
            >
                {{ tab.label }}
            </Link>
        </div>

        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
            <div class="divide-y divide-slate-100">
                <Link
                    v-for="item in requests.data"
                    :key="item.id"
                    :href="route('asaci-requests.show', item.id)"
                    class="flex flex-wrap items-center justify-between gap-3 px-5 py-4 hover:bg-slate-50"
                >
                    <span class="min-w-0">
                        <span class="block text-sm font-medium text-slate-900">
                            {{ item.client }}
                            <span class="ml-2 font-mono text-slate-600">{{ item.registration }}</span>
                        </span>
                        <span class="block text-xs text-slate-500">
                            {{ item.label }} · {{ item.company }} · {{ formatDate(item.created_at) }}<template v-if="item.created_by"> · {{ item.created_by }}</template>
                        </span>
                    </span>
                    <span class="flex items-center gap-4">
                        <span class="text-sm font-medium tabular-nums text-slate-900">{{ money(item.amount) }}</span>
                        <span class="rounded-full px-2.5 py-0.5 text-xs font-medium" :class="requestStatusClass(item.status)">{{ item.status_label }}</span>
                    </span>
                </Link>
                <p v-if="!requests.data.length" class="px-5 py-10 text-center text-sm text-slate-500">
                    {{ view === 'open' ? 'Aucune demande en cours.' : 'Aucune demande.' }}
                </p>
            </div>
            <Paginator v-if="requests.data.length" :paginator="requests" :query-params="view === 'all' ? { view } : {}" />
        </div>
    </DashboardLayout>
</template>
