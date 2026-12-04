<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Plus, Star } from 'lucide-vue-next';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import SlideDrawer from '@/components/ui/SlideDrawer.vue';
import StatusLabel from '@/components/ui/StatusLabel.vue';
import { passengerService } from '@/services/passengers/passengerService';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/tenant';
import { useToastStore } from '@/stores/toast';
import type { Passenger } from '@/types';
import { formatCurrency } from '@/utils/formatters';

const { t } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const passengers = ref<Passenger[]>([]);
const loading = ref(false);
const selectedPassenger = ref<Passenger | null>(null);
const createOpen = ref(false);

const form = ref({ name: '', phone: '+251 914 ', email: '', notes: '' });

const columns = computed<TableColumn[]>(() => [
  { key: 'name', label: t('passengers.title'), sortable: true },
  { key: 'phone', label: t('dispatch.passengerPhone'), sortable: true },
  { key: 'totalRides', label: t('passengers.totalRides'), align: 'right', sortable: true },
  { key: 'walletBalance', label: t('passengers.walletBalance'), align: 'right', sortable: true },
  { key: 'rating', label: t('drivers.rating'), align: 'right', sortable: true },
  { key: 'status', label: t('app.filter'), sortable: true },
]);

async function loadPassengers(): Promise<void> {
  loading.value = true;
  try {
    passengers.value = await passengerService.list(tenantStore.activeCompanyId);
  } finally {
    loading.value = false;
  }
}

async function handleCreate(): Promise<void> {
  if (!form.value.name.trim() || !form.value.phone.trim()) return;
  const created = await passengerService.create(tenantStore.activeCompanyId, form.value);
  passengers.value.unshift(created);
  createOpen.value = false;
  form.value = { name: '', phone: '+251 914 ', email: '', notes: '' };
  toastStore.push({ title: created.name, description: t('passengers.registerPassenger'), variant: 'success' });
}

async function toggleStatus(p: Passenger): Promise<void> {
  const next = p.status === 'active' ? 'suspended' : 'active';
  const updated = await passengerService.update(p.id, { status: next });
  const idx = passengers.value.findIndex((item) => item.id === updated.id);
  if (idx !== -1) passengers.value[idx] = updated;
  selectedPassenger.value = updated;
  toastStore.push({ title: updated.name, description: t(`statuses.${next}`), variant: 'info' });
}

onMounted(loadPassengers);
watch(() => tenantStore.activeCompanyId, loadPassengers);
</script>

<template>
  <div class="space-y-4">
    <DataTable :columns="columns" :rows="passengers" :loading="loading" @row-click="(p) => (selectedPassenger = p)">
      <template #toolbar>
        <button
          v-if="authStore.can('passengers', 'create')"
          type="button"
          @click="createOpen = true"
          class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-950 px-3.5 py-2 text-xs font-semibold text-amber-400 dark:bg-amber-400 dark:text-neutral-950"
        >
          <Plus class="h-3.5 w-3.5" />
          <span>{{ t('passengers.registerPassenger') }}</span>
        </button>
      </template>

      <template #cell-name="{ row }">
        <div class="font-bold text-neutral-950 dark:text-white">{{ row.name }}</div>
        <div v-if="row.email" class="text-xs font-medium text-neutral-700 dark:text-neutral-300">{{ row.email }}</div>
      </template>

      <template #cell-walletBalance="{ row }">
        {{ formatCurrency(row.walletBalance, tenantStore.branding.currency) }}
      </template>

      <template #cell-rating="{ row }">
        <span class="inline-flex items-center gap-1 font-semibold">
          <Star class="h-3.5 w-3.5 text-amber-500 fill-amber-500" />
          {{ row.rating.toFixed(2) }}
        </span>
      </template>

      <template #cell-status="{ row }">
        <StatusLabel :status="row.status" />
      </template>
    </DataTable>

    <SlideDrawer
      :open="Boolean(selectedPassenger)"
      :title="selectedPassenger?.name || ''"
      :subtitle="selectedPassenger?.phone"
      @close="selectedPassenger = null"
    >
      <div v-if="selectedPassenger" class="space-y-4 text-sm">
        <div class="grid grid-cols-2 gap-4 rounded-xl border border-neutral-200 p-4 dark:border-neutral-800">
          <div>
            <div class="text-xs font-semibold text-neutral-700 dark:text-neutral-300">{{ t('passengers.totalRides') }}</div>
            <div class="mt-1 font-bold text-neutral-950 dark:text-white tabular-nums">{{ selectedPassenger.totalRides }}</div>
          </div>
          <div>
            <div class="text-xs font-semibold text-neutral-700 dark:text-neutral-300">{{ t('passengers.walletBalance') }}</div>
            <div class="mt-1 font-bold text-neutral-950 dark:text-white tabular-nums">{{ formatCurrency(selectedPassenger.walletBalance, tenantStore.branding.currency) }}</div>
          </div>
        </div>
        <div>
          <div class="text-xs font-bold text-neutral-800 dark:text-neutral-200">{{ t('passengers.notes') }}</div>
          <p class="mt-1 text-xs font-medium text-neutral-800 dark:text-neutral-200">{{ selectedPassenger.notes || '—' }}</p>
        </div>
        <div v-if="authStore.can('passengers', 'edit')" class="pt-3 border-t border-neutral-200 dark:border-neutral-800">
          <button
            type="button"
            @click="toggleStatus(selectedPassenger)"
            class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-bold text-neutral-900 hover:bg-neutral-100 dark:border-neutral-700 dark:text-white dark:hover:bg-neutral-800"
          >
            {{ selectedPassenger.status === 'active' ? t('app.suspend') : t('app.activate') }}
          </button>
        </div>
      </div>
    </SlideDrawer>

    <SlideDrawer :open="createOpen" :title="t('passengers.registerPassenger')" @close="createOpen = false">
      <form class="space-y-4" @submit.prevent="handleCreate">
        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Full Name</label>
          <input v-model="form.name" required type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
        </div>
        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Phone</label>
          <input v-model="form.phone" required type="tel" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
        </div>
        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Email</label>
          <input v-model="form.email" type="email" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
        </div>
        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('passengers.notes') }}</label>
          <textarea v-model="form.notes" rows="3" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
        </div>
      </form>
      <template #footer>
        <div class="flex justify-end gap-2">
          <button type="button" @click="createOpen = false" class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-semibold text-neutral-900 dark:border-neutral-700 dark:text-white">{{ t('app.cancel') }}</button>
          <button type="button" @click="handleCreate" class="rounded-lg bg-neutral-950 px-4 py-2 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950">{{ t('app.create') }}</button>
        </div>
      </template>
    </SlideDrawer>
  </div>
</template>
