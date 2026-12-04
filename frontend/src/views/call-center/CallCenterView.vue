<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { PhoneCall, Search, ShieldAlert, UserPlus } from 'lucide-vue-next';
import StatusLabel from '@/components/ui/StatusLabel.vue';
import { MEKELLE_LANDMARKS } from '@/services/api/mockDatabase';
import { driverService } from '@/services/drivers/driverService';
import { passengerService } from '@/services/passengers/passengerService';
import { rideService } from '@/services/rides/rideService';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/tenant';
import { useToastStore } from '@/stores/toast';
import type { Driver, Passenger, Ride } from '@/types';
import {
  calculateDistanceKm,
  calculateFareFromConfig,
  estimateDurationMin,
  formatCurrency,
  formatDateTime,
} from '@/utils/formatters';

const { t } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const passengers = ref<Passenger[]>([]);
const drivers = ref<Driver[]>([]);
const rides = ref<Ride[]>([]);

const phoneSearch = ref('');
const selectedPassenger = ref<Passenger | null>(null);
const passengerNotes = ref('');

const regForm = ref({ name: '', phone: '' });
const pickupIdx = ref(1);
const destIdx = ref(5);
const assignedDriverId = ref('');

const filteredPassengers = computed(() => {
  const q = phoneSearch.value.trim().toLowerCase();
  if (!q) return passengers.value;
  return passengers.value.filter(
    (p) => p.phone.replace(/\s+/g, '').includes(q.replace(/\s+/g, '')) || p.name.toLowerCase().includes(q)
  );
});

const onlineDrivers = computed(() =>
  drivers.value
    .filter((d) => d.availability === 'online' && d.verificationStatus === 'approved')
    .map((d) => ({
      ...d,
      distKm: calculateDistanceKm(d.location, MEKELLE_LANDMARKS[pickupIdx.value]),
    }))
    .sort((a, b) => a.distKm - b.distKm)
);

const distanceKm = computed(() =>
  calculateDistanceKm(MEKELLE_LANDMARKS[pickupIdx.value], MEKELLE_LANDMARKS[destIdx.value])
);
const durationMin = computed(() => estimateDurationMin(distanceKm.value));
const quote = computed(() =>
  calculateFareFromConfig(distanceKm.value, durationMin.value, tenantStore.fareConfig)
);

async function loadData(): Promise<void> {
  const cid = tenantStore.activeCompanyId;
  const [pas, drv, rds] = await Promise.all([
    passengerService.list(cid),
    driverService.list(cid),
    rideService.list(cid),
  ]);
  passengers.value = pas;
  drivers.value = drv;
  rides.value = rds;
  if (pas.length && !selectedPassenger.value) {
    selectPassenger(pas[0]);
  }
}

function selectPassenger(p: Passenger): void {
  selectedPassenger.value = p;
  passengerNotes.value = p.notes || '';
}

async function handleSaveNotes(): Promise<void> {
  if (!selectedPassenger.value) return;
  const updated = await passengerService.update(selectedPassenger.value.id, { notes: passengerNotes.value });
  const idx = passengers.value.findIndex((p) => p.id === updated.id);
  if (idx !== -1) passengers.value[idx] = updated;
  selectedPassenger.value = updated;
  toastStore.push({ title: updated.name, description: t('app.save'), variant: 'success' });
}

async function handleRegister(): Promise<void> {
  if (!regForm.value.name.trim() || !regForm.value.phone.trim()) return;
  const created = await passengerService.create(tenantStore.activeCompanyId, {
    name: regForm.value.name.trim(),
    phone: regForm.value.phone.trim(),
  });
  passengers.value.unshift(created);
  selectPassenger(created);
  regForm.value = { name: '', phone: '' };
  toastStore.push({ title: created.name, description: t('callCenter.registerPassenger'), variant: 'success' });
}

async function handleBookRide(): Promise<void> {
  if (!selectedPassenger.value) return;
  const drv = drivers.value.find((d) => d.id === assignedDriverId.value);
  const created = await rideService.createDispatchBooking(tenantStore.activeCompanyId, tenantStore.fareConfig, {
    passengerId: selectedPassenger.value.id,
    passengerName: selectedPassenger.value.name,
    passengerPhone: selectedPassenger.value.phone,
    pickup: MEKELLE_LANDMARKS[pickupIdx.value],
    destination: MEKELLE_LANDMARKS[destIdx.value],
    paymentMethod: 'cash',
    source: 'call_center',
    actorName: `${authStore.user?.name || 'Agent'} (Call Center)`,
    driverId: drv?.id,
    driverName: drv?.name,
    driverPhone: drv?.phone,
    driverPlate: drv?.plateNumber,
  });
  rides.value.unshift(created);
  toastStore.push({ title: created.reference, description: t('dispatch.createBooking'), variant: 'success' });
}

onMounted(loadData);
watch(() => tenantStore.activeCompanyId, loadData);
</script>

<template>
  <div class="space-y-6">
    <!-- Role Scope Notice -->
    <div class="flex items-center gap-3 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-xs font-medium text-amber-950 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
      <ShieldAlert class="h-4 w-4 shrink-0" />
      <span>{{ t('callCenter.restrictedNotice') }}</span>
    </div>

    <div class="grid gap-6 lg:grid-cols-12">
      <!-- Passenger Lookup & Notes -->
      <div class="space-y-4 lg:col-span-5">
        <div class="rounded-xl border border-neutral-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900">
          <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('dispatch.passengerLookup') }}</h2>
          <div class="relative mt-3">
            <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-700 dark:text-neutral-300" />
            <input
              v-model="phoneSearch"
              type="text"
              :placeholder="t('callCenter.lookupPlaceholder')"
              class="w-full rounded-lg border border-neutral-300 bg-neutral-50 py-2 pl-9 pr-3 text-sm text-neutral-950 placeholder:text-neutral-600 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white dark:placeholder:text-neutral-300"
            />
          </div>

          <div class="mt-3 max-h-48 divide-y divide-neutral-200 overflow-y-auto overscroll-contain pr-1 dark:divide-neutral-800">
            <button
              v-for="p in filteredPassengers"
              :key="p.id"
              type="button"
              @click="selectPassenger(p)"
              class="flex w-full items-center justify-between py-2.5 px-2 text-left text-xs text-neutral-950 hover:bg-neutral-50 dark:text-white dark:hover:bg-neutral-800/50 rounded-md"
              :class="selectedPassenger?.id === p.id ? 'bg-amber-50 dark:bg-amber-950/35 font-bold' : 'font-medium'"
            >
              <span>{{ p.name }}</span>
              <span class="tabular-nums text-neutral-700 dark:text-neutral-300">{{ p.phone }}</span>
            </button>
          </div>

          <!-- Quick Register -->
          <div class="mt-4 border-t border-neutral-200 pt-4 dark:border-neutral-800">
            <div class="flex items-center gap-1.5 text-xs font-bold text-neutral-900 dark:text-neutral-100">
              <UserPlus class="h-3.5 w-3.5" />
              <span>{{ t('callCenter.registerPassenger') }}</span>
            </div>
            <div class="mt-2 grid grid-cols-2 gap-2">
              <input
                v-model="regForm.name"
                type="text"
                :placeholder="t('dispatch.passengerName')"
                class="rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 placeholder:text-neutral-600 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white dark:placeholder:text-neutral-300"
              />
              <input
                v-model="regForm.phone"
                type="tel"
                :placeholder="t('dispatch.passengerPhone')"
                class="rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 placeholder:text-neutral-600 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white dark:placeholder:text-neutral-300"
              />
            </div>
            <button
              type="button"
              @click="handleRegister"
              class="mt-2 rounded-lg border border-neutral-300 px-3 py-1.5 text-xs font-semibold text-neutral-950 hover:bg-neutral-100 dark:border-neutral-700 dark:text-white dark:hover:bg-neutral-800"
            >
              {{ t('app.create') }}
            </button>
          </div>
        </div>

        <!-- Passenger Notes -->
        <div v-if="selectedPassenger" class="rounded-xl border border-neutral-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900">
          <h3 class="font-display text-sm font-bold text-neutral-950 dark:text-white">
            {{ t('callCenter.passengerNotes') }} · {{ selectedPassenger.name }}
          </h3>
          <textarea
            v-model="passengerNotes"
            rows="3"
            class="mt-3 w-full rounded-lg border border-neutral-300 bg-neutral-50 p-3 text-xs text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
          />
          <div class="mt-2 flex justify-end">
            <button
              type="button"
              @click="handleSaveNotes"
              class="rounded-lg bg-neutral-950 px-3.5 py-1.5 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950"
            >
              {{ t('callCenter.saveNotes') }}
            </button>
          </div>
        </div>
      </div>

      <!-- Telephone Booking Desk -->
      <div class="space-y-4 lg:col-span-7">
        <div class="rounded-xl border border-neutral-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900">
          <div class="flex items-center justify-between">
            <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('callCenter.title') }}</h2>
            <PhoneCall class="h-4 w-4 text-amber-800 dark:text-amber-300" />
          </div>

          <div class="mt-4 grid gap-4 sm:grid-cols-2">
            <div>
              <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">{{ t('dispatch.pickupLocation') }}</label>
              <select v-model.number="pickupIdx" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
                <option v-for="(lm, idx) in MEKELLE_LANDMARKS" :key="lm.address" :value="idx">{{ lm.address }}</option>
              </select>
            </div>
            <div>
              <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">{{ t('dispatch.destinationLocation') }}</label>
              <select v-model.number="destIdx" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
                <option v-for="(lm, idx) in MEKELLE_LANDMARKS" :key="lm.address" :value="idx">{{ lm.address }}</option>
              </select>
            </div>
          </div>

          <div class="mt-4">
            <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">{{ t('dispatch.availableDrivers') }}</label>
            <select v-model="assignedDriverId" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
              <option value="">Auto-Search Nearby Drivers</option>
              <option v-for="drv in onlineDrivers" :key="drv.id" :value="drv.id">
                {{ drv.name }} · {{ drv.plateNumber }} ({{ drv.distKm }} km away)
              </option>
            </select>
          </div>

          <div class="mt-4 flex flex-wrap items-center justify-between gap-4 border-t border-neutral-200 pt-4 dark:border-neutral-800">
            <div class="flex items-center gap-6 text-xs font-semibold text-neutral-900 dark:text-neutral-100 tabular-nums">
              <span>{{ distanceKm }} {{ t('app.km') }}</span>
              <span>{{ durationMin }} {{ t('app.min') }}</span>
              <span class="font-bold text-amber-800 dark:text-amber-300">
                {{ formatCurrency(quote.fareAmount, tenantStore.branding.currency) }}
              </span>
            </div>
            <button
              type="button"
              @click="handleBookRide"
              class="rounded-lg bg-neutral-950 px-5 py-2.5 text-xs font-bold text-amber-300 hover:bg-neutral-800 dark:bg-amber-400 dark:text-neutral-950"
            >
              {{ t('dispatch.createBooking') }}
            </button>
          </div>
        </div>

        <!-- Call Center Booking History -->
        <div class="rounded-xl border border-neutral-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900">
          <h3 class="font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('callCenter.bookingHistory') }}</h3>
          <div class="mt-3 divide-y divide-neutral-200 dark:divide-neutral-800">
            <div v-for="ride in rides.slice(0, 6)" :key="ride.id" class="flex items-center justify-between py-3 text-xs">
              <div>
                <div class="font-bold text-neutral-950 dark:text-white">{{ ride.reference }} · {{ ride.passengerName }}</div>
                <div class="font-medium text-neutral-700 dark:text-neutral-300">{{ ride.pickup.address }} → {{ ride.destination.address }}</div>
              </div>
              <div class="text-right">
                <StatusLabel :status="ride.status" />
                <div class="mt-0.5 font-medium text-neutral-700 dark:text-neutral-300 tabular-nums">{{ formatDateTime(ride.createdAt) }}</div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
