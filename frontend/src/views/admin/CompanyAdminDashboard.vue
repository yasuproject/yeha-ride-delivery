<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Car, Coins, Route, Users } from 'lucide-vue-next';
import DoughnutChart from '@/components/charts/DoughnutChart.vue';
import LineChart from '@/components/charts/LineChart.vue';
import MetricCard from '@/components/ui/MetricCard.vue';
import StatusLabel from '@/components/ui/StatusLabel.vue';
import { driverService } from '@/services/drivers/driverService';
import { passengerService } from '@/services/passengers/passengerService';
import { rideService } from '@/services/rides/rideService';
import { useTenantStore } from '@/stores/tenant';
import { useThemeStore } from '@/stores/theme';
import type { Driver, Passenger, Ride } from '@/types';
import { formatCurrency, formatDateTime, formatNumber } from '@/utils/formatters';

const { t } = useI18n();
const tenantStore = useTenantStore();
const themeStore = useThemeStore();

const drivers = ref<Driver[]>([]);
const passengers = ref<Passenger[]>([]);
const rides = ref<Ride[]>([]);

async function loadCompanyData(): Promise<void> {
  const cid = tenantStore.activeCompanyId;
  const [drv, pas, rds] = await Promise.all([
    driverService.list(cid),
    passengerService.list(cid),
    rideService.list(cid),
  ]);
  drivers.value = drv;
  passengers.value = pas;
  rides.value = rds;
}

const completedRides = computed(() => rides.value.filter((r) => r.status === 'completed'));
const activeRides = computed(() =>
  rides.value.filter((r) => ['searching', 'driver_assigned', 'accepted', 'driver_arriving', 'arrived', 'in_progress'].includes(r.status))
);
const cancelledRides = computed(() => rides.value.filter((r) => r.status === 'cancelled'));

const todayRevenue = computed(() =>
  completedRides.value.reduce((sum, r) => sum + r.fareAmount, 0) +
  activeRides.value.reduce((sum, r) => sum + r.fareAmount, 0)
);
const companyCommission = computed(() =>
  completedRides.value.reduce((sum, r) => sum + r.commissionAmount, 0)
);
const driverEarnings = computed(() =>
  completedRides.value.reduce((sum, r) => sum + r.driverEarnings, 0)
);

const onlineDriversCount = computed(() => drivers.value.filter((d) => d.availability === 'online').length);
const offlineDriversCount = computed(() => drivers.value.filter((d) => d.availability === 'offline').length);

const weeklyLabels = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
const weeklyRevenueSeries = computed(() => [
  {
    label: t('admin.todayRevenue'),
    data: [142000, 158000, 151000, 174000, 198000, 212000, 189000],
    color: '#D4AF37',
    fill: true,
  },
  {
    label: t('admin.companyCommission'),
    data: [21300, 23700, 22650, 26100, 29700, 31800, 28350],
    color: themeStore.isDark ? '#F5F5F5' : '#111111',
  },
]);

onMounted(loadCompanyData);
watch(() => tenantStore.activeCompanyId, loadCompanyData);
</script>

<template>
  <div class="space-y-6">
    <!-- Primary KPI Strip -->
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      <MetricCard
        :label="t('admin.todayRevenue')"
        :value="formatCurrency(todayRevenue, tenantStore.branding.currency)"
        :detail="`${t('admin.monthlyRevenue')}: ${formatCurrency(tenantStore.activeTenant.stats.monthlyRevenue, tenantStore.branding.currency)}`"
        accent
      >
        <template #icon><Coins class="h-4 w-4 text-amber-800 dark:text-amber-300" /></template>
      </MetricCard>

      <MetricCard
        :label="t('admin.totalRides')"
        :value="formatNumber(tenantStore.activeTenant.stats.totalRides)"
        :detail="`${activeRides.length} ${t('admin.activeRides')} · ${completedRides.length} ${t('admin.completedRides')}`"
      >
        <template #icon><Route class="h-4 w-4 text-neutral-700 dark:text-neutral-200" /></template>
      </MetricCard>

      <MetricCard
        :label="t('admin.onlineDrivers')"
        :value="`${onlineDriversCount} / ${drivers.length}`"
        :detail="`${offlineDriversCount} ${t('admin.offlineDrivers')}`"
      >
        <template #icon><Car class="h-4 w-4 text-neutral-700 dark:text-neutral-200" /></template>
      </MetricCard>

      <MetricCard
        :label="t('admin.companyCommission')"
        :value="formatCurrency(companyCommission, tenantStore.branding.currency)"
        :detail="`${t('admin.driverEarnings')}: ${formatCurrency(driverEarnings, tenantStore.branding.currency)}`"
      >
        <template #icon><Users class="h-4 w-4 text-neutral-700 dark:text-neutral-200" /></template>
      </MetricCard>
    </div>

    <!-- Charts Row -->
    <div class="grid gap-6 lg:grid-cols-12">
      <div class="rounded-xl border border-neutral-200 bg-white p-5 lg:col-span-8 dark:border-neutral-800 dark:bg-neutral-900">
        <div class="mb-4 flex items-center justify-between">
          <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('admin.revenueChart') }}</h2>
          <span class="text-xs font-semibold text-neutral-700 dark:text-neutral-200 tabular-nums">{{ tenantStore.fareConfig.commissionPercent }}% {{ t('finance.commission') }}</span>
        </div>
        <LineChart :labels="weeklyLabels" :datasets="weeklyRevenueSeries" />
      </div>

      <div class="rounded-xl border border-neutral-200 bg-white p-5 lg:col-span-4 dark:border-neutral-800 dark:bg-neutral-900">
        <h2 class="mb-4 font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('admin.rideBreakdown') }}</h2>
        <DoughnutChart
          :labels="[t('admin.completedRides'), t('admin.activeRides'), t('admin.cancelledRides')]"
          :values="[Math.max(1, completedRides.length), Math.max(1, activeRides.length), cancelledRides.length || 1]"
          :colors="['#16A34A', '#D4AF37', '#DC2626']"
        />
      </div>
    </div>

    <!-- Driver Performance & Recent Rides -->
    <div class="grid gap-6 lg:grid-cols-12">
      <div class="rounded-xl border border-neutral-200 bg-white p-5 lg:col-span-6 dark:border-neutral-800 dark:bg-neutral-900">
        <h3 class="mb-4 font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('drivers.title') }}</h3>
        <div class="divide-y divide-neutral-200 dark:divide-neutral-800">
          <div v-for="drv in drivers.slice(0, 5)" :key="drv.id" class="flex items-center justify-between py-3 text-sm">
            <div class="min-w-0">
              <div class="font-semibold text-neutral-950 dark:text-white">{{ drv.name }}</div>
              <div class="text-xs font-medium text-neutral-700 dark:text-neutral-300">{{ drv.vehicleModel }} · {{ drv.plateNumber }}</div>
            </div>
            <div class="text-right">
              <StatusLabel :status="drv.availability" />
              <div class="mt-0.5 text-xs font-semibold text-neutral-800 dark:text-neutral-200 tabular-nums">{{ formatCurrency(drv.earningsToday, tenantStore.branding.currency) }}</div>
            </div>
          </div>
        </div>
      </div>

      <div class="rounded-xl border border-neutral-200 bg-white p-5 lg:col-span-6 dark:border-neutral-800 dark:bg-neutral-900">
        <h3 class="mb-4 font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('admin.recentActivity') }}</h3>
        <div class="divide-y divide-neutral-200 dark:divide-neutral-800">
          <div v-for="ride in rides.slice(0, 5)" :key="ride.id" class="flex items-center justify-between py-3 text-sm">
            <div class="min-w-0 pr-3">
              <div class="truncate font-semibold text-neutral-950 dark:text-white">
                {{ ride.reference }} · {{ ride.passengerName }}
              </div>
              <div class="truncate text-xs font-medium text-neutral-700 dark:text-neutral-300">
                {{ ride.pickup.address }} → {{ ride.destination.address }}
              </div>
            </div>
            <div class="text-right shrink-0">
              <StatusLabel :status="ride.status" />
              <div class="mt-0.5 text-xs font-medium text-neutral-700 dark:text-neutral-300 tabular-nums">{{ formatDateTime(ride.createdAt) }}</div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
