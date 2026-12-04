<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Navigation, Phone, Search, UserPlus } from 'lucide-vue-next';
import DispatchMap from '@/components/maps/DispatchMap.vue';
import StatusLabel from '@/components/ui/StatusLabel.vue';
import { MEKELLE_LANDMARKS } from '@/services/api/mockDatabase';
import { driverService } from '@/services/drivers/driverService';
import { realtimeService } from '@/services/notifications/realtimeService';
import { passengerService } from '@/services/passengers/passengerService';
import { rideService } from '@/services/rides/rideService';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/tenant';
import { useToastStore } from '@/stores/toast';
import type { Driver, GeoPoint, Passenger, Ride } from '@/types';
import {
  calculateDistanceKm,
  calculateFareFromConfig,
  estimateDurationMin,
  formatCurrency,
  formatShortTime,
} from '@/utils/formatters';

const { t } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const drivers = ref<Driver[]>([]);
const passengers = ref<Passenger[]>([]);
const rides = ref<Ride[]>([]);

const passengerSearch = ref('');
const selectedPassenger = ref<Passenger | null>(null);
const newPassengerName = ref('');
const newPassengerPhone = ref('');

const pickupIndex = ref(0);
const destinationIndex = ref(3);
const paymentMethod = ref<Ride['paymentMethod']>('cash');
const selectedDriverId = ref<string | null>(null);
const selectedBookingId = ref<string | null>(null);
const driverSearch = ref('');

const pickupPoint = computed<GeoPoint>(() => MEKELLE_LANDMARKS[pickupIndex.value] || MEKELLE_LANDMARKS[0]);
const destinationPoint = computed<GeoPoint>(() => MEKELLE_LANDMARKS[destinationIndex.value] || MEKELLE_LANDMARKS[1]);

const tripDistanceKm = computed(() => calculateDistanceKm(pickupPoint.value, destinationPoint.value));
const tripDurationMin = computed(() => estimateDurationMin(tripDistanceKm.value));
const fareQuote = computed(() =>
  calculateFareFromConfig(tripDistanceKm.value, tripDurationMin.value, tenantStore.fareConfig)
);

const matchingPassengers = computed(() => {
  const q = passengerSearch.value.trim().toLowerCase();
  if (!q) return passengers.value.slice(0, 4);
  return passengers.value.filter(
    (p) => p.name.toLowerCase().includes(q) || p.phone.replace(/\s+/g, '').includes(q.replace(/\s+/g, ''))
  );
});

const nearbyDrivers = computed(() => {
  const q = driverSearch.value.trim().toLowerCase();
  return drivers.value
    .filter((d) => d.verificationStatus === 'approved')
    .filter((d) => !q || d.name.toLowerCase().includes(q) || d.plateNumber.toLowerCase().includes(q))
    .map((d) => ({
      ...d,
      distanceFromPickup: calculateDistanceKm(d.location, pickupPoint.value),
    }))
    .sort((a, b) => {
      if (a.availability === 'online' && b.availability !== 'online') return -1;
      if (a.availability !== 'online' && b.availability === 'online') return 1;
      return a.distanceFromPickup - b.distanceFromPickup;
    });
});

const activeQueue = computed(() =>
  rides.value.filter((r) => !['completed', 'cancelled'].includes(r.status))
);

const selectedBooking = computed(() =>
  rides.value.find((r) => r.id === selectedBookingId.value) || activeQueue.value[0] || null
);

async function loadDispatchData(): Promise<void> {
  const cid = tenantStore.activeCompanyId;
  const [drv, pas, rds] = await Promise.all([
    driverService.list(cid),
    passengerService.list(cid),
    rideService.list(cid),
  ]);
  drivers.value = drv;
  passengers.value = pas;
  rides.value = rds;
  if (!selectedPassenger.value && pas.length) {
    selectedPassenger.value = pas[0];
  }
}

async function handleQuickRegisterPassenger(): Promise<void> {
  if (!newPassengerName.value.trim() || !newPassengerPhone.value.trim()) return;
  const created = await passengerService.create(tenantStore.activeCompanyId, {
    name: newPassengerName.value.trim(),
    phone: newPassengerPhone.value.trim(),
  });
  passengers.value.unshift(created);
  selectedPassenger.value = created;
  newPassengerName.value = '';
  newPassengerPhone.value = '';
  toastStore.push({ title: created.name, description: 'Passenger registered', variant: 'success' });
}

async function handleCreateBooking(): Promise<void> {
  if (!selectedPassenger.value) return;
  const chosenDriver = drivers.value.find((d) => d.id === selectedDriverId.value && d.availability === 'online');
  const created = await rideService.createDispatchBooking(tenantStore.activeCompanyId, tenantStore.fareConfig, {
    passengerId: selectedPassenger.value.id,
    passengerName: selectedPassenger.value.name,
    passengerPhone: selectedPassenger.value.phone,
    pickup: pickupPoint.value,
    destination: destinationPoint.value,
    paymentMethod: paymentMethod.value,
    source: 'dispatcher',
    actorName: `${authStore.user?.name || 'Dispatcher'} (Dispatcher)`,
    driverId: chosenDriver?.id,
    driverName: chosenDriver?.name,
    driverPhone: chosenDriver?.phone,
    driverPlate: chosenDriver?.plateNumber,
  });
  rides.value.unshift(created);
  selectedBookingId.value = created.id;
  toastStore.push({
    title: created.reference,
    description: chosenDriver ? `Dispatched to ${chosenDriver.name}` : 'Added to dispatch search queue',
    variant: 'success',
  });
}

async function handleAssignToActive(driver: Driver): Promise<void> {
  selectedDriverId.value = driver.id;
  if (!selectedBooking.value) return;
  const updated = await rideService.assignDriver(
    selectedBooking.value.id,
    { id: driver.id, name: driver.name, phone: driver.phone, plateNumber: driver.plateNumber },
    `${authStore.user?.name || 'Dispatcher'} (Dispatcher)`
  );
  const idx = rides.value.findIndex((r) => r.id === updated.id);
  if (idx !== -1) rides.value[idx] = updated;
  toastStore.push({
    title: updated.reference,
    description: `${t('dispatch.assignDriver')}: ${driver.name}`,
    variant: 'success',
  });
}

async function handleCancelBooking(rideId: string): Promise<void> {
  const updated = await rideService.updateStatus(
    rideId,
    'cancelled',
    `${authStore.user?.name || 'Dispatcher'} (Dispatcher)`,
    'Cancelled from dispatch console'
  );
  const idx = rides.value.findIndex((r) => r.id === updated.id);
  if (idx !== -1) rides.value[idx] = updated;
  toastStore.push({ title: updated.reference, description: t('statuses.cancelled'), variant: 'warning' });
}

let unbindAssigned: (() => void) | null = null;
onMounted(() => {
  void loadDispatchData();
  unbindAssigned = realtimeService.on('ride:assigned', () => {
    void loadDispatchData();
  });
});

onBeforeUnmount(() => {
  unbindAssigned?.();
});

watch(() => tenantStore.activeCompanyId, loadDispatchData);
</script>

<template>
  <div class="space-y-4">
    <!-- Top Dispatch Statistics Bar -->
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
      <div class="rounded-xl border border-neutral-200 bg-white px-4 py-3 dark:border-neutral-800 dark:bg-neutral-900">
        <div class="text-xs font-semibold text-neutral-700 dark:text-neutral-200">{{ t('admin.onlineDrivers') }}</div>
        <div class="mt-1 font-display text-lg font-bold tabular-nums text-emerald-800 dark:text-emerald-300">
          {{ drivers.filter((d) => d.availability === 'online').length }}
        </div>
      </div>
      <div class="rounded-xl border border-neutral-200 bg-white px-4 py-3 dark:border-neutral-800 dark:bg-neutral-900">
        <div class="text-xs font-semibold text-neutral-700 dark:text-neutral-200">{{ t('dispatch.activeBookings') }}</div>
        <div class="mt-1 font-display text-lg font-bold tabular-nums text-amber-800 dark:text-amber-300">
          {{ activeQueue.length }}
        </div>
      </div>
      <div class="rounded-xl border border-neutral-200 bg-white px-4 py-3 dark:border-neutral-800 dark:bg-neutral-900">
        <div class="text-xs font-semibold text-neutral-700 dark:text-neutral-200">{{ t('statuses.searching') }}</div>
        <div class="mt-1 font-display text-lg font-bold tabular-nums text-neutral-950 dark:text-white">
          {{ activeQueue.filter((r) => r.status === 'searching' || r.status === 'pending').length }}
        </div>
      </div>
      <div class="rounded-xl border border-neutral-200 bg-white px-4 py-3 dark:border-neutral-800 dark:bg-neutral-900">
        <div class="text-xs font-semibold text-neutral-700 dark:text-neutral-200">Ably Dispatch Channel</div>
        <div class="mt-1 text-xs font-bold text-neutral-950 dark:text-white truncate">
          {{ realtimeService.getConnectionInfo().channelPrefix }}:dispatch
        </div>
      </div>
    </div>

    <!-- 3-Column Dispatch Workspace -->
    <div class="grid gap-4 xl:grid-cols-12 xl:items-stretch">
      <!-- Left: Booking & Active Queue Panel -->
      <div class="space-y-4 xl:col-span-4">
        <div class="rounded-xl border border-neutral-200 bg-white p-4 dark:border-neutral-800 dark:bg-neutral-900">
          <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('dispatch.newBooking') }}</h2>

          <!-- Passenger Search -->
          <div class="mt-3 space-y-2">
            <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">
              {{ t('dispatch.passengerLookup') }}
            </label>
            <div class="relative">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-neutral-700 dark:text-neutral-300" />
              <input
                v-model="passengerSearch"
                type="text"
                :placeholder="t('callCenter.lookupPlaceholder')"
                class="w-full rounded-lg border border-neutral-300 bg-neutral-50 py-2 pl-9 pr-3 text-xs text-neutral-950 placeholder:text-neutral-600 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white dark:placeholder:text-neutral-300"
              />
            </div>
            <div class="flex flex-wrap gap-1.5">
              <button
                v-for="p in matchingPassengers"
                :key="p.id"
                type="button"
                @click="selectedPassenger = p"
                class="rounded-md border px-2.5 py-1 text-xs transition-colors"
                :class="
                  selectedPassenger?.id === p.id
                    ? 'border-amber-500 bg-amber-50 font-semibold text-neutral-950 dark:bg-amber-950/40 dark:text-amber-300'
                    : 'border-neutral-200 text-neutral-700 hover:bg-neutral-50 dark:border-neutral-700 dark:text-neutral-300'
                "
              >
                {{ p.name }} · {{ p.phone }}
              </button>
            </div>
          </div>

          <!-- Quick Register Passenger -->
          <details class="mt-3 rounded-lg border border-neutral-200 p-2.5 text-xs dark:border-neutral-800">
            <summary class="flex cursor-pointer items-center gap-1.5 font-medium text-neutral-700 dark:text-neutral-300">
              <UserPlus class="h-3.5 w-3.5" />
              <span>{{ t('callCenter.registerPassenger') }}</span>
            </summary>
            <div class="mt-2.5 space-y-2">
              <input
                v-model="newPassengerName"
                type="text"
                :placeholder="t('dispatch.passengerName')"
                class="w-full rounded border border-neutral-200 bg-neutral-50 px-2.5 py-1.5 text-xs dark:border-neutral-700 dark:bg-neutral-950"
              />
              <input
                v-model="newPassengerPhone"
                type="tel"
                :placeholder="t('dispatch.passengerPhone')"
                class="w-full rounded border border-neutral-200 bg-neutral-50 px-2.5 py-1.5 text-xs dark:border-neutral-700 dark:bg-neutral-950"
              />
              <button
                type="button"
                @click="handleQuickRegisterPassenger"
                class="w-full rounded bg-neutral-900 py-1.5 text-xs font-semibold text-amber-400 dark:bg-amber-400 dark:text-neutral-950"
              >
                {{ t('app.create') }}
              </button>
            </div>
          </details>

          <!-- Pickup & Destination -->
          <div class="mt-3 space-y-2.5">
            <div>
              <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">{{ t('dispatch.pickupLocation') }}</label>
              <select
                v-model.number="pickupIndex"
                class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
              >
                <option v-for="(lm, idx) in MEKELLE_LANDMARKS" :key="lm.address" :value="idx">
                  {{ lm.address }}
                </option>
              </select>
            </div>
            <div>
              <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">{{ t('dispatch.destinationLocation') }}</label>
              <select
                v-model.number="destinationIndex"
                class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
              >
                <option v-for="(lm, idx) in MEKELLE_LANDMARKS" :key="lm.address" :value="idx">
                  {{ lm.address }}
                </option>
              </select>
            </div>
            <div>
              <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">{{ t('rides.paymentMethod') }}</label>
              <select
                v-model="paymentMethod"
                class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
              >
                <option value="cash">Cash</option>
                <option value="telebirr">Telebirr</option>
                <option value="cbe_birr">CBE Birr</option>
                <option value="wallet">Wallet</option>
              </select>
            </div>
          </div>

          <!-- Fare Quote Strip -->
          <div class="mt-4 grid grid-cols-3 gap-2 border-t border-neutral-200 pt-3 text-xs dark:border-neutral-800">
            <div>
              <div class="font-medium text-neutral-700 dark:text-neutral-300">{{ t('dispatch.distance') }}</div>
              <div class="font-bold text-neutral-950 dark:text-white tabular-nums">{{ tripDistanceKm }} {{ t('app.km') }}</div>
            </div>
            <div>
              <div class="font-medium text-neutral-700 dark:text-neutral-300">{{ t('dispatch.duration') }}</div>
              <div class="font-bold text-neutral-950 dark:text-white tabular-nums">{{ tripDurationMin }} {{ t('app.min') }}</div>
            </div>
            <div>
              <div class="font-medium text-neutral-700 dark:text-neutral-300">{{ t('dispatch.farePreview') }}</div>
              <div class="font-bold text-amber-800 dark:text-amber-300 tabular-nums">
                {{ formatCurrency(fareQuote.fareAmount, tenantStore.branding.currency) }}
              </div>
            </div>
          </div>

          <button
            type="button"
            @click="handleCreateBooking"
            class="mt-4 w-full rounded-lg bg-neutral-950 py-2.5 text-xs font-bold text-amber-300 hover:bg-neutral-800 dark:bg-amber-400 dark:text-neutral-950 dark:hover:bg-amber-300"
          >
            {{ t('dispatch.createBooking') }}
          </button>
        </div>

        <!-- Active Bookings Queue -->
        <div class="rounded-xl border border-neutral-200 bg-white p-4 dark:border-neutral-800 dark:bg-neutral-900">
          <h3 class="font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('dispatch.activeBookings') }}</h3>
          <div class="mt-3 max-h-72 space-y-2.5 overflow-y-auto overscroll-contain pr-1">
            <div
              v-for="ride in activeQueue"
              :key="ride.id"
              @click="selectedBookingId = ride.id"
              class="cursor-pointer rounded-lg border p-3 text-xs transition-colors"
              :class="
                selectedBooking?.id === ride.id
                  ? 'border-amber-500 bg-amber-50/60 dark:bg-amber-950/30'
                  : 'border-neutral-200 hover:bg-neutral-50 dark:border-neutral-800 dark:hover:bg-neutral-800/50'
              "
            >
              <div class="flex items-center justify-between gap-2">
                <span class="font-bold text-neutral-950 dark:text-white">{{ ride.reference }}</span>
                <StatusLabel :status="ride.status" />
              </div>
              <div class="mt-1 font-semibold text-neutral-900 dark:text-neutral-100">{{ ride.passengerName }}</div>
              <div class="mt-0.5 truncate font-medium text-neutral-700 dark:text-neutral-300">
                {{ ride.pickup.address }} → {{ ride.destination.address }}
              </div>
              <div class="mt-2 flex items-center justify-between">
                <span class="font-medium text-neutral-700 dark:text-neutral-300">
                  {{ ride.driverName ? `${ride.driverName} (${ride.driverPlate})` : t('statuses.searching') }}
                </span>
                <button
                  type="button"
                  @click.stop="handleCancelBooking(ride.id)"
                  class="font-semibold text-red-700 hover:underline dark:text-red-300"
                >
                  {{ t('app.cancel') }}
                </button>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Center: Large Interactive Map -->
      <div class="xl:col-span-5 flex flex-col">
        <DispatchMap
          :drivers="drivers"
          :selected-driver-id="selectedDriverId"
          :pickup="selectedBooking ? selectedBooking.pickup : pickupPoint"
          :destination="selectedBooking ? selectedBooking.destination : destinationPoint"
          @select-driver="(d) => (selectedDriverId = d.id)"
        />
      </div>

      <!-- Right: Available Drivers Ordered by Proximity -->
      <div class="flex flex-col rounded-xl border border-neutral-200 bg-white p-4 xl:col-span-3 dark:border-neutral-800 dark:bg-neutral-900">
        <div class="flex items-center justify-between gap-2">
          <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('dispatch.availableDrivers') }}</h2>
        </div>

        <div class="relative mt-3">
          <Search class="pointer-events-none absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-neutral-700 dark:text-neutral-300" />
          <input
            v-model="driverSearch"
            type="text"
            :placeholder="t('app.search')"
            class="w-full rounded-lg border border-neutral-300 bg-neutral-50 py-1.5 pl-8 pr-3 text-xs text-neutral-950 placeholder:text-neutral-600 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white dark:placeholder:text-neutral-300"
          />
        </div>

        <div class="mt-3 max-h-[600px] space-y-2.5 overflow-y-auto overscroll-contain pr-1">
          <div
            v-for="drv in nearbyDrivers"
            :key="drv.id"
            @click="selectedDriverId = drv.id"
            class="cursor-pointer rounded-lg border p-3 text-xs transition-colors"
            :class="
              selectedDriverId === drv.id
                ? 'border-amber-500 bg-amber-50/60 dark:bg-amber-950/30'
                : 'border-neutral-200 hover:bg-neutral-50 dark:border-neutral-800 dark:hover:bg-neutral-800/50'
            "
          >
            <div class="flex items-start gap-2.5">
              <img
                v-if="drv.avatarUrl"
                :src="drv.avatarUrl"
                :alt="drv.name"
                referrerPolicy="no-referrer"
                class="h-9 w-9 shrink-0 rounded-full object-cover border border-neutral-300 dark:border-neutral-700"
              />
              <div
                v-else
                class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-neutral-900 text-[11px] font-bold text-amber-300"
              >
                {{ drv.name.slice(0, 2).toUpperCase() }}
              </div>
              <div class="min-w-0 flex-1">
                <div class="flex items-center justify-between gap-1">
                  <span class="truncate font-bold text-neutral-950 dark:text-white">{{ drv.name }}</span>
                  <StatusLabel :status="drv.availability" />
                </div>
                <div class="mt-0.5 font-medium text-neutral-800 dark:text-neutral-200">{{ drv.vehicleModel }} · {{ drv.plateNumber }}</div>
                <div class="mt-1 flex items-center gap-2 text-[11px] font-medium text-neutral-700 dark:text-neutral-300 tabular-nums">
                  <span class="inline-flex items-center gap-1"><Navigation class="h-3 w-3" />{{ drv.distanceFromPickup }} km {{ t('dispatch.away') }}</span>
                  <span>·</span>
                  <span>{{ t('dispatch.lastUpdated') }} {{ formatShortTime(drv.lastLocationAt) }}</span>
                </div>
                <div class="mt-2 flex items-center justify-between gap-2">
                  <span class="inline-flex items-center gap-1 text-[11px] font-medium text-neutral-800 dark:text-neutral-200">
                    <Phone class="h-3 w-3" />{{ drv.phone }}
                  </span>
                  <button
                    v-if="selectedBooking"
                    type="button"
                    @click.stop="handleAssignToActive(drv)"
                    class="rounded-md bg-neutral-950 px-2.5 py-1 text-[11px] font-bold text-amber-300 hover:bg-neutral-800 dark:bg-amber-400 dark:text-neutral-950"
                  >
                    {{ selectedBooking.driverId ? t('dispatch.reassignDriver') : t('dispatch.assignDriver') }}
                  </button>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
