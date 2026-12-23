<script setup>
import { computed, ref } from 'vue';
import { Car, Check, MapPin, Navigation, Phone, Search } from 'lucide-vue-next';
import { calculateDistanceKm } from '@/utils/formatters';

const props = defineProps({
  drivers: { type: Array, default: () => [] },
  pickup: { type: Object, default: null },
  selectedDriverId: { type: [String, Number], default: '' },
  loading: { type: Boolean, default: false },
});

const emit = defineEmits(['assign', 'focus-driver']);

const filter = ref('live'); // 'live' (online + on_trip) | 'online' | 'on_trip' | 'offline' | 'all'
const search = ref('');

function isOnTrip(driver) {
  return Boolean(driver.onTrip || driver.availability === 'on_trip' || driver.status === 'on_trip');
}

function isOnline(driver) {
  return !isOnTrip(driver) && Boolean(driver.isOnline || driver.availability === 'online' || driver.status === 'online');
}

function hasCoords(driver) {
  const lat = Number(driver.location?.lat ?? driver.lat);
  const lng = Number(driver.location?.lng ?? driver.lng);
  return Number.isFinite(lat) && Number.isFinite(lng) && (lat !== 0 || lng !== 0);
}

function distanceToPickup(driver) {
  if (!props.pickup || !hasCoords(driver)) return null;
  const lat = Number(driver.location?.lat ?? driver.lat);
  const lng = Number(driver.location?.lng ?? driver.lng);
  return calculateDistanceKm(props.pickup, { lat, lng });
}

function formatLastSeen(iso) {
  if (!iso) return '—';
  const diffSec = Math.max(0, Math.floor((Date.now() - new Date(iso).getTime()) / 1000));
  if (Number.isNaN(diffSec)) return '—';
  if (diffSec < 60) return `${diffSec}s ago`;
  const mins = Math.floor(diffSec / 60);
  if (mins < 60) return `${mins}m ago`;
  return `${Math.floor(mins / 60)}h ago`;
}

const counts = computed(() => {
  let online = 0;
  let onTrip = 0;
  let offline = 0;
  for (const d of props.drivers) {
    if (isOnTrip(d)) onTrip += 1;
    else if (isOnline(d)) online += 1;
    else offline += 1;
  }
  return { online, onTrip, offline, live: online + onTrip, all: props.drivers.length };
});

const filteredDrivers = computed(() => {
  const term = search.value.trim().toLowerCase();
  const list = props.drivers
    .filter((d) => {
      if (filter.value === 'online') return isOnline(d);
      if (filter.value === 'on_trip') return isOnTrip(d);
      if (filter.value === 'offline') return !isOnline(d) && !isOnTrip(d);
      if (filter.value === 'live') return isOnline(d) || isOnTrip(d);
      return true;
    })
    .filter((d) => {
      if (!term) return true;
      return (
        String(d.name || '').toLowerCase().includes(term) ||
        String(d.phone || '').toLowerCase().includes(term) ||
        String(d.plateNumber || '').toLowerCase().includes(term) ||
        String(d.vehicleModel || '').toLowerCase().includes(term)
      );
    })
    .map((d) => ({
      ...d,
      _online: isOnline(d),
      _onTrip: isOnTrip(d),
      _hasCoords: hasCoords(d),
      _distanceKm: distanceToPickup(d),
    }));

  // Sort: Online first (closest to pickup first if pickup is set), then On Trip, then Offline
  return list.sort((a, b) => {
    const rank = (d) => (d._online ? 0 : d._onTrip ? 1 : 2);
    if (rank(a) !== rank(b)) return rank(a) - rank(b);
    if (a._distanceKm !== null && b._distanceKm !== null) return a._distanceKm - b._distanceKm;
    if (a._distanceKm !== null) return -1;
    if (b._distanceKm !== null) return 1;
    return String(a.name || '').localeCompare(String(b.name || ''));
  });
});

const filterTabs = computed(() => [
  { key: 'live', label: 'Active', count: counts.value.live },
  { key: 'online', label: 'Online', count: counts.value.online, dot: 'bg-emerald-500' },
  { key: 'on_trip', label: 'On Trip', count: counts.value.onTrip, dot: 'bg-amber-500' },
  { key: 'offline', label: 'Offline', count: counts.value.offline, dot: 'bg-neutral-400' },
]);
</script>

<template>
  <div class="space-y-3">
    <!-- Filter Bar + Search -->
    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
      <div class="flex flex-wrap items-center gap-1 rounded-lg bg-neutral-100 p-1 dark:bg-neutral-800/80" role="tablist" aria-label="Filter drivers by status">
        <button
          v-for="tab in filterTabs"
          :key="tab.key"
          type="button"
          role="tab"
          :aria-selected="filter === tab.key"
          class="inline-flex items-center gap-1.5 rounded-md px-2.5 py-1 text-xs font-semibold transition-colors"
          :class="filter === tab.key
            ? 'bg-white text-neutral-950 shadow-xs dark:bg-neutral-900 dark:text-white'
            : 'text-neutral-600 hover:text-neutral-950 dark:text-neutral-300 dark:hover:text-white'"
          @click="filter = tab.key"
        >
          <span v-if="tab.dot" class="h-1.5 w-1.5 rounded-full" :class="tab.dot" aria-hidden="true" />
          <span>{{ tab.label }}</span>
          <span class="font-mono text-[11px] opacity-75 tabular-nums">{{ tab.count }}</span>
        </button>
      </div>

      <div class="relative w-full sm:w-56">
        <Search class="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-neutral-400" />
        <input
          v-model="search"
          type="search"
          placeholder="Search driver or plate…"
          aria-label="Search drivers"
          class="w-full rounded-lg border border-neutral-200 bg-white py-1.5 pl-8 pr-3 text-xs text-neutral-950 focus:border-amber-500 focus:outline-none focus:ring-2 focus:ring-amber-500/20 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
        />
      </div>
    </div>

    <!-- Loading skeleton -->
    <div v-if="loading && drivers.length === 0" class="grid gap-2 sm:grid-cols-2" role="status" aria-busy="true">
      <div v-for="i in 4" :key="i" class="h-20 animate-pulse rounded-xl bg-neutral-100 dark:bg-neutral-800" />
    </div>

    <!-- Empty state -->
    <div
      v-else-if="filteredDrivers.length === 0"
      class="flex flex-col items-center justify-center rounded-xl border border-dashed border-neutral-300 py-8 text-center dark:border-neutral-700"
      role="status"
    >
      <Car class="h-7 w-7 text-neutral-400" />
      <p class="mt-2 text-xs font-semibold text-neutral-800 dark:text-neutral-200">
        No {{ filter === 'on_trip' ? 'on-trip' : filter === 'live' ? 'online or on-trip' : filter }} drivers right now
      </p>
      <p class="mt-0.5 text-[11px] text-neutral-500 dark:text-neutral-400">
        You can still book the ride as unassigned and assign a driver once one comes online.
      </p>
    </div>

    <!-- Driver Cards Grid -->
    <div v-else class="grid gap-2.5 sm:grid-cols-2">
      <div
        v-for="driver in filteredDrivers"
        :key="driver.id"
        class="flex flex-col justify-between rounded-xl border p-3 transition-colors"
        :class="[
          String(selectedDriverId) === String(driver.id)
            ? 'border-amber-500 bg-amber-50/60 dark:border-amber-400 dark:bg-amber-500/10'
            : 'border-neutral-200 bg-white hover:border-neutral-300 dark:border-neutral-800 dark:bg-neutral-900 dark:hover:border-neutral-700',
        ]"
      >
        <div class="flex items-start justify-between gap-2">
          <div class="min-w-0 flex-1">
            <div class="flex items-center gap-1.5">
              <span
                class="h-2 w-2 shrink-0 rounded-full"
                :class="driver._online ? 'bg-emerald-500' : driver._onTrip ? 'bg-amber-500' : 'bg-neutral-400'"
                aria-hidden="true"
              />
              <span class="truncate text-sm font-bold text-neutral-950 dark:text-white">{{ driver.name }}</span>
            </div>
            <div class="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[11px] text-neutral-600 dark:text-neutral-400">
              <span class="font-mono font-semibold text-neutral-800 dark:text-neutral-200">{{ driver.plateNumber || 'No plate' }}</span>
              <span v-if="driver.vehicleModel">· {{ driver.vehicleModel }}</span>
            </div>
          </div>

          <span
            class="shrink-0 rounded-md px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide"
            :class="driver._online
              ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300'
              : driver._onTrip
                ? 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300'
                : 'bg-neutral-100 text-neutral-600 dark:bg-neutral-800 dark:text-neutral-400'"
          >
            {{ driver._online ? 'Online' : driver._onTrip ? 'On Trip' : 'Offline' }}
          </span>
        </div>

        <!-- On-trip progress bar -->
        <div v-if="driver._onTrip" class="mt-2.5">
          <div class="mb-1 flex items-center justify-between text-[11px]">
            <span class="font-medium capitalize text-amber-800 dark:text-amber-300">
              {{ String(driver.activeTripStatus || 'in_progress').replace(/_/g, ' ') }}
            </span>
            <span class="font-mono font-semibold text-amber-800 dark:text-amber-300 tabular-nums">
              {{ Number(driver.activeTripProgressPct ?? 0) }}%
            </span>
          </div>
          <div class="h-1.5 w-full overflow-hidden rounded-full bg-amber-100 dark:bg-amber-950/60">
            <div
              class="h-full rounded-full bg-amber-500 transition-all duration-300"
              :style="{ width: `${Math.min(100, Math.max(4, Number(driver.activeTripProgressPct ?? 0)))}%` }"
            />
          </div>
          <p class="mt-1 text-[10px] text-neutral-500 dark:text-neutral-400">
            GPS hidden while on trip for passenger privacy.
          </p>
        </div>

        <!-- Metadata row -->
        <div class="mt-2.5 flex items-center justify-between gap-2 border-t border-neutral-100 pt-2 dark:border-neutral-800">
          <div class="flex flex-wrap items-center gap-x-2.5 gap-y-0.5 text-[11px] text-neutral-600 dark:text-neutral-400 tabular-nums">
            <span v-if="driver.phone" class="inline-flex items-center gap-1 font-mono">
              <Phone class="h-3 w-3" />
              {{ driver.phone }}
            </span>
            <span v-if="driver._distanceKm !== null" class="inline-flex items-center gap-1 font-semibold text-emerald-700 dark:text-emerald-400">
              <Navigation class="h-3 w-3" />
              {{ driver._distanceKm.toFixed(1) }} km
            </span>
            <span v-else class="text-neutral-400">{{ formatLastSeen(driver.lastSeenAt || driver.lastLocationAt) }}</span>
          </div>

          <div class="flex shrink-0 items-center gap-1">
            <button
              v-if="driver._hasCoords"
              type="button"
              class="inline-flex h-7 w-7 items-center justify-center rounded-md border border-neutral-200 text-neutral-600 hover:bg-neutral-100 hover:text-neutral-950 dark:border-neutral-700 dark:text-neutral-300 dark:hover:bg-neutral-800"
              :title="`Show ${driver.name} on map`"
              :aria-label="`Show ${driver.name} on map`"
              @click="emit('focus-driver', driver)"
            >
              <MapPin class="h-3.5 w-3.5" />
            </button>

            <button
              v-if="driver._online"
              type="button"
              class="inline-flex h-7 items-center gap-1 rounded-md px-2.5 text-[11px] font-bold transition-colors"
              :class="String(selectedDriverId) === String(driver.id)
                ? 'bg-neutral-950 text-amber-400 dark:bg-amber-400 dark:text-neutral-950'
                : 'bg-emerald-600 text-white hover:bg-emerald-700'"
              @click="emit('assign', driver)"
            >
              <Check v-if="String(selectedDriverId) === String(driver.id)" class="h-3 w-3" />
              <span>{{ String(selectedDriverId) === String(driver.id) ? 'Selected' : 'Assign' }}</span>
            </button>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
