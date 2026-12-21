<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import DataTable from '@/components/tables/DataTable.vue';
import SlideDrawer from '@/components/common/SlideDrawer.vue';
import StatusLabel from '@/components/common/StatusLabel.vue';
import { rideService } from '@/modules/rides/services/rideService';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/app';
import { useToastStore } from '@/stores/toast';

import { formatCurrency, formatDateTime } from '@/utils/formatters';

const { t } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const rides = ref([]);
const loading = ref(false);
const activeTab = ref('all');
const selectedRide = ref(null);

const filteredRides = computed(() => {
  const base = rides.value.filter((r) => r.status !== 'searching');
  if (activeTab.value === 'active') {
    return base.filter((r) => !['completed', 'cancelled', 'pending'].includes(r.status) || r.source !== 'scheduled');
  }
  if (activeTab.value === 'completed') return base.filter((r) => r.status === 'completed');
  if (activeTab.value === 'cancelled') return base.filter((r) => r.status === 'cancelled');
  if (activeTab.value === 'scheduled') return base.filter((r) => r.source === 'scheduled');
  return base;
});

const columns = computed(() => [
  { key: 'reference', label: t('rides.reference'), sortable: true },
  { key: 'passengerName', label: t('rides.passenger'), sortable: true },
  { key: 'driverName', label: t('rides.driver'), sortable: true },
  { key: 'route', label: t('rides.route') },
  { key: 'fareAmount', label: t('rides.fare'), align: 'right', sortable: true },
  { key: 'status', label: t('app.filter'), sortable: true },
]);

async function loadRides() {
  loading.value = true;
  try {
    rides.value = await rideService.list(tenantStore.activeCompanyId);
  } finally {
    loading.value = false;
  }
}

function placeText(place) {
  if (!place) return '?';
  const name = String(place.name || '').trim();
  const address = String(place.address || '').trim();
  if (name && address && name.toLowerCase() !== address.toLowerCase()) return `${name} ? ${address}`;
  return name || address || '?';
}

function displayDistanceKm(row) {
  const actual = Number(row?.actualDistanceKm);
  if (Number.isFinite(actual) && actual >= 0 && (row?.actualDistanceKm !== null && row?.actualDistanceKm !== undefined && row?.actualDistanceKm !== '')) {
    return actual.toFixed(2);
  }
  const planned = Number(row?.distanceKm);
  return Number.isFinite(planned) && planned >= 0 ? planned.toFixed(2) : '0.00';
}

function displayDurationSec(row) {
  const actual = Number(row?.actualDurationSec);
  if (Number.isFinite(actual) && actual > 0) return Math.round(actual);
  const plannedMin = Number(row?.durationMin);
  if (Number.isFinite(plannedMin) && plannedMin > 0) return Math.round(plannedMin * 60);
  return 0;
}

function displayDurationMin(row) {
  const sec = displayDurationSec(row);
  return sec > 0 ? Math.max(1, Math.ceil(sec / 60)) : 0;
}

async function advanceRideStatus(ride, nextStatus) {
  const updated = await rideService.updateStatus(ride.id, nextStatus, authStore.user?.name || 'Operations');
  const idx = rides.value.findIndex((r) => r.id === updated.id);
  if (idx !== -1) rides.value[idx] = updated;
  selectedRide.value = updated;
  toastStore.push({ title: updated.reference, description: t(`statuses.${nextStatus}`), variant: 'success' });
}

onMounted(loadRides);
watch(() => tenantStore.activeCompanyId, loadRides);
</script>

<template>
  <div class="space-y-4">
    <DataTable :columns="columns" :rows="filteredRides" :loading="loading" @row-click="(r) => (selectedRide = r)">
      <template #toolbar>
        <div class="flex flex-wrap items-center gap-1 rounded-lg bg-neutral-100 p-1 dark:bg-neutral-800">
          <button
            v-for="tab in ['all', 'active', 'completed', 'cancelled', 'scheduled']"
            :key="tab"
            type="button"
            @click="activeTab = tab"
            class="rounded-md px-3 py-1.5 text-xs font-semibold capitalize transition-colors"
            :class="activeTab === tab ? 'bg-white text-neutral-950 shadow-xs dark:bg-neutral-900 dark:text-white' : 'text-neutral-700 hover:text-neutral-950 dark:text-neutral-200 dark:hover:text-white'"
          >
            {{ tab === 'all' ? t('app.all') : tab === 'scheduled' ? t('rides.scheduled') : t(`statuses.${tab}`) }}
          </button>
        </div>
      </template>

      <template #cell-reference="{ row }">
        <div class="font-mono font-bold text-neutral-950 dark:text-white">{{ row.reference }}</div>
        <div class="text-xs font-medium text-neutral-700 dark:text-neutral-300">{{ formatDateTime(row.createdAt) }}</div>
      </template>

      <template #cell-passengerName="{ row }">
        <div class="font-medium text-neutral-950 dark:text-white">{{ row.passengerName }}</div>
        <div class="text-xs font-medium text-neutral-700 dark:text-neutral-300">{{ row.passengerPhone }}</div>
      </template>

      <template #cell-driverName="{ row }">
        <div v-if="row.driverName" class="font-medium text-neutral-950 dark:text-white">{{ row.driverName }}</div>
        <div v-if="row.driverPlate" class="font-mono text-xs font-medium text-neutral-700 dark:text-neutral-300">{{ row.driverPlate }}</div>
        <span v-else class="text-xs font-medium text-neutral-700 dark:text-neutral-300">—</span>
      </template>

      <template #cell-route="{ row }">
        <div class="min-w-[280px] space-y-1 text-xs font-medium text-neutral-950 dark:text-white">
          <div class="whitespace-normal break-words">
            <span class="font-semibold text-neutral-700 dark:text-neutral-300">Pickup:</span>
            {{ placeText(row.pickup) }}
          </div>
          <div class="whitespace-normal break-words">
            <span class="font-semibold text-neutral-700 dark:text-neutral-300">Dropoff:</span>
            {{ placeText(row.destination) }}
          </div>
        </div>
        <div class="mt-1 text-[11px] font-medium text-neutral-700 dark:text-neutral-300 tabular-nums">
          {{ displayDistanceKm(row) }} km ? {{ displayDurationMin(row) }} min
          <span class="ml-1 text-neutral-500 dark:text-neutral-400">(counted)</span>
        </div>
      </template>

      <template #cell-fareAmount="{ row }">
        <div class="font-bold text-neutral-950 dark:text-white">{{ formatCurrency(row.fareAmount, row.currency) }}</div>
        <div class="text-[11px] font-medium text-neutral-700 dark:text-neutral-300">Counted trip</div>
      </template>

      <template #cell-status="{ row }">
        <StatusLabel :status="row.status" />
      </template>
    </DataTable>

    <SlideDrawer
      :open="Boolean(selectedRide)"
      :title="selectedRide?.reference || ''"
      :subtitle="selectedRide ? `${selectedRide.passengerName} · ${selectedRide.source}` : ''"
      @close="selectedRide = null"
    >
      <div v-if="selectedRide" class="space-y-5 text-sm">
        <div class="grid grid-cols-3 gap-3 rounded-xl border border-neutral-200 p-4 text-xs dark:border-neutral-800">
          <div>
            <div class="font-semibold text-neutral-700 dark:text-neutral-300">{{ t('rides.fare') }}</div>
            <div class="mt-1 font-bold text-neutral-950 dark:text-white tabular-nums">{{ formatCurrency(selectedRide.fareAmount, selectedRide.currency) }}</div>
          </div>
          <div>
            <div class="font-semibold text-neutral-700 dark:text-neutral-300">{{ t('admin.companyCommission') }}</div>
            <div class="mt-1 font-bold text-neutral-950 dark:text-white tabular-nums">{{ formatCurrency(selectedRide.commissionAmount, selectedRide.currency) }}</div>
          </div>
          <div>
            <div class="font-semibold text-neutral-700 dark:text-neutral-300">{{ t('admin.driverEarnings') }}</div>
            <div class="mt-1 font-bold text-neutral-950 dark:text-white tabular-nums">{{ formatCurrency(selectedRide.driverEarnings, selectedRide.currency) }}</div>
          </div>
        </div>

        <div class="space-y-2 rounded-xl border border-neutral-200 p-4 text-xs text-neutral-950 dark:border-neutral-800 dark:text-white">
          <div><span class="font-semibold text-neutral-700 dark:text-neutral-300">Pickup:</span> {{ placeText(selectedRide.pickup) }}</div>
          <div><span class="font-semibold text-neutral-700 dark:text-neutral-300">Dropoff:</span> {{ placeText(selectedRide.destination) }}</div>
          <div><span class="font-semibold text-neutral-700 dark:text-neutral-300">Driver:</span> {{ selectedRide.driverName || 'Unassigned' }} {{ selectedRide.driverPlate ? `(${selectedRide.driverPlate})` : '' }}</div>
          <div><span class="font-semibold text-neutral-700 dark:text-neutral-300">Passenger phone:</span> {{ selectedRide.passengerPhone || '?' }}</div>
          <div><span class="font-semibold text-neutral-700 dark:text-neutral-300">Counted distance:</span> {{ displayDistanceKm(selectedRide) }} km</div>
          <div><span class="font-semibold text-neutral-700 dark:text-neutral-300">Counted time:</span> {{ displayDurationMin(selectedRide) }} min ({{ displayDurationSec(selectedRide) }} sec)</div>
          <div><span class="font-semibold text-neutral-700 dark:text-neutral-300">Fare (counted):</span> {{ formatCurrency(selectedRide.fareAmount, selectedRide.currency) }}</div>
          <div v-if="selectedRide.scheduledFor"><span class="font-semibold text-neutral-700 dark:text-neutral-300">Scheduled:</span> {{ formatDateTime(selectedRide.scheduledFor) }}</div>
        </div>

        <div>
          <h4 class="font-display text-xs font-bold uppercase tracking-wider text-neutral-800 dark:text-neutral-200">{{ t('rides.timeline') }}</h4>
          <ol class="mt-3 space-y-3 border-l border-neutral-300 pl-4 dark:border-neutral-700">
            <li v-for="(ev, idx) in selectedRide.timeline" :key="idx" class="text-xs">
              <div class="flex items-center justify-between">
                <StatusLabel :status="ev.status" />
                <span class="font-mono font-medium text-neutral-700 dark:text-neutral-300">{{ formatDateTime(ev.timestamp) }}</span>
              </div>
              <div class="mt-0.5 font-medium text-neutral-700 dark:text-neutral-300">{{ ev.actor }} <span v-if="ev.note">· {{ ev.note }}</span></div>
            </li>
          </ol>
        </div>

        <div
          v-if="authStore.can('rides', 'edit') && !['completed', 'cancelled'].includes(selectedRide.status)"
          class="flex gap-2 border-t border-neutral-200 pt-4 dark:border-neutral-800"
        >
          <button
            type="button"
            @click="advanceRideStatus(selectedRide, 'completed')"
            class="rounded-lg bg-emerald-700 px-4 py-2 text-xs font-bold text-white hover:bg-emerald-800"
          >
            {{ t('statuses.completed') }}
          </button>
          <button
            type="button"
            @click="advanceRideStatus(selectedRide, 'cancelled')"
            class="rounded-lg border border-red-400 px-4 py-2 text-xs font-bold text-red-800 dark:border-red-700 dark:text-red-300"
          >
            {{ t('app.cancel') }}
          </button>
        </div>
      </div>
    </SlideDrawer>
  </div>
</template>







