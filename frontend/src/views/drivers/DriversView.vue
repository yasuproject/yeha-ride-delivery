<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Plus, Star } from 'lucide-vue-next';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import SlideDrawer from '@/components/ui/SlideDrawer.vue';
import StatusLabel from '@/components/ui/StatusLabel.vue';
import { MEKELLE_LANDMARKS } from '@/services/api/mockDatabase';
import { driverService } from '@/services/drivers/driverService';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/tenant';
import { useToastStore } from '@/stores/toast';
import type { Driver, VerificationStatus } from '@/types';
import { formatCurrency } from '@/utils/formatters';

const { t } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const drivers = ref<Driver[]>([]);
const loading = ref(false);
const filterMode = ref<'all' | 'online' | 'pending' | 'suspended'>('all');
const selectedDriver = ref<Driver | null>(null);
const createOpen = ref(false);

const newDriver = ref({
  name: '',
  phone: '+251 914 ',
  email: '',
  vehicleModel: '',
  vehicleColor: 'Black',
  plateNumber: 'TG-3-',
  vehicleType: 'sedan' as Driver['vehicleType'],
  licenseNumber: '',
});

const filteredDrivers = computed(() => {
  if (filterMode.value === 'online') return drivers.value.filter((d) => d.availability === 'online');
  if (filterMode.value === 'pending') return drivers.value.filter((d) => d.verificationStatus === 'pending');
  if (filterMode.value === 'suspended') return drivers.value.filter((d) => d.verificationStatus === 'suspended');
  return drivers.value;
});

const columns = computed<TableColumn[]>(() => [
  { key: 'name', label: t('drivers.title'), sortable: true },
  { key: 'vehicle', label: t('drivers.vehicle'), sortable: true },
  { key: 'availability', label: t('app.filter'), sortable: true },
  { key: 'verificationStatus', label: t('drivers.verification'), sortable: true },
  { key: 'rating', label: t('drivers.rating'), align: 'right', sortable: true },
  { key: 'walletBalance', label: t('drivers.wallet'), align: 'right', sortable: true },
]);

async function loadDrivers(): Promise<void> {
  loading.value = true;
  try {
    drivers.value = await driverService.list(tenantStore.activeCompanyId);
  } finally {
    loading.value = false;
  }
}

async function handleCreateDriver(): Promise<void> {
  if (!newDriver.value.name.trim() || !newDriver.value.plateNumber.trim()) return;
  const created = await driverService.create(tenantStore.activeCompanyId, {
    name: newDriver.value.name.trim(),
    phone: newDriver.value.phone.trim(),
    email: newDriver.value.email.trim(),
    vehicleModel: newDriver.value.vehicleModel.trim() || 'Toyota Corolla',
    vehicleColor: newDriver.value.vehicleColor.trim(),
    plateNumber: newDriver.value.plateNumber.trim(),
    vehicleType: newDriver.value.vehicleType,
    availability: 'offline',
    verificationStatus: 'pending',
    location: MEKELLE_LANDMARKS[1],
    lastLocationAt: new Date().toISOString(),
    documents: [
      {
        id: `doc_${Date.now()}`,
        type: 'driving_license',
        documentNumber: newDriver.value.licenseNumber || 'ETH-DL-NEW',
        expiresAt: '2029-01-01',
        status: 'pending',
      },
    ],
  });
  drivers.value.unshift(created);
  createOpen.value = false;
  toastStore.push({ title: created.name, description: t('drivers.registerDriver'), variant: 'success' });
}

async function handleVerification(drv: Driver, status: VerificationStatus): Promise<void> {
  const updated = await driverService.updateVerification(drv.id, status);
  const idx = drivers.value.findIndex((d) => d.id === updated.id);
  if (idx !== -1) drivers.value[idx] = updated;
  selectedDriver.value = updated;
  toastStore.push({ title: updated.name, description: t(`statuses.${status}`), variant: 'info' });
}

onMounted(loadDrivers);
watch(() => tenantStore.activeCompanyId, loadDrivers);
</script>

<template>
  <div class="space-y-4">
    <DataTable :columns="columns" :rows="filteredDrivers" :loading="loading" @row-click="(d) => (selectedDriver = d)">
      <template #toolbar>
        <div class="flex flex-wrap items-center gap-1 rounded-lg bg-neutral-100 p-1 dark:bg-neutral-800">
          <button
            v-for="tab in (['all', 'online', 'pending', 'suspended'] as const)"
            :key="tab"
            type="button"
            @click="filterMode = tab"
            class="rounded-md px-3 py-1.5 text-xs font-semibold capitalize transition-colors"
            :class="filterMode === tab ? 'bg-white text-neutral-950 shadow-xs dark:bg-neutral-900 dark:text-white' : 'text-neutral-700 hover:text-neutral-950 dark:text-neutral-200 dark:hover:text-white'"
          >
            {{ tab === 'all' ? t('app.all') : t(`statuses.${tab}`) }}
          </button>
        </div>

        <button
          v-if="authStore.can('drivers', 'create')"
          type="button"
          @click="createOpen = true"
          class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-950 px-3.5 py-2 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950"
        >
          <Plus class="h-3.5 w-3.5" />
          <span>{{ t('drivers.registerDriver') }}</span>
        </button>
      </template>

      <template #cell-name="{ row }">
        <div class="flex items-center gap-2.5">
          <img
            v-if="row.avatarUrl"
            :src="row.avatarUrl"
            :alt="row.name"
            referrerPolicy="no-referrer"
            class="h-8 w-8 rounded-full object-cover"
          />
          <div v-else class="flex h-8 w-8 items-center justify-center rounded-full bg-neutral-900 text-[11px] font-bold text-amber-300">
            {{ row.name.slice(0, 2).toUpperCase() }}
          </div>
          <div>
            <div class="font-bold text-neutral-950 dark:text-white">{{ row.name }}</div>
            <div class="text-xs font-medium text-neutral-700 dark:text-neutral-300">{{ row.phone }}</div>
          </div>
        </div>
      </template>

      <template #cell-vehicle="{ row }">
        <div class="font-medium text-neutral-950 dark:text-white">{{ row.vehicleModel }}</div>
        <div class="text-xs font-mono font-medium text-neutral-700 dark:text-neutral-300">{{ row.plateNumber }}</div>
      </template>

      <template #cell-availability="{ row }">
        <StatusLabel :status="row.availability" />
      </template>

      <template #cell-verificationStatus="{ row }">
        <StatusLabel :status="row.verificationStatus" />
      </template>

      <template #cell-rating="{ row }">
        <span class="inline-flex items-center gap-1 font-semibold text-neutral-950 dark:text-white">
          <Star class="h-3.5 w-3.5 text-amber-500 fill-amber-500" />
          {{ row.rating.toFixed(2) }}
        </span>
      </template>

      <template #cell-walletBalance="{ row }">
        <span class="font-semibold">{{ formatCurrency(row.walletBalance, tenantStore.branding.currency) }}</span>
      </template>
    </DataTable>

    <!-- Driver Detail Drawer -->
    <SlideDrawer
      :open="Boolean(selectedDriver)"
      :title="selectedDriver?.name || ''"
      :subtitle="selectedDriver ? `${selectedDriver.vehicleModel} · ${selectedDriver.plateNumber}` : ''"
      @close="selectedDriver = null"
    >
      <div v-if="selectedDriver" class="space-y-5 text-sm">
        <div class="grid grid-cols-2 gap-4 rounded-xl border border-neutral-200 p-4 dark:border-neutral-800">
          <div>
            <div class="text-xs font-semibold text-neutral-700 dark:text-neutral-300">{{ t('drivers.earnings') }}</div>
            <div class="mt-1 font-bold text-neutral-950 dark:text-white tabular-nums">{{ formatCurrency(selectedDriver.earningsToday, tenantStore.branding.currency) }}</div>
          </div>
          <div>
            <div class="text-xs font-semibold text-neutral-700 dark:text-neutral-300">{{ t('drivers.wallet') }}</div>
            <div class="mt-1 font-bold text-neutral-950 dark:text-white tabular-nums">{{ formatCurrency(selectedDriver.walletBalance, tenantStore.branding.currency) }}</div>
          </div>
          <div>
            <div class="text-xs font-semibold text-neutral-700 dark:text-neutral-300">{{ t('rides.title') }}</div>
            <div class="mt-1 font-semibold text-neutral-950 dark:text-white tabular-nums">{{ selectedDriver.totalRides }}</div>
          </div>
          <div>
            <div class="text-xs font-semibold text-neutral-700 dark:text-neutral-300">{{ t('drivers.complaints') }}</div>
            <div class="mt-1 font-semibold text-neutral-950 dark:text-white tabular-nums">{{ selectedDriver.complaintsCount }}</div>
          </div>
        </div>

        <div>
          <h4 class="font-display text-xs font-bold uppercase tracking-wider text-neutral-800 dark:text-neutral-200">{{ t('drivers.license') }}</h4>
          <div class="mt-2 space-y-2">
            <div
              v-for="doc in selectedDriver.documents"
              :key="doc.id"
              class="flex items-center justify-between rounded-lg border border-neutral-200 px-3.5 py-2.5 text-xs dark:border-neutral-800"
            >
              <div>
                <div class="font-bold capitalize text-neutral-950 dark:text-white">{{ doc.type.replace(/_/g, ' ') }}</div>
                <div class="font-mono font-medium text-neutral-700 dark:text-neutral-300">{{ doc.documentNumber }} · Exp {{ doc.expiresAt }}</div>
              </div>
              <StatusLabel :status="doc.status" />
            </div>
          </div>
        </div>

        <div v-if="authStore.can('drivers', 'approve')" class="flex flex-wrap gap-2 border-t border-neutral-200 pt-4 dark:border-neutral-800">
          <button
            type="button"
            @click="handleVerification(selectedDriver, 'approved')"
            class="rounded-lg bg-emerald-700 px-4 py-2 text-xs font-bold text-white hover:bg-emerald-800"
          >
            {{ t('app.approve') }}
          </button>
          <button
            type="button"
            @click="handleVerification(selectedDriver, 'rejected')"
            class="rounded-lg border border-red-400 px-4 py-2 text-xs font-bold text-red-800 hover:bg-red-50 dark:border-red-700 dark:text-red-300"
          >
            {{ t('app.reject') }}
          </button>
          <button
            type="button"
            @click="handleVerification(selectedDriver, 'suspended')"
            class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-bold text-neutral-900 hover:bg-neutral-100 dark:border-neutral-700 dark:text-white"
          >
            {{ t('app.suspend') }}
          </button>
        </div>
      </div>
    </SlideDrawer>

    <!-- Register Driver Drawer -->
    <SlideDrawer :open="createOpen" :title="t('drivers.registerDriver')" @close="createOpen = false">
      <form class="space-y-4" @submit.prevent="handleCreateDriver">
        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Full Name</label>
          <input v-model="newDriver.name" required type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Phone</label>
            <input v-model="newDriver.phone" required type="tel" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Email</label>
            <input v-model="newDriver.email" type="email" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Vehicle Model</label>
            <input v-model="newDriver.vehicleModel" required type="text" placeholder="Toyota Corolla 2022" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Plate Number</label>
            <input v-model="newDriver.plateNumber" required type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
        </div>
        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Driving License Number</label>
          <input v-model="newDriver.licenseNumber" type="text" placeholder="TG-DL-..." class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
        </div>
      </form>
      <template #footer>
        <div class="flex justify-end gap-2">
          <button type="button" @click="createOpen = false" class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-semibold text-neutral-900 dark:border-neutral-700 dark:text-white">{{ t('app.cancel') }}</button>
          <button type="button" @click="handleCreateDriver" class="rounded-lg bg-neutral-950 px-4 py-2 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950">{{ t('app.create') }}</button>
        </div>
      </template>
    </SlideDrawer>
  </div>
</template>
