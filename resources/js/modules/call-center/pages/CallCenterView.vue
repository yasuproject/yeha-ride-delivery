<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import {
  ArrowUpDown,
  Banknote,
  Car,
  CheckCircle2,
  CreditCard,
  Crosshair,
  Loader2,
  Maximize2,
  Phone,
  RefreshCw,
  RotateCcw,
  UserCheck,
  UserPlus,
  Wallet,
  X,
} from 'lucide-vue-next';
import LeafletMap from '@/components/maps/LeafletMap.vue';
import StatusLabel from '@/components/common/StatusLabel.vue';
import LocationAutocomplete from '@/modules/call-center/components/LocationAutocomplete.vue';
import FareBreakdownCard from '@/modules/call-center/components/FareBreakdownCard.vue';
import LiveDriversPanel from '@/modules/call-center/components/LiveDriversPanel.vue';
import {
  callCenterService,
  normalizeEthiopianPhone,
  splitFullName,
} from '@/modules/call-center/services/callCenterService';
import { realtimeService } from '@/services/realtime';
import { useTenantStore } from '@/stores/app';
import { useToastStore } from '@/stores/toast';
import { formatCurrency, formatShortTime } from '@/utils/formatters';

const { t } = useI18n();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const mapRef = ref(null);
const phoneInputRef = ref(null);
const phoneBoxRef = ref(null);

// Booking form state (Phone Number FIRST -> First Name -> Last Name -> Pickup -> Drop-off)
const form = reactive({
  phone: '',
  firstName: '',
  lastName: '',
  pickup: null,
  destination: null,
  category: '',
  paymentMethod: 'cash',
  driverId: '',
  notes: '',
});

const formErrors = reactive({
  phone: '',
  firstName: '',
  pickup: '',
  destination: '',
});

const clientRequestId = ref(newRequestId());
const submitting = ref(false);
const lastBooking = ref(null);

// Passenger lookup state
const passengerMatches = ref([]);
const passengerDropdownOpen = ref(false);
const passengerSearching = ref(false);
const matchedPassenger = ref(null);
let passengerTimer = null;
let passengerSeq = 0;

// Route & Fare calculation state
const fareCategories = ref([]);
const routeEstimate = ref(null);
const fareBreakdown = ref(null);
const calculating = ref(false);
let calcSeq = 0;

// Map interaction state
const mapSelectionMode = ref(null); // 'pickup' | 'dropoff' | null

// Fleet & Recent bookings state
const drivers = ref([]);
const recentRides = ref([]);
const loadingFleet = ref(false);
const loadingRides = ref(false);
const lastSyncedAt = ref(null);
const rightTab = ref('drivers'); // 'drivers' | 'bookings'
const bookingsFilter = ref('call_center'); // 'call_center' | 'all'
const cancellingRideId = ref(null);

let pollTimer = null;
let unsubPresence = null;
let unsubDispatch = null;

function newRequestId() {
  return `cc_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`;
}

// Computed helpers
const normalizedPhone = computed(() => normalizeEthiopianPhone(form.phone));

const onlineDriversCount = computed(() =>
  drivers.value.filter(
    (d) =>
      !(d.onTrip || d.availability === 'on_trip' || d.status === 'on_trip') &&
      (d.isOnline || d.availability === 'online' || d.status === 'online')
  ).length
);

const onTripDriversCount = computed(() =>
  drivers.value.filter((d) => d.onTrip || d.availability === 'on_trip' || d.status === 'on_trip').length
);

const offlineDriversCount = computed(() =>
  Math.max(0, drivers.value.length - onlineDriversCount.value - onTripDriversCount.value)
);

const mapDrivers = computed(() =>
  drivers.value
    .map((d) => {
      const lat = Number(d.location?.lat ?? d.lat);
      const lng = Number(d.location?.lng ?? d.lng);
      const isOnTrip = Boolean(d.onTrip || d.availability === 'on_trip' || d.status === 'on_trip');
      const isOnline = !isOnTrip && Boolean(d.isOnline || d.availability === 'online' || d.status === 'online');
      if (!isOnline && !isOnTrip) return null;
      if (!Number.isFinite(lat) || !Number.isFinite(lng) || (lat === 0 && lng === 0)) return null;
      return {
        id: d.id,
        name: d.name,
        plateNumber: d.plateNumber,
        lat,
        lng,
        onTrip: isOnTrip,
        online: isOnline,
      };
    })
    .filter(Boolean)
);

const onlineAssignableDrivers = computed(() =>
  drivers.value.filter(
    (d) =>
      !(d.onTrip || d.availability === 'on_trip' || d.status === 'on_trip') &&
      (d.isOnline || d.availability === 'online' || d.status === 'online')
  )
);

const selectedDriver = computed(() =>
  drivers.value.find((d) => String(d.id) === String(form.driverId)) || null
);

const activeCurrency = computed(
  () => fareBreakdown.value?.currency || tenantStore.fareConfig?.currency || 'ETB'
);

const canBook = computed(() => {
  return Boolean(
    normalizedPhone.value &&
      (form.firstName.trim() || form.lastName.trim()) &&
      form.pickup &&
      form.destination &&
      !calculating.value &&
      !submitting.value
  );
});

const displayedRides = computed(() => {
  if (bookingsFilter.value === 'call_center') {
    return recentRides.value.filter((r) => r.source === 'call_center');
  }
  return recentRides.value;
});

const realtimeConnected = computed(() => realtimeService.getConnectionInfo().connected);

const paymentOptions = [
  { key: 'cash', label: 'Cash', icon: Banknote },
  { key: 'wallet', label: 'Wallet', icon: Wallet },
  { key: 'card', label: 'Card', icon: CreditCard },
];

// --- Passenger phone lookup ---
function handlePhoneInput() {
  formErrors.phone = '';
  const digits = form.phone.replace(/\D+/g, '');

  // If operator changes phone away from matched passenger, unlink it
  if (matchedPassenger.value && normalizeEthiopianPhone(form.phone) !== matchedPassenger.value.phone) {
    matchedPassenger.value = null;
  }

  clearTimeout(passengerTimer);
  if (digits.length < 3) {
    passengerMatches.value = [];
    passengerDropdownOpen.value = false;
    return;
  }

  passengerTimer = setTimeout(async () => {
    const seq = ++passengerSeq;
    passengerSearching.value = true;
    try {
      const list = await callCenterService.lookupPassengers(form.phone.trim());
      if (seq !== passengerSeq) return;
      passengerMatches.value = list;
      passengerDropdownOpen.value = list.length > 0;

      // Exact normalized phone match -> auto-fill first & last name immediately
      const norm = normalizeEthiopianPhone(form.phone);
      if (norm) {
        const exact = list.find((p) => normalizeEthiopianPhone(p.phone) === norm);
        if (exact) {
          applyPassenger(exact, true);
        }
      }
    } catch {
      if (seq === passengerSeq) passengerMatches.value = [];
    } finally {
      if (seq === passengerSeq) passengerSearching.value = false;
    }
  }, 240);
}

function applyPassenger(passenger, keepDropdownClosed = true) {
  matchedPassenger.value = passenger;
  form.phone = passenger.phone || form.phone;
  const { firstName, lastName } = splitFullName(passenger.name);
  form.firstName = firstName;
  form.lastName = lastName;
  formErrors.phone = '';
  formErrors.firstName = '';
  if (keepDropdownClosed) {
    passengerDropdownOpen.value = false;
  }
}

function onDocumentMouseDown(event) {
  if (phoneBoxRef.value && !phoneBoxRef.value.contains(event.target)) {
    passengerDropdownOpen.value = false;
  }
}

// --- Route & Fare Calculation ---
async function recalculateFare() {
  if (!form.pickup || !form.destination) {
    routeEstimate.value = null;
    fareBreakdown.value = null;
    return;
  }

  const seq = ++calcSeq;
  calculating.value = true;
  try {
    const route = await callCenterService.estimateRoute(form.pickup, form.destination);
    if (seq !== calcSeq) return;
    routeEstimate.value = route;

    const categoryObj = fareCategories.value.find((c) => c.category === form.category) || tenantStore.fareConfig;
    const fare = await callCenterService.estimateFare(
      route.distanceKm,
      route.durationMin,
      form.category || undefined,
      categoryObj
    );
    if (seq !== calcSeq) return;
    fareBreakdown.value = fare;
  } catch (err) {
    if (seq !== calcSeq) return;
    toastStore.push({
      title: 'Calculation failed',
      description: err?.message || 'Could not calculate distance and fare.',
      variant: 'error',
    });
  } finally {
    if (seq === calcSeq) calculating.value = false;
  }
}

function swapLocations() {
  const prevPickup = form.pickup;
  form.pickup = form.destination;
  form.destination = prevPickup;
}

// --- Map picking & dragging ---
function togglePickMode(mode) {
  mapSelectionMode.value = mapSelectionMode.value === mode ? null : mode;
}

async function setPointFromCoords(target, lat, lng) {
  const fallbackName = `Pinned (${lat.toFixed(4)}, ${lng.toFixed(4)})`;
  const point = {
    name: fallbackName,
    address: fallbackName,
    lat,
    lng,
    placeId: null,
  };

  if (target === 'pickup') {
    form.pickup = point;
    formErrors.pickup = '';
  } else {
    form.destination = point;
    formErrors.destination = '';
  }

  // Enrich with free OpenStreetMap Nominatim label asynchronously
  const label = await callCenterService.reverseGeocodeFree(lat, lng);
  if (label) {
    const current = target === 'pickup' ? form.pickup : form.destination;
    if (current && current.lat === lat && current.lng === lng) {
      current.name = label;
      current.address = label;
    }
  }
}

async function handleMapClick({ lat, lng }) {
  if (mapSelectionMode.value) {
    const mode = mapSelectionMode.value;
    mapSelectionMode.value = null;
    await setPointFromCoords(mode, lat, lng);
    return;
  }
  // Smart convenience: if pickup isn't set yet, click sets pickup; else if drop-off isn't set, click sets drop-off
  if (!form.pickup) {
    await setPointFromCoords('pickup', lat, lng);
  } else if (!form.destination) {
    await setPointFromCoords('dropoff', lat, lng);
  }
}

async function handleMovePickup({ lat, lng }) {
  await setPointFromCoords('pickup', lat, lng);
}

async function handleMoveDestination({ lat, lng }) {
  await setPointFromCoords('dropoff', lat, lng);
}

function assignDriver(driver) {
  if (String(form.driverId) === String(driver.id)) {
    form.driverId = '';
    return;
  }
  form.driverId = driver.id;
  toastStore.push({
    title: 'Driver selected',
    description: `${driver.name}${driver.plateNumber ? ` (${driver.plateNumber})` : ''} will be assigned on booking.`,
    variant: 'info',
  });
}

function handleMapDriverClick(driver) {
  if (driver.onTrip) {
    toastStore.push({
      title: `${driver.name} is on a trip`,
      description: 'Choose an online (green) driver to assign to a new booking.',
      variant: 'warning',
    });
    return;
  }
  assignDriver(driver);
}

function focusDriverOnMap(driver) {
  const lat = Number(driver.location?.lat ?? driver.lat);
  const lng = Number(driver.location?.lng ?? driver.lng);
  if (Number.isFinite(lat) && Number.isFinite(lng)) {
    mapRef.value?.focusPoint(lat, lng, 15);
  }
}

// --- Booking Submission ---
function validateForm() {
  formErrors.phone = '';
  formErrors.firstName = '';
  formErrors.pickup = '';
  formErrors.destination = '';

  let valid = true;
  if (!normalizedPhone.value) {
    formErrors.phone = 'Enter a valid Ethiopian mobile number (09..., 07... or +251...).';
    valid = false;
  }
  if (!form.firstName.trim() && !form.lastName.trim()) {
    formErrors.firstName = 'Enter the passenger first name.';
    valid = false;
  }
  if (!form.pickup) {
    formErrors.pickup = 'Choose a pickup location.';
    valid = false;
  }
  if (!form.destination) {
    formErrors.destination = 'Choose a drop-off location.';
    valid = false;
  }
  return valid;
}

async function handleBookNow() {
  if (!validateForm()) return;

  submitting.value = true;
  try {
    const res = await callCenterService.createBooking({
      clientRequestId: clientRequestId.value,
      phone: normalizedPhone.value,
      firstName: form.firstName.trim(),
      lastName: form.lastName.trim(),
      pickup: form.pickup,
      destination: form.destination,
      distanceKm: routeEstimate.value?.distanceKm,
      durationMin: routeEstimate.value?.durationMin,
      category: form.category || undefined,
      driverId: form.driverId || undefined,
      paymentMethod: form.paymentMethod,
      notes: form.notes.trim() || undefined,
    });

    const ride = res.data;
    lastBooking.value = ride;
    recentRides.value = [ride, ...recentRides.value.filter((r) => r.id !== ride.id)];
    rightTab.value = 'bookings';

    toastStore.push({
      title: `Booking created: ${ride.reference}`,
      description: ride.driverName
        ? `Assigned to ${ride.driverName} · ${formatCurrency(ride.fareAmount, ride.currency)}`
        : `Pending driver assignment · ${formatCurrency(ride.fareAmount, ride.currency)}`,
      variant: 'success',
    });

    resetForm(false);
    await loadDrivers();
  } catch (err) {
    toastStore.push({
      title: 'Booking failed',
      description: err?.message || 'Could not create the booking. Please check inputs and try again.',
      variant: 'error',
    });
  } finally {
    submitting.value = false;
  }
}

function resetForm(clearReceipt = true) {
  form.phone = '';
  form.firstName = '';
  form.lastName = '';
  form.pickup = null;
  form.destination = null;
  form.driverId = '';
  form.notes = '';
  form.paymentMethod = 'cash';
  formErrors.phone = '';
  formErrors.firstName = '';
  formErrors.pickup = '';
  formErrors.destination = '';
  matchedPassenger.value = null;
  passengerMatches.value = [];
  passengerDropdownOpen.value = false;
  routeEstimate.value = null;
  fareBreakdown.value = null;
  mapSelectionMode.value = null;
  clientRequestId.value = newRequestId();
  if (clearReceipt) lastBooking.value = null;
  phoneInputRef.value?.focus();
}

async function cancelRide(ride) {
  if (cancellingRideId.value) return;
  cancellingRideId.value = ride.id;
  try {
    const updated = await callCenterService.updateRideStatus(ride.id, 'cancelled', 'Cancelled by call center');
    const idx = recentRides.value.findIndex((r) => r.id === updated.id);
    if (idx !== -1) recentRides.value[idx] = updated;
    toastStore.push({
      title: `${updated.reference} cancelled`,
      description: 'Ride status updated.',
      variant: 'warning',
    });
  } catch (err) {
    toastStore.push({
      title: 'Cancel failed',
      description: err?.message || 'Could not cancel ride.',
      variant: 'error',
    });
  } finally {
    cancellingRideId.value = null;
  }
}

// --- Data loading & Live Sync ---
async function loadFareCategories() {
  try {
    const list = await callCenterService.getFareCategories();
    fareCategories.value = list;
    if (!form.category && list.length > 0) {
      const standard = list.find((c) => c.category === 'ride_standard') || list[0];
      form.category = standard.category;
    }
  } catch {
    // Falls back to tenantStore.fareConfig gracefully
  }
}

async function loadDrivers() {
  loadingFleet.value = true;
  try {
    drivers.value = await callCenterService.listDrivers();
    lastSyncedAt.value = new Date().toISOString();
  } catch {
    // Keep last known snapshot
  } finally {
    loadingFleet.value = false;
  }
}

async function loadRecentRides() {
  loadingRides.value = true;
  try {
    recentRides.value = await callCenterService.listRecentRides(30);
  } catch {
    // Keep last known snapshot
  } finally {
    loadingRides.value = false;
  }
}

async function refreshAll() {
  await Promise.all([loadDrivers(), loadRecentRides()]);
}

function handleVisibilityChange() {
  if (document.visibilityState === 'visible') {
    refreshAll();
  }
}

watch(
  () => [form.pickup, form.destination, form.category],
  () => recalculateFare(),
  { deep: true }
);

onMounted(async () => {
  phoneInputRef.value?.focus();
  document.addEventListener('mousedown', onDocumentMouseDown);
  document.addEventListener('visibilitychange', handleVisibilityChange);

  await Promise.all([loadFareCategories(), loadDrivers(), loadRecentRides()]);

  unsubPresence = realtimeService.on('driver:presence', (payload) => {
    const id = payload?.driverId || payload?.id;
    if (!id) {
      loadDrivers();
      return;
    }
    const idx = drivers.value.findIndex((d) => String(d.id) === String(id));
    if (idx !== -1) {
      const prev = drivers.value[idx];
      drivers.value[idx] = {
        ...prev,
        ...payload,
        location: payload.onTrip ? null : payload.location ?? prev.location,
      };
    } else {
      loadDrivers();
    }
    lastSyncedAt.value = new Date().toISOString();
  });

  unsubDispatch = realtimeService.on('dispatch:update', () => {
    loadRecentRides();
    loadDrivers();
  });

  pollTimer = setInterval(() => {
    if (document.visibilityState === 'visible') {
      loadDrivers();
      loadRecentRides();
    }
  }, 20000);
});

onBeforeUnmount(() => {
  clearTimeout(passengerTimer);
  clearInterval(pollTimer);
  unsubPresence?.();
  unsubDispatch?.();
  document.removeEventListener('mousedown', onDocumentMouseDown);
  document.removeEventListener('visibilitychange', handleVisibilityChange);
});
</script>

<template>
  <div class="space-y-4">
    <!-- Top Live Status Header -->
    <div class="flex flex-col gap-3 rounded-xl border border-neutral-200 bg-white p-4 sm:flex-row sm:items-center sm:justify-between dark:border-neutral-800 dark:bg-neutral-900">
      <div>
        <h1 class="font-display text-lg font-bold tracking-tight text-neutral-950 dark:text-white">
          {{ t('callCenter.title') }}
        </h1>
        <p class="text-xs text-neutral-600 dark:text-neutral-400">
          {{ t('callCenter.subtitle') }}
        </p>
      </div>

      <!-- Live Online / On Trip / Offline Status Pills -->
      <div class="flex flex-wrap items-center gap-2">
        <div
          class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-bold text-emerald-800 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-300 tabular-nums"
          title="Drivers currently online and available for booking"
        >
          <span class="relative flex h-2 w-2" aria-hidden="true">
            <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-500 opacity-60" />
            <span class="relative inline-flex h-2 w-2 rounded-full bg-emerald-600" />
          </span>
          <span>Online: {{ onlineDriversCount }}</span>
        </div>

        <div
          class="inline-flex items-center gap-1.5 rounded-lg border border-amber-200 bg-amber-50 px-3 py-1.5 text-xs font-bold text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300 tabular-nums"
          title="Drivers currently on an active trip"
        >
          <span class="h-2 w-2 rounded-full bg-amber-500" aria-hidden="true" />
          <span>On Trip: {{ onTripDriversCount }}</span>
        </div>

        <div
          class="inline-flex items-center gap-1.5 rounded-lg border border-neutral-200 bg-neutral-100 px-3 py-1.5 text-xs font-semibold text-neutral-700 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-300 tabular-nums"
        >
          <span class="h-2 w-2 rounded-full bg-neutral-400" aria-hidden="true" />
          <span>Offline: {{ offlineDriversCount }}</span>
        </div>

        <button
          type="button"
          class="inline-flex items-center gap-1.5 rounded-lg border border-neutral-200 bg-white px-3 py-1.5 text-xs font-semibold text-neutral-800 transition-colors hover:bg-neutral-100 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200 dark:hover:bg-neutral-700"
          :disabled="loadingFleet"
          @click="refreshAll"
        >
          <RefreshCw class="h-3.5 w-3.5" :class="{ 'animate-spin': loadingFleet }" />
          <span class="hidden sm:inline">{{ realtimeConnected ? 'Live' : 'Refresh' }}</span>
        </button>
      </div>
    </div>

    <!-- Main Operator Workstation: Form Left | Map + Live Drivers Right -->
    <div class="grid gap-4 lg:grid-cols-12">
      <!-- LEFT COLUMN: Booking Form (Phone First -> First/Last Name -> Pickup -> Drop-off -> Calculations -> Book Now) -->
      <section
        class="flex flex-col gap-4 rounded-xl border border-neutral-200 bg-white p-4 sm:p-5 lg:col-span-5 xl:col-span-4 dark:border-neutral-800 dark:bg-neutral-900"
        aria-label="New call center booking"
      >
        <!-- Confirmation Receipt Banner -->
        <div
          v-if="lastBooking"
          class="rounded-xl border border-emerald-300 bg-emerald-50 p-3.5 text-xs dark:border-emerald-500/40 dark:bg-emerald-500/10"
          role="status"
        >
          <div class="flex items-start justify-between gap-2">
            <div class="flex items-start gap-2">
              <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0 text-emerald-700 dark:text-emerald-400" />
              <div>
                <p class="font-bold text-emerald-950 dark:text-emerald-200">
                  Booked · <span class="font-mono">{{ lastBooking.reference }}</span>
                </p>
                <p class="mt-0.5 text-emerald-800 dark:text-emerald-300">
                  {{ lastBooking.passengerName }} · {{ formatCurrency(lastBooking.fareAmount, lastBooking.currency) }}
                </p>
                <p class="mt-0.5 text-[11px] text-emerald-700 dark:text-emerald-400">
                  {{ lastBooking.driverName ? `Assigned to ${lastBooking.driverName}` : 'Pending driver assignment' }}
                </p>
              </div>
            </div>
            <button
              type="button"
              class="rounded p-0.5 text-emerald-700 hover:bg-emerald-100 dark:text-emerald-300 dark:hover:bg-emerald-500/20"
              aria-label="Dismiss booking confirmation"
              @click="lastBooking = null"
            >
              <X class="h-4 w-4" />
            </button>
          </div>
        </div>

        <form class="space-y-4" @submit.prevent="handleBookNow" novalidate>
          <!-- 1. PHONE NUMBER FIRST -->
          <div ref="phoneBoxRef" class="relative">
            <div class="mb-1 flex items-center justify-between gap-2">
              <label for="cc-phone" class="flex items-center gap-1.5 text-xs font-bold text-neutral-900 dark:text-white">
                <Phone class="h-3.5 w-3.5 text-amber-600 dark:text-amber-400" />
                <span>Phone Number</span>
                <span class="text-red-500">*</span>
              </label>

              <span
                v-if="matchedPassenger"
                class="inline-flex items-center gap-1 rounded bg-emerald-100 px-1.5 py-0.5 text-[10px] font-bold text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300"
              >
                <UserCheck class="h-3 w-3" />
                Returning ({{ matchedPassenger.totalRides || 0 }})
              </span>
              <span
                v-else-if="normalizedPhone"
                class="inline-flex items-center gap-1 rounded bg-neutral-100 px-1.5 py-0.5 text-[10px] font-semibold text-neutral-700 dark:bg-neutral-800 dark:text-neutral-300"
              >
                <UserPlus class="h-3 w-3" />
                New caller
              </span>
            </div>

            <div class="relative">
              <input
                id="cc-phone"
                ref="phoneInputRef"
                v-model="form.phone"
                type="tel"
                inputmode="tel"
                placeholder="0912 345 678 or +251..."
                autocomplete="off"
                class="w-full rounded-lg border bg-white py-2.5 pl-3 pr-9 font-mono text-sm font-semibold text-neutral-950 transition-colors focus:outline-none focus:ring-2 dark:bg-neutral-950 dark:text-white tabular-nums"
                :class="formErrors.phone
                  ? 'border-red-500 focus:border-red-500 focus:ring-red-500/20'
                  : normalizedPhone
                    ? 'border-emerald-500 focus:border-emerald-500 focus:ring-emerald-500/20'
                    : 'border-neutral-300 focus:border-amber-500 focus:ring-amber-500/20 dark:border-neutral-700'"
                @input="handlePhoneInput"
                @focus="passengerMatches.length > 0 && (passengerDropdownOpen = true)"
              />
              <div class="absolute inset-y-0 right-2.5 flex items-center">
                <Loader2 v-if="passengerSearching" class="h-4 w-4 animate-spin text-neutral-400" />
                <CheckCircle2 v-else-if="normalizedPhone" class="h-4 w-4 text-emerald-600 dark:text-emerald-400" />
              </div>
            </div>

            <p v-if="formErrors.phone" class="mt-1 text-[11px] font-medium text-red-600 dark:text-red-400">
              {{ formErrors.phone }}
            </p>
            <p v-else-if="normalizedPhone && form.phone.trim() !== normalizedPhone" class="mt-1 font-mono text-[11px] text-neutral-500 dark:text-neutral-400">
              Saved as {{ normalizedPhone }}
            </p>

            <!-- Returning Passenger Lookup Dropdown -->
            <ul
              v-if="passengerDropdownOpen && passengerMatches.length > 0"
              role="listbox"
              aria-label="Matching passengers"
              class="absolute left-0 right-0 z-50 mt-1 max-h-56 overflow-y-auto rounded-lg border border-neutral-200 bg-white py-1 shadow-lg dark:border-neutral-700 dark:bg-neutral-900"
            >
              <li
                v-for="p in passengerMatches"
                :key="p.id"
                role="option"
                class="flex cursor-pointer items-center justify-between gap-2 px-3 py-2 text-xs hover:bg-amber-50 dark:hover:bg-amber-500/15"
                @mousedown.prevent="applyPassenger(p)"
              >
                <div class="min-w-0">
                  <div class="truncate font-bold text-neutral-950 dark:text-white">{{ p.name }}</div>
                  <div class="font-mono text-[11px] text-neutral-600 dark:text-neutral-400 tabular-nums">{{ p.phone }}</div>
                </div>
                <span class="shrink-0 rounded bg-neutral-100 px-1.5 py-0.5 text-[10px] font-semibold text-neutral-700 dark:bg-neutral-800 dark:text-neutral-300 tabular-nums">
                  {{ p.totalRides || 0 }} rides
                </span>
              </li>
            </ul>
          </div>

          <!-- 2. FIRST NAME & LAST NAME -->
          <div class="grid grid-cols-2 gap-2.5">
            <div>
              <label for="cc-first-name" class="mb-1 block text-xs font-semibold text-neutral-800 dark:text-neutral-200">
                First Name <span class="text-red-500">*</span>
              </label>
              <input
                id="cc-first-name"
                v-model="form.firstName"
                type="text"
                placeholder="e.g. Abel"
                autocomplete="given-name"
                class="w-full rounded-lg border bg-white px-3 py-2.5 text-sm font-medium text-neutral-950 focus:outline-none focus:ring-2 dark:bg-neutral-950 dark:text-white"
                :class="formErrors.firstName
                  ? 'border-red-500 focus:border-red-500 focus:ring-red-500/20'
                  : 'border-neutral-300 focus:border-amber-500 focus:ring-amber-500/20 dark:border-neutral-700'"
                @input="formErrors.firstName = ''"
              />
              <p v-if="formErrors.firstName" class="mt-1 text-[11px] font-medium text-red-600 dark:text-red-400">
                {{ formErrors.firstName }}
              </p>
            </div>

            <div>
              <label for="cc-last-name" class="mb-1 block text-xs font-semibold text-neutral-800 dark:text-neutral-200">
                Last Name
              </label>
              <input
                id="cc-last-name"
                v-model="form.lastName"
                type="text"
                placeholder="e.g. Tekle"
                autocomplete="family-name"
                class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2.5 text-sm font-medium text-neutral-950 focus:border-amber-500 focus:outline-none focus:ring-2 focus:ring-amber-500/20 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
              />
            </div>
          </div>

          <!-- 3. PICKUP & DROP-OFF -->
          <div class="space-y-2 rounded-xl border border-neutral-200 bg-neutral-50/70 p-3 dark:border-neutral-800 dark:bg-neutral-950/50">
            <LocationAutocomplete
              id="cc-pickup"
              v-model="form.pickup"
              label="Pick-up"
              badge="P"
              tone="emerald"
              placeholder="Search pickup or click Map"
              :picking-on-map="mapSelectionMode === 'pickup'"
              :error="formErrors.pickup"
              @update:model-value="formErrors.pickup = ''"
              @pick-map="togglePickMode('pickup')"
            />

            <div class="flex items-center justify-end">
              <button
                type="button"
                class="inline-flex items-center gap-1 rounded-md border border-neutral-200 bg-white px-2 py-0.5 text-[11px] font-semibold text-neutral-700 hover:bg-neutral-100 hover:text-neutral-950 disabled:opacity-40 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-300 dark:hover:bg-neutral-800"
                :disabled="!form.pickup && !form.destination"
                @click="swapLocations"
              >
                <ArrowUpDown class="h-3 w-3" />
                Swap
              </button>
            </div>

            <LocationAutocomplete
              id="cc-dropoff"
              v-model="form.destination"
              label="Drop-off"
              badge="D"
              tone="red"
              placeholder="Search drop-off or click Map"
              :picking-on-map="mapSelectionMode === 'dropoff'"
              :near="form.pickup"
              :error="formErrors.destination"
              @update:model-value="formErrors.destination = ''"
              @pick-map="togglePickMode('dropoff')"
            />
          </div>

          <!-- 4. VEHICLE CATEGORY (when multiple active) & PAYMENT METHOD -->
          <div class="grid gap-2.5" :class="fareCategories.length > 1 ? 'sm:grid-cols-2' : 'grid-cols-1'">
            <div v-if="fareCategories.length > 1">
              <label for="cc-category" class="mb-1 block text-xs font-semibold text-neutral-800 dark:text-neutral-200">
                Ride Category
              </label>
              <select
                id="cc-category"
                v-model="form.category"
                class="w-full rounded-lg border border-neutral-300 bg-white px-2.5 py-2 text-xs font-semibold text-neutral-950 focus:border-amber-500 focus:outline-none focus:ring-2 focus:ring-amber-500/20 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
              >
                <option v-for="cat in fareCategories" :key="cat.category" :value="cat.category">
                  {{ cat.label }} ({{ Number(cat.perKm).toFixed(0) }}/km)
                </option>
              </select>
            </div>

            <div>
              <span class="mb-1 block text-xs font-semibold text-neutral-800 dark:text-neutral-200">
                Payment Method
              </span>
              <div class="grid grid-cols-3 gap-1 rounded-lg bg-neutral-100 p-1 dark:bg-neutral-800" role="radiogroup" aria-label="Payment method">
                <button
                  v-for="opt in paymentOptions"
                  :key="opt.key"
                  type="button"
                  role="radio"
                  :aria-checked="form.paymentMethod === opt.key"
                  class="inline-flex items-center justify-center gap-1 rounded-md py-1.5 text-xs font-semibold transition-colors"
                  :class="form.paymentMethod === opt.key
                    ? 'bg-white text-neutral-950 shadow-xs dark:bg-neutral-900 dark:text-white'
                    : 'text-neutral-600 hover:text-neutral-950 dark:text-neutral-300 dark:hover:text-white'"
                  @click="form.paymentMethod = opt.key"
                >
                  <component :is="opt.icon" class="h-3.5 w-3.5" />
                  <span>{{ opt.label }}</span>
                </button>
              </div>
            </div>
          </div>

          <!-- 5. DISTANCE, DURATION, PRICE & CALCULATION BREAKDOWN -->
          <FareBreakdownCard
            :route="routeEstimate"
            :fare="fareBreakdown"
            :loading="calculating"
            :currency="activeCurrency"
          />

          <!-- 6. OPTIONAL DRIVER ASSIGNMENT & NOTES -->
          <div class="space-y-2.5">
            <div>
              <label for="cc-driver" class="mb-1 flex items-center justify-between text-xs font-semibold text-neutral-800 dark:text-neutral-200">
                <span>Assign Online Driver (Optional)</span>
                <span class="text-[11px] font-medium text-emerald-700 dark:text-emerald-400 tabular-nums">
                  {{ onlineAssignableDrivers.length }} online
                </span>
              </label>
              <select
                id="cc-driver"
                v-model="form.driverId"
                class="w-full rounded-lg border border-neutral-300 bg-white px-2.5 py-2 text-xs font-medium text-neutral-950 focus:border-amber-500 focus:outline-none focus:ring-2 focus:ring-amber-500/20 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
              >
                <option value="">Unassigned (Pending dispatch)</option>
                <option v-for="drv in onlineAssignableDrivers" :key="drv.id" :value="drv.id">
                  {{ drv.name }} · {{ drv.plateNumber || 'No plate' }} (Online)
                </option>
              </select>
              <p v-if="selectedDriver" class="mt-1 text-[11px] text-neutral-500 dark:text-neutral-400">
                {{ selectedDriver.vehicleModel }} · {{ selectedDriver.phone }}
              </p>
            </div>

            <div>
              <label for="cc-notes" class="mb-1 block text-xs font-semibold text-neutral-800 dark:text-neutral-200">
                Note for Driver (Optional)
              </label>
              <input
                id="cc-notes"
                v-model="form.notes"
                type="text"
                maxlength="500"
                placeholder="Landmark, gate color, caller instructions…"
                class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-xs text-neutral-950 focus:border-amber-500 focus:outline-none focus:ring-2 focus:ring-amber-500/20 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
              />
            </div>
          </div>

          <!-- 7. BOOK NOW & RESET ACTIONS -->
          <div class="flex items-center gap-2 pt-1">
            <button
              type="submit"
              class="inline-flex flex-1 items-center justify-center gap-2 rounded-xl bg-neutral-950 px-4 py-3 text-sm font-bold text-amber-400 transition-colors hover:bg-neutral-800 focus:outline-none focus:ring-2 focus:ring-amber-500 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-amber-400 dark:text-neutral-950 dark:hover:bg-amber-300"
              :disabled="!canBook"
            >
              <Loader2 v-if="submitting" class="h-4 w-4 animate-spin" />
              <CheckCircle2 v-else class="h-4 w-4" />
              <span>
                {{ submitting ? 'Booking…' : 'Book Now' }}
              </span>
              <span v-if="fareBreakdown && !submitting" class="font-mono text-xs opacity-90 tabular-nums">
                · {{ formatCurrency(fareBreakdown.fareAmount, activeCurrency) }}
              </span>
            </button>

            <button
              type="button"
              class="inline-flex items-center justify-center rounded-xl border border-neutral-300 bg-white px-3.5 py-3 text-neutral-700 transition-colors hover:bg-neutral-100 hover:text-neutral-950 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200 dark:hover:bg-neutral-700"
              title="Clear booking form"
              aria-label="Clear booking form"
              @click="resetForm(true)"
            >
              <RotateCcw class="h-4 w-4" />
            </button>
          </div>
        </form>
      </section>

      <!-- RIGHT COLUMN: Free OpenStreetMap + Online/On Trip Fleet & Recent Bookings -->
      <div class="flex flex-col gap-4 lg:col-span-7 xl:col-span-8">
        <!-- Free Map Card -->
        <section class="relative h-[340px] sm:h-[420px] xl:h-[460px]" aria-label="Free OpenStreetMap fleet and route view">
          <LeafletMap
            ref="mapRef"
            :pickup="form.pickup"
            :destination="form.destination"
            :drivers="mapDrivers"
            :selection-mode="mapSelectionMode"
            :draggable-pins="true"
            :selected-driver-id="form.driverId"
            @select-location="handleMapClick"
            @move-pickup="handleMovePickup"
            @move-destination="handleMoveDestination"
            @select-driver="handleMapDriverClick"
          >
            <template #overlay>
              <!-- Picking mode helper banner -->
              <div
                v-if="mapSelectionMode"
                class="absolute left-1/2 top-3 z-[999] flex -translate-x-1/2 items-center gap-2 rounded-full border px-3.5 py-1.5 text-xs font-bold shadow-md"
                :class="mapSelectionMode === 'dropoff'
                  ? 'border-red-500 bg-red-600 text-white'
                  : 'border-emerald-500 bg-emerald-600 text-white'"
              >
                <span>Click map to set {{ mapSelectionMode === 'dropoff' ? 'Drop-off (D)' : 'Pick-up (P)' }}</span>
                <button
                  type="button"
                  class="rounded-full bg-white/20 p-0.5 hover:bg-white/30"
                  aria-label="Cancel map selection"
                  @click.stop="mapSelectionMode = null"
                >
                  <X class="h-3 w-3" />
                </button>
              </div>

              <!-- Floating map controls -->
              <div class="absolute right-3 top-3 z-[999] flex flex-col gap-1.5">
                <button
                  type="button"
                  class="inline-flex items-center gap-1 rounded-lg border border-neutral-200 bg-white/95 px-2.5 py-1.5 text-[11px] font-bold text-neutral-900 shadow-xs backdrop-blur-xs hover:bg-white dark:border-neutral-700 dark:bg-neutral-900/95 dark:text-white"
                  title="Recenter map on Mekelle"
                  @click.stop="mapRef?.recenter()"
                >
                  <Crosshair class="h-3.5 w-3.5" />
                  <span class="hidden sm:inline">Mekelle</span>
                </button>

                <button
                  v-if="form.pickup || form.destination"
                  type="button"
                  class="inline-flex items-center gap-1 rounded-lg border border-neutral-200 bg-white/95 px-2.5 py-1.5 text-[11px] font-bold text-neutral-900 shadow-xs backdrop-blur-xs hover:bg-white dark:border-neutral-700 dark:bg-neutral-900/95 dark:text-white"
                  title="Fit route in view"
                  @click.stop="mapRef?.fitRoute()"
                >
                  <Maximize2 class="h-3.5 w-3.5" />
                  <span class="hidden sm:inline">Fit route</span>
                </button>
              </div>

              <!-- Compact Free Map Legend -->
              <div class="pointer-events-none absolute bottom-3 left-3 z-[999] flex flex-wrap items-center gap-x-3 gap-y-1 rounded-lg border border-neutral-200/90 bg-white/95 px-2.5 py-1.5 text-[10px] font-semibold text-neutral-800 shadow-xs backdrop-blur-xs dark:border-neutral-700 dark:bg-neutral-900/95 dark:text-neutral-200">
                <span class="inline-flex items-center gap-1">
                  <span class="inline-flex h-3.5 w-3.5 items-center justify-center rounded-full bg-emerald-600 text-[8px] font-bold text-white">P</span>
                  Pick-up
                </span>
                <span class="inline-flex items-center gap-1">
                  <span class="inline-flex h-3.5 w-3.5 items-center justify-center rounded-full bg-red-600 text-[8px] font-bold text-white">D</span>
                  Drop-off
                </span>
                <span class="inline-flex items-center gap-1">
                  <span class="h-2.5 w-2.5 rounded-full bg-emerald-500 ring-2 ring-emerald-500/30" />
                  Online ({{ onlineDriversCount }})
                </span>
                <span class="inline-flex items-center gap-1">
                  <span class="h-2.5 w-2.5 rounded-full bg-amber-500 ring-2 ring-amber-500/30" />
                  On Trip ({{ onTripDriversCount }})
                </span>
              </div>
            </template>
          </LeafletMap>
        </section>

        <!-- Bottom Tabbed Panel: Live Drivers (Online / On Trip) & Recent Call Center Bookings -->
        <section class="rounded-xl border border-neutral-200 bg-white p-4 dark:border-neutral-800 dark:bg-neutral-900">
          <div class="mb-3 flex flex-wrap items-center justify-between gap-2 border-b border-neutral-200 pb-2.5 dark:border-neutral-800">
            <div class="flex items-center gap-1" role="tablist" aria-label="Call center monitoring tabs">
              <button
                type="button"
                role="tab"
                :aria-selected="rightTab === 'drivers'"
                class="inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-bold transition-colors"
                :class="rightTab === 'drivers'
                  ? 'bg-neutral-950 text-white dark:bg-white dark:text-neutral-950'
                  : 'text-neutral-600 hover:bg-neutral-100 dark:text-neutral-300 dark:hover:bg-neutral-800'"
                @click="rightTab = 'drivers'"
              >
                <Car class="h-3.5 w-3.5" />
                <span>Live Fleet</span>
                <span class="font-mono text-[11px] opacity-80 tabular-nums">
                  {{ onlineDriversCount + onTripDriversCount }}
                </span>
              </button>

              <button
                type="button"
                role="tab"
                :aria-selected="rightTab === 'bookings'"
                class="inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-bold transition-colors"
                :class="rightTab === 'bookings'
                  ? 'bg-neutral-950 text-white dark:bg-white dark:text-neutral-950'
                  : 'text-neutral-600 hover:bg-neutral-100 dark:text-neutral-300 dark:hover:bg-neutral-800'"
                @click="rightTab = 'bookings'"
              >
                <Phone class="h-3.5 w-3.5" />
                <span>Recent Bookings</span>
                <span class="font-mono text-[11px] opacity-80 tabular-nums">
                  {{ recentRides.length }}
                </span>
              </button>
            </div>

            <span v-if="lastSyncedAt" class="text-[11px] text-neutral-500 dark:text-neutral-400 tabular-nums">
              Updated {{ formatShortTime(lastSyncedAt) }}
            </span>
          </div>

          <!-- Live Fleet Tab (Online & On Trip) -->
          <LiveDriversPanel
            v-if="rightTab === 'drivers'"
            :drivers="drivers"
            :pickup="form.pickup"
            :selected-driver-id="form.driverId"
            :loading="loadingFleet"
            @assign="assignDriver"
            @focus-driver="focusDriverOnMap"
          />

          <!-- Recent Bookings Tab -->
          <div v-else class="space-y-3">
            <div class="flex items-center gap-1 rounded-lg bg-neutral-100 p-1 w-fit dark:bg-neutral-800">
              <button
                type="button"
                class="rounded-md px-2.5 py-1 text-xs font-semibold"
                :class="bookingsFilter === 'call_center'
                  ? 'bg-white text-neutral-950 shadow-xs dark:bg-neutral-900 dark:text-white'
                  : 'text-neutral-600 hover:text-neutral-950 dark:text-neutral-300'"
                @click="bookingsFilter = 'call_center'"
              >
                Call Center
              </button>
              <button
                type="button"
                class="rounded-md px-2.5 py-1 text-xs font-semibold"
                :class="bookingsFilter === 'all'
                  ? 'bg-white text-neutral-950 shadow-xs dark:bg-neutral-900 dark:text-white'
                  : 'text-neutral-600 hover:text-neutral-950 dark:text-neutral-300'"
                @click="bookingsFilter = 'all'"
              >
                All Rides
              </button>
            </div>

            <div v-if="loadingRides && displayedRides.length === 0" class="space-y-2">
              <div v-for="i in 3" :key="i" class="h-14 animate-pulse rounded-lg bg-neutral-100 dark:bg-neutral-800" />
            </div>

            <div
              v-else-if="displayedRides.length === 0"
              class="rounded-xl border border-dashed border-neutral-300 py-8 text-center text-xs text-neutral-500 dark:border-neutral-700 dark:text-neutral-400"
            >
              No {{ bookingsFilter === 'call_center' ? 'call center ' : '' }}bookings yet.
            </div>

            <div v-else class="overflow-x-auto">
              <table class="min-w-full divide-y divide-neutral-200 text-xs dark:divide-neutral-800">
                <thead>
                  <tr class="text-left text-[10px] font-bold uppercase tracking-wider text-neutral-500 dark:text-neutral-400">
                    <th class="py-2 pr-3">Ref</th>
                    <th class="py-2 pr-3">Passenger</th>
                    <th class="py-2 pr-3">Route</th>
                    <th class="py-2 pr-3">Driver</th>
                    <th class="py-2 pr-3 text-right">Fare</th>
                    <th class="py-2 pr-3">Status</th>
                    <th class="py-2 text-right">Action</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-neutral-800/80">
                  <tr
                    v-for="ride in displayedRides"
                    :key="ride.id"
                    class="hover:bg-neutral-50 dark:hover:bg-neutral-800/40"
                  >
                    <td class="whitespace-nowrap py-2.5 pr-3">
                      <div class="font-mono font-bold text-neutral-950 dark:text-white">{{ ride.reference }}</div>
                      <div class="text-[10px] text-neutral-500 tabular-nums">{{ formatShortTime(ride.createdAt) }}</div>
                    </td>
                    <td class="whitespace-nowrap py-2.5 pr-3">
                      <div class="font-semibold text-neutral-900 dark:text-white">{{ ride.passengerName }}</div>
                      <div class="font-mono text-[10px] text-neutral-500 tabular-nums">{{ ride.passengerPhone }}</div>
                    </td>
                    <td class="max-w-[200px] py-2.5 pr-3">
                      <div class="truncate text-neutral-800 dark:text-neutral-200">
                        {{ ride.pickup?.name || '—' }} → {{ ride.destination?.name || '—' }}
                      </div>
                      <div class="font-mono text-[10px] text-neutral-500 tabular-nums">
                        {{ Number(ride.distanceKm || 0).toFixed(2) }} km · {{ Math.round(Number(ride.durationMin || 0)) }} min
                      </div>
                    </td>
                    <td class="whitespace-nowrap py-2.5 pr-3 text-neutral-700 dark:text-neutral-300">
                      {{ ride.driverName || 'Unassigned' }}
                    </td>
                    <td class="whitespace-nowrap py-2.5 pr-3 text-right font-mono font-bold text-neutral-950 dark:text-white tabular-nums">
                      {{ formatCurrency(ride.fareAmount || 0, ride.currency || activeCurrency) }}
                    </td>
                    <td class="whitespace-nowrap py-2.5 pr-3">
                      <StatusLabel :status="ride.status" />
                    </td>
                    <td class="whitespace-nowrap py-2.5 text-right">
                      <button
                        v-if="['pending', 'searching', 'driver_assigned'].includes(ride.status)"
                        type="button"
                        class="rounded border border-red-200 px-2 py-1 text-[10px] font-bold text-red-700 hover:bg-red-50 disabled:opacity-50 dark:border-red-500/30 dark:text-red-300 dark:hover:bg-red-500/10"
                        :disabled="cancellingRideId === ride.id"
                        @click="cancelRide(ride)"
                      >
                        Cancel
                      </button>
                      <span v-else class="text-[10px] text-neutral-400">—</span>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </section>
      </div>
    </div>
  </div>
</template>
