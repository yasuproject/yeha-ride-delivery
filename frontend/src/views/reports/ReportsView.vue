<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Download, Printer } from 'lucide-vue-next';
import LineChart from '@/components/charts/LineChart.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import { rideService } from '@/services/rides/rideService';
import { useTenantStore } from '@/stores/tenant';
import { useThemeStore } from '@/stores/theme';
import type { Ride } from '@/types';
import { downloadCsv, formatCurrency, formatDateTime } from '@/utils/formatters';

const { t } = useI18n();
const tenantStore = useTenantStore();
const themeStore = useThemeStore();

const reportCategory = ref<'revenue' | 'rides' | 'commission' | 'cancellations'>('revenue');
const period = ref<'daily' | 'weekly' | 'monthly' | 'custom'>('weekly');
const dateFrom = ref('2026-11-28');
const dateTo = ref('2026-12-04');
const rides = ref<Ride[]>([]);

const filteredRows = computed(() => {
  if (reportCategory.value === 'cancellations') {
    return rides.value.filter((r) => r.status === 'cancelled');
  }
  return rides.value;
});

const columns = computed<TableColumn[]>(() => [
  { key: 'reference', label: t('rides.reference'), sortable: true },
  { key: 'passengerName', label: t('rides.passenger'), sortable: true },
  { key: 'driverName', label: t('rides.driver'), sortable: true },
  { key: 'distanceKm', label: t('dispatch.distance'), align: 'right', sortable: true },
  { key: 'fareAmount', label: t('rides.fare'), align: 'right', sortable: true },
  { key: 'commissionAmount', label: t('admin.companyCommission'), align: 'right', sortable: true },
]);

const chartLabels = computed(() =>
  period.value === 'daily'
    ? ['06:00', '09:00', '12:00', '15:00', '18:00', '21:00']
    : period.value === 'monthly'
    ? ['Week 1', 'Week 2', 'Week 3', 'Week 4']
    : ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']
);

const chartDatasets = computed(() => {
  const len = chartLabels.value.length;
  const base = Array.from({ length: len }, (_, i) => 95000 + i * 18500);
  const comm = base.map((v) => Math.round((v * tenantStore.fareConfig.commissionPercent) / 100));
  return [
    { label: `${reportCategory.value.toUpperCase()} (${tenantStore.branding.currency})`, data: base, color: '#D4AF37', fill: true },
    { label: t('admin.companyCommission'), data: comm, color: themeStore.isDark ? '#F5F5F5' : '#111111' },
  ];
});

function exportReportCsv(): void {
  const headers = ['Reference', 'Passenger', 'Driver', 'Distance (km)', 'Fare', 'Commission', 'Status', 'Created At'];
  const rows = filteredRows.value.map((r) => [
    r.reference,
    r.passengerName,
    r.driverName || 'Unassigned',
    r.distanceKm,
    r.fareAmount,
    r.commissionAmount,
    r.status,
    r.createdAt,
  ]);
  downloadCsv(`${tenantStore.activeTenant.slug}-${reportCategory.value}-report.csv`, headers, rows);
}

function printReport(): void {
  window.print();
}

async function loadReportData(): Promise<void> {
  rides.value = await rideService.list(tenantStore.activeCompanyId);
}

onMounted(loadReportData);
watch(() => tenantStore.activeCompanyId, loadReportData);
</script>

<template>
  <div class="space-y-6">
    <!-- Filter & Export Bar -->
    <div class="no-print flex flex-wrap items-center justify-between gap-4 rounded-xl border border-neutral-200 bg-white p-4 dark:border-neutral-800 dark:bg-neutral-900">
      <div class="flex flex-wrap items-center gap-3">
        <select v-model="reportCategory" class="rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2 text-xs font-medium dark:border-neutral-700 dark:bg-neutral-950">
          <option value="revenue">Revenue Report</option>
          <option value="rides">Ride Operations Report</option>
          <option value="commission">Commission &amp; Payout Report</option>
          <option value="cancellations">Cancellations Report</option>
        </select>

        <select v-model="period" class="rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2 text-xs font-medium dark:border-neutral-700 dark:bg-neutral-950">
          <option value="daily">{{ t('reports.daily') }}</option>
          <option value="weekly">{{ t('reports.weekly') }}</option>
          <option value="monthly">{{ t('reports.monthly') }}</option>
          <option value="custom">{{ t('reports.custom') }}</option>
        </select>

        <template v-if="period === 'custom'">
          <input v-model="dateFrom" type="date" class="rounded-lg border border-neutral-200 bg-neutral-50 px-2.5 py-1.5 text-xs dark:border-neutral-700 dark:bg-neutral-950" />
          <input v-model="dateTo" type="date" class="rounded-lg border border-neutral-200 bg-neutral-50 px-2.5 py-1.5 text-xs dark:border-neutral-700 dark:bg-neutral-950" />
        </template>
      </div>

      <div class="flex items-center gap-2">
        <button
          type="button"
          @click="exportReportCsv"
          class="inline-flex items-center gap-1.5 rounded-lg border border-neutral-300 px-3.5 py-2 text-xs font-semibold hover:bg-neutral-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
        >
          <Download class="h-3.5 w-3.5" />
          <span>{{ t('app.exportCsv') }}</span>
        </button>
        <button
          type="button"
          @click="printReport"
          class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-950 px-3.5 py-2 text-xs font-semibold text-amber-400 dark:bg-amber-400 dark:text-neutral-950"
        >
          <Printer class="h-3.5 w-3.5" />
          <span>{{ t('app.printReport') }}</span>
        </button>
      </div>
    </div>

    <div class="rounded-xl border border-neutral-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900">
      <div class="mb-4 flex items-center justify-between">
        <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">
          {{ tenantStore.branding.companyName }} · {{ reportCategory.toUpperCase() }} ({{ period }})
        </h2>
        <span class="text-xs font-semibold text-neutral-700 dark:text-neutral-200">{{ dateFrom }} → {{ dateTo }}</span>
      </div>
      <LineChart :labels="chartLabels" :datasets="chartDatasets" />
    </div>

    <DataTable :columns="columns" :rows="filteredRows">
      <template #cell-reference="{ row }">
        <div class="font-mono font-bold text-neutral-950 dark:text-white">{{ row.reference }}</div>
        <div class="text-xs font-medium text-neutral-700 dark:text-neutral-300">{{ formatDateTime(row.createdAt) }}</div>
      </template>
      <template #cell-driverName="{ row }">
        {{ row.driverName || '—' }}
      </template>
      <template #cell-distanceKm="{ row }">
        {{ row.distanceKm }} km
      </template>
      <template #cell-fareAmount="{ row }">
        {{ formatCurrency(row.fareAmount, row.currency) }}
      </template>
      <template #cell-commissionAmount="{ row }">
        {{ formatCurrency(row.commissionAmount, row.currency) }}
      </template>
    </DataTable>
  </div>
</template>
