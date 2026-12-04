<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Package, Plus } from 'lucide-vue-next';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import SlideDrawer from '@/components/ui/SlideDrawer.vue';
import StatusLabel from '@/components/ui/StatusLabel.vue';
import { MEKELLE_LANDMARKS } from '@/services/api/mockDatabase';
import { deliveryService } from '@/services/deliveries/deliveryService';
import { driverService } from '@/services/drivers/driverService';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/tenant';
import { useToastStore } from '@/stores/toast';
import type { Delivery, Driver } from '@/types';
import { formatCurrency } from '@/utils/formatters';

const { t } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const deliveries = ref<Delivery[]>([]);
const drivers = ref<Driver[]>([]);
const loading = ref(false);
const createOpen = ref(false);
const selectedDelivery = ref<Delivery | null>(null);

const form = ref({
  senderName: '',
  senderPhone: '+251 914 ',
  recipientName: '',
  recipientPhone: '+251 914 ',
  pickupIdx: 2,
  dropoffIdx: 4,
  packageDescription: '',
  weightKg: 2,
  courierId: '',
});

const columns = computed<TableColumn[]>(() => [
  { key: 'trackingCode', label: t('deliveries.trackingCode'), sortable: true },
  { key: 'senderName', label: t('deliveries.sender'), sortable: true },
  { key: 'recipientName', label: t('deliveries.recipient'), sortable: true },
  { key: 'packageDescription', label: t('deliveries.package') },
  { key: 'feeAmount', label: t('rides.fare'), align: 'right', sortable: true },
  { key: 'status', label: t('app.filter'), sortable: true },
]);

async function loadDeliveries(): Promise<void> {
  loading.value = true;
  try {
    const cid = tenantStore.activeCompanyId;
    const [del, drv] = await Promise.all([deliveryService.list(cid), driverService.list(cid)]);
    deliveries.value = del;
    drivers.value = drv.filter((d) => d.verificationStatus === 'approved');
  } finally {
    loading.value = false;
  }
}

async function handleCreateDelivery(): Promise<void> {
  if (!form.value.senderName.trim() || !form.value.recipientName.trim()) return;
  const courier = drivers.value.find((d) => d.id === form.value.courierId);
  const created = await deliveryService.create(tenantStore.activeCompanyId, tenantStore.fareConfig, {
    senderName: form.value.senderName,
    senderPhone: form.value.senderPhone,
    recipientName: form.value.recipientName,
    recipientPhone: form.value.recipientPhone,
    pickup: MEKELLE_LANDMARKS[form.value.pickupIdx],
    dropoff: MEKELLE_LANDMARKS[form.value.dropoffIdx],
    packageDescription: form.value.packageDescription || 'Standard Parcel',
    weightKg: form.value.weightKg,
    courierId: courier?.id,
    courierName: courier?.name,
  });
  deliveries.value.unshift(created);
  createOpen.value = false;
  toastStore.push({ title: created.trackingCode, description: t('deliveries.newDelivery'), variant: 'success' });
}

async function advanceStatus(del: Delivery, status: Delivery['status']): Promise<void> {
  const updated = await deliveryService.updateStatus(del.id, status);
  const idx = deliveries.value.findIndex((d) => d.id === updated.id);
  if (idx !== -1) deliveries.value[idx] = updated;
  selectedDelivery.value = updated;
  toastStore.push({ title: updated.trackingCode, description: t(`statuses.${status}`), variant: 'success' });
}

onMounted(loadDeliveries);
watch(() => tenantStore.activeCompanyId, loadDeliveries);
</script>

<template>
  <div v-if="!tenantStore.modules.delivery" class="rounded-xl border border-amber-300 bg-amber-50 p-6 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
    {{ t('deliveries.disabledNotice') }}
  </div>

  <div v-else class="space-y-4">
    <DataTable :columns="columns" :rows="deliveries" :loading="loading" @row-click="(d) => (selectedDelivery = d)">
      <template #toolbar>
        <button
          v-if="authStore.can('deliveries', 'create')"
          type="button"
          @click="createOpen = true"
          class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-950 px-3.5 py-2 text-xs font-semibold text-amber-400 dark:bg-amber-400 dark:text-neutral-950"
        >
          <Plus class="h-3.5 w-3.5" />
          <span>{{ t('deliveries.newDelivery') }}</span>
        </button>
      </template>

      <template #cell-trackingCode="{ row }">
        <span class="font-mono font-bold text-neutral-950 dark:text-white">{{ row.trackingCode }}</span>
      </template>
      <template #cell-senderName="{ row }">
        <div class="font-medium text-neutral-950 dark:text-white">{{ row.senderName }}</div>
        <div class="text-xs font-medium text-neutral-700 dark:text-neutral-300">{{ row.pickup.address }}</div>
      </template>
      <template #cell-recipientName="{ row }">
        <div class="font-medium text-neutral-950 dark:text-white">{{ row.recipientName }}</div>
        <div class="text-xs font-medium text-neutral-700 dark:text-neutral-300">{{ row.dropoff.address }}</div>
      </template>
      <template #cell-packageDescription="{ row }">
        <div class="font-medium text-neutral-950 dark:text-white">{{ row.packageDescription }}</div>
        <div class="text-xs font-medium text-neutral-700 dark:text-neutral-300 tabular-nums">{{ row.weightKg }} kg · {{ row.courierName || 'Unassigned' }}</div>
      </template>
      <template #cell-feeAmount="{ row }">
        <span class="font-semibold">{{ formatCurrency(row.feeAmount, row.currency) }}</span>
      </template>
      <template #cell-status="{ row }">
        <StatusLabel :status="row.status" />
      </template>
    </DataTable>

    <SlideDrawer :open="Boolean(selectedDelivery)" :title="selectedDelivery?.trackingCode || ''" @close="selectedDelivery = null">
      <div v-if="selectedDelivery" class="space-y-4 text-sm">
        <div class="flex items-center gap-2">
          <Package class="h-4 w-4 text-amber-800 dark:text-amber-300" />
          <span class="font-bold text-neutral-950 dark:text-white">{{ selectedDelivery.packageDescription }} ({{ selectedDelivery.weightKg }} kg)</span>
        </div>
        <div class="rounded-xl border border-neutral-200 p-4 text-xs space-y-1.5 text-neutral-950 dark:border-neutral-800 dark:text-white">
          <div><span class="font-semibold text-neutral-700 dark:text-neutral-300">Sender:</span> {{ selectedDelivery.senderName }} ({{ selectedDelivery.senderPhone }})</div>
          <div><span class="font-semibold text-neutral-700 dark:text-neutral-300">Pickup:</span> {{ selectedDelivery.pickup.address }}</div>
          <div><span class="font-semibold text-neutral-700 dark:text-neutral-300">Recipient:</span> {{ selectedDelivery.recipientName }} ({{ selectedDelivery.recipientPhone }})</div>
          <div><span class="font-semibold text-neutral-700 dark:text-neutral-300">Dropoff:</span> {{ selectedDelivery.dropoff.address }}</div>
          <div><span class="font-semibold text-neutral-700 dark:text-neutral-300">Fee:</span> {{ formatCurrency(selectedDelivery.feeAmount, selectedDelivery.currency) }}</div>
        </div>
        <div v-if="authStore.can('deliveries', 'edit')" class="flex flex-wrap gap-2">
          <button type="button" @click="advanceStatus(selectedDelivery, 'picked_up')" class="rounded-lg border border-neutral-300 px-3 py-1.5 text-xs font-semibold text-neutral-900 dark:border-neutral-700 dark:text-white">{{ t('statuses.picked_up') }}</button>
          <button type="button" @click="advanceStatus(selectedDelivery, 'in_transit')" class="rounded-lg border border-neutral-300 px-3 py-1.5 text-xs font-semibold text-neutral-900 dark:border-neutral-700 dark:text-white">{{ t('statuses.in_transit') }}</button>
          <button type="button" @click="advanceStatus(selectedDelivery, 'delivered')" class="rounded-lg bg-emerald-700 px-3 py-1.5 text-xs font-bold text-white">{{ t('statuses.delivered') }}</button>
        </div>
      </div>
    </SlideDrawer>

    <SlideDrawer :open="createOpen" :title="t('deliveries.newDelivery')" @close="createOpen = false">
      <form class="space-y-3" @submit.prevent="handleCreateDelivery">
        <div class="grid grid-cols-2 gap-3">
          <input v-model="form.senderName" required placeholder="Sender Name" class="rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 placeholder:text-neutral-600 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white dark:placeholder:text-neutral-300" />
          <input v-model="form.senderPhone" required placeholder="Sender Phone" class="rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 placeholder:text-neutral-600 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white dark:placeholder:text-neutral-300" />
        </div>
        <div class="grid grid-cols-2 gap-3">
          <input v-model="form.recipientName" required placeholder="Recipient Name" class="rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 placeholder:text-neutral-600 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white dark:placeholder:text-neutral-300" />
          <input v-model="form.recipientPhone" required placeholder="Recipient Phone" class="rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 placeholder:text-neutral-600 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white dark:placeholder:text-neutral-300" />
        </div>
        <select v-model.number="form.pickupIdx" class="w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white">
          <option v-for="(lm, idx) in MEKELLE_LANDMARKS" :key="lm.address" :value="idx">Pickup: {{ lm.address }}</option>
        </select>
        <select v-model.number="form.dropoffIdx" class="w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white">
          <option v-for="(lm, idx) in MEKELLE_LANDMARKS" :key="lm.address" :value="idx">Dropoff: {{ lm.address }}</option>
        </select>
        <input v-model="form.packageDescription" placeholder="Package description" class="w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 placeholder:text-neutral-600 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white dark:placeholder:text-neutral-300" />
        <select v-model="form.courierId" class="w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white">
          <option value="">Assign courier later</option>
          <option v-for="d in drivers" :key="d.id" :value="d.id">{{ d.name }} ({{ d.vehicleType }})</option>
        </select>
      </form>
      <template #footer>
        <div class="flex justify-end gap-2">
          <button type="button" @click="createOpen = false" class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-semibold text-neutral-900 dark:border-neutral-700 dark:text-white">{{ t('app.cancel') }}</button>
          <button type="button" @click="handleCreateDelivery" class="rounded-lg bg-neutral-950 px-4 py-2 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950">{{ t('app.create') }}</button>
        </div>
      </template>
    </SlideDrawer>
  </div>
</template>
