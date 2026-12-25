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
  Lock,
  Maximize2,
  Pencil,
  Phone,
  RefreshCw,
  RotateCcw,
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
import { formatCurrency } from '@/utils/formatters';

const { t } = useI18n();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const mapRef = ref(null);
const phoneInputRef = ref(null);
const phoneBoxRef = ref(null);

// Booking form state (Phone Number FIRST -> First Name -> Last Name -> Pickup -> Drop-off)
const form = reactive({
  phone: '',
  phoneLocal: '',
  firstName: '',
  lastName: '',
  pickup: null,
  destination: null,
  serviceType: 'ride',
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
const bookingError = ref('');
const lastBooking = ref(null);

// Smart dispatch dialog state
const dispatchDialogOpen = ref(false);
const dispatchRide = ref(null);
const dispatchDrivers = ref([]);
const dispatchCounts = ref({ '500m': 0, '1km': 0, '3km': 0, '5km': 0, all: 0 });
const dispatchRadius = ref('all'); // '0.5','1','3','5','all'
const dispatchLoading = ref(false);
const dispatchSending = ref(false);
const dispatchError = ref('');
const dispatchAccepted = ref(null);
const dispatchStatusValue = ref('');
const acceptedDialogCountdown = ref(10);
const acceptedDialogKeepOpen = ref(false);
let acceptedDialogTimer = null;
let dispatchPollTimer = null;
let dispatchDriversTimer = null;

const dispatchEligibleDrivers = computed(() =>
  dispatchDrivers.value.filter((d) => d.canReceiveDispatch !== false && d.walletEligible !== false)
);

// Passenger lookup state
const passengerMatches = ref([]);
const passengerDropdownOpen = ref(false);
const passengerSearching = ref(false);
const matchedPassenger = ref(null);
const nameLocked = ref(false);
let passengerTimer = null;
let passengerSeq = 0;

// Route & Fare calculation state
const fareCategories = ref([]);
const routeEstimate = ref(null);
const fareBreakdown = ref(null);
const calculating = ref(false);
let calcSeq = 0;

// Fleet & Recent bookings state
const drivers = ref([]);
const loadingFleet = ref(false);
const loadingRides = ref(false);
const recentRides = ref([]);
const selectedRide = ref(null);
const showAllRecentBookings = ref(false);

let pollTimer = null;
let unsubPresence = null;
let unsubDispatch = null;

function newRequestId() {
  return `cc_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`;
}

function apiErrorMessage(err, fallback) {
  return err?.message || err?.response?.data?.message || fallback;
}

const realtimeConnected = ref(false);

function calculateDistanceKm(a, b) {
  const toRad = (v) => (v * Math.PI) / 180;
  const lat1 = Number(a?.lat);
  const lng1 = Number(a?.lng);
  const lat2 = Number(b?.lat);
  const lng2 = Number(b?.lng);
  if (![lat1, lng1, lat2, lng2].every(Number.isFinite)) return 0;
  const R = 6371;
  const dLat = toRad(lat2 - lat1);
  const dLng = toRad(lng2 - lng1);
  const s1 = Math.sin(dLat / 2);
  const s2 = Math.sin(dLng / 2);
  const c = 2 * Math.atan2(Math.sqrt(s1 * s1 + Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) * s2 * s2), Math.sqrt(1 - (s1 * s1 + Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) * s2 * s2)));
  return R * c * 1.25; // road factor
}

async function loadFareCategories() {
  try {
    const cats = await callCenterService.getFareCategories();
    fareCategories.value = Array.isArray(cats) ? cats : (cats?.data || []);
    if (!form.category && fareCategories.value.length > 0) {
      form.category = fareCategories.value[0].category || fareCategories.value[0].name || '';
    }
  } catch (err) {
    console.warn('Failed to load fare categories:', err);
    fareCategories.value = [];
  }
}

// Load drivers from API
async function loadDrivers() {
  loadingFleet.value = true;
  try {
    const list = await callCenterService.listDrivers();
    drivers.value = Array.isArray(list) ? list : (list?.data || list?.drivers || []);
  } catch (err) {
    console.error('Failed to load drivers:', err);
    drivers.value = [];
  } finally {
    loadingFleet.value = false;
  }
}

async function loadRecentRides() {
  loadingRides.value = true;
  try {
    const list = await callCenterService.listRecentRides(30);
    const rows = Array.isArray(list) ? list : (list?.data || []);
    recentRides.value = rows
      .slice()
      .sort((a, b) => String(b.createdAt || b.updatedAt || '').localeCompare(String(a.createdAt || a.updatedAt || '')));
  } catch (err) {
    console.error('Failed to load recent rides:', err);
  } finally {
    loadingRides.value = false;
  }
}

async function refreshAll() {
  await Promise.all([loadFareCategories(), loadDrivers(), loadRecentRides()]);
}

function handleVisibilityChange() {
  if (document.visibilityState === 'visible') {
    loadDrivers();
    loadRecentRides();
  }
}

function onDocumentMouseDown(event) {
  if (phoneBoxRef.value && !phoneBoxRef.value.contains(event.target)) {
    passengerDropdownOpen.value = false;
  }
}

function handlePhoneInput(event) {
  const raw = String(event?.target?.value || '').replace(/\D+/g, '').replace(/^0+/, '').slice(0, 9);
  form.phone = raw;
  form.phoneLocal = raw;
  formErrors.phone = '';
  matchedPassenger.value = null;
  passengerMatches.value = [];
  passengerDropdownOpen.value = false;
  clearTimeout(passengerTimer);
  if (raw.length < 3) return;
  passengerTimer = setTimeout(async () => {
    const seq = ++passengerSeq;
    passengerSearching.value = true;
    try {
      const matches = await callCenterService.lookupPassengers(`+251${raw}`);
      if (seq !== passengerSeq) return;
      passengerMatches.value = Array.isArray(matches) ? matches : [];
      passengerDropdownOpen.value = passengerMatches.value.length > 0;
      if (raw.length === 9) {
        const exact = passengerMatches.value.find((p) => String(p.phone || '').replace(/\D+/g, '').endsWith(raw));
        if (exact) applyPassenger(exact);
      }
    } catch (_) {
      if (seq === passengerSeq) passengerMatches.value = [];
    } finally {
      if (seq === passengerSeq) passengerSearching.value = false;
    }
  }, 250);
}

function applyPassenger(p) {
  matchedPassenger.value = p;
  form.firstName = p.firstName || splitFullName(p.name || '').firstName || '';
  form.lastName = p.lastName || splitFullName(p.name || '').lastName || '';
  const digits = String(p.phone || '').replace(/\D+/g, '');
  const local = digits.startsWith('251') ? digits.slice(3) : digits.slice(-9);
  form.phoneLocal = local;
  form.phone = local;
  nameLocked.value = true;
  passengerDropdownOpen.value = false;
}

function unlockName() {
  nameLocked.value = false;
}

function handleMapClick(location) {
  // Map picking disabled; keep handler to avoid template errors.
}

function handleMovePickup(location) {
  form.pickup = location;
}

function handleMoveDestination(location) {
  form.destination = location;
}

function resetForm(clearReceipt = false) {
  form.phone = '';
  form.phoneLocal = '';
  form.firstName = '';
  form.lastName = '';
  form.pickup = null;
  form.destination = null;
  form.serviceType = 'ride';
  form.category = fareCategories.value.find((c) => c.category === 'ride_standard')?.category || fareCategories.value[0]?.category || '';
  form.paymentMethod = 'cash';
  form.driverId = '';
  form.notes = '';
  formErrors.phone = '';
  formErrors.firstName = '';
  formErrors.pickup = '';
  formErrors.destination = '';
  bookingError.value = '';
  routeEstimate.value = null;
  fareBreakdown.value = null;
  matchedPassenger.value = null;
  passengerMatches.value = [];
  passengerDropdownOpen.value = false;
  nameLocked.value = false;
  if (clearReceipt) lastBooking.value = null;
}

function radiusKmValue() {
  if (dispatchRadius.value === 'all') return null;
  return Number(dispatchRadius.value);
}

async function loadNearbyDrivers() {
  if (!dispatchRide.value?.pickup) return;
  dispatchLoading.value = true;
  dispatchError.value = '';
  try {
    const res = await callCenterService.nearbyDrivers(dispatchRide.value.pickup, radiusKmValue());
    dispatchDrivers.value = Array.isArray(res?.data) ? res.data : [];
    dispatchCounts.value = res?.counts || dispatchCounts.value;
  } catch (err) {
    console.error('Failed to load nearby drivers:', err);
    dispatchError.value = apiErrorMessage(err, 'Failed to load nearby drivers.');
  } finally {
    dispatchLoading.value = false;
  }
}

function stopAcceptedDialogTimer() {
  if (acceptedDialogTimer) {
    clearInterval(acceptedDialogTimer);
    acceptedDialogTimer = null;
  }
}

function startAcceptedDialogCountdown() {
  stopAcceptedDialogTimer();
  acceptedDialogKeepOpen.value = false;
  acceptedDialogCountdown.value = 10;
  acceptedDialogTimer = setInterval(() => {
    if (acceptedDialogKeepOpen.value) return;
    acceptedDialogCountdown.value -= 1;
    if (acceptedDialogCountdown.value <= 0) {
      stopAcceptedDialogTimer();
      closeDispatchDialog(true);
    }
  }, 1000);
}

function stopDispatchPolling() {
  if (dispatchPollTimer) { clearInterval(dispatchPollTimer); dispatchPollTimer = null; }
  if (dispatchDriversTimer) { clearInterval(dispatchDriversTimer); dispatchDriversTimer = null; }
}

async function pollDispatchStatus() {
  if (!dispatchRide.value?.id) return;
  try {
    const res = await callCenterService.dispatchStatus(dispatchRide.value.id);
    const ride = res?.data || res?.ride || null;
    if (ride) {
      dispatchRide.value = { ...dispatchRide.value, ...ride };
      dispatchStatusValue.value = ride.status || dispatchStatusValue.value;
      if (ride.status === 'accepted' || ride.status === 'driver_assigned') {
        const known = dispatchDrivers.value.find((d) => String(d.id) === String(ride.driverId || ride.driver?.id || ''));
        dispatchAccepted.value = {
          name: ride.driverName || ride.driver?.name || known?.name || 'Driver',
          phone: ride.driverPhone || ride.driver?.phone || known?.phone || '',
          plateNumber: ride.driverPlate || ride.driver?.plateNumber || known?.plateNumber || '',
          vehicle: ride.driver?.vehicleModel || ride.driver?.vehicleType || known?.vehicleModel || known?.vehicleType || '',
          photo: ride.driver?.avatarUrl || known?.avatarUrl || known?.photo || null,
          etaMin: known?.etaMin ?? null,
        };
        stopDispatchPolling();
        if (!acceptedDialogTimer) startAcceptedDialogCountdown();
      } else if (ride.status === 'cancelled' || ride.status === 'completed') {
        stopDispatchPolling();
      }
    }
  } catch (err) {
    console.warn('Dispatch status poll failed:', err);
  }
}

function startDispatchPolling() {
  stopDispatchPolling();
  dispatchDriversTimer = setInterval(() => {
    if (document.visibilityState === 'visible' && dispatchDialogOpen.value && !dispatchAccepted.value) {
      loadNearbyDrivers();
    }
  }, 5000);
  dispatchPollTimer = setInterval(() => {
    if (document.visibilityState === 'visible' && dispatchDialogOpen.value) {
      pollDispatchStatus();
    }
  }, 3000);
}

async function openDispatchDialog(ride) {
  dispatchRide.value = ride;
  dispatchDialogOpen.value = true;
  dispatchAccepted.value = null;
  dispatchError.value = '';
  dispatchStatusValue.value = ride?.status || 'pending';
  dispatchRadius.value = 'all';
  acceptedDialogKeepOpen.value = false;
  acceptedDialogCountdown.value = 10;
  stopAcceptedDialogTimer();
  await loadNearbyDrivers();
  startDispatchPolling();
}

function closeDispatchDialog(force = false) {
  if (!force && dispatchRide.value && !dispatchAccepted.value && !['cancelled','completed','accepted'].includes(dispatchStatusValue.value)) {
    // keep dialog open during active search unless forced
  }
  dispatchDialogOpen.value = false;
  stopDispatchPolling();
  stopAcceptedDialogTimer();
}

async function sendRequestToDriver(driver) {
  if (!dispatchRide.value?.id || !driver?.id || dispatchSending.value) return;
  if (driver.walletEligible === false || driver.canReceiveDispatch === false) {
    dispatchError.value = driver.eligibilityReason === 'WALLET_INACTIVE'
      ? 'This driver wallet is inactive.'
      : 'This driver has insufficient wallet balance to accept trips.';
    return;
  }
  dispatchSending.value = true;
  dispatchError.value = '';
  try {
    await callCenterService.dispatchRide(dispatchRide.value.id, {
      driver_ids: [driver.id],
      radius_km: radiusKmValue(),
      all_eligible: false,
      timeout_seconds: 40,
    });
    dispatchStatusValue.value = 'searching';
    toastStore?.success?.(`Request sent to ${driver.name || 'driver'}.`);
    await pollDispatchStatus();
  } catch (err) {
    dispatchError.value = apiErrorMessage(err, 'Failed to send request.');
  } finally {
    dispatchSending.value = false;
  }
}

async function sendRequestToAll() {
  if (!dispatchRide.value?.id || dispatchSending.value) return;
  dispatchSending.value = true;
  dispatchError.value = '';
  try {
    await callCenterService.dispatchRide(dispatchRide.value.id, {
      driver_ids: [],
      radius_km: radiusKmValue(),
      all_eligible: true,
      timeout_seconds: 40,
    });
    dispatchStatusValue.value = 'searching';
    toastStore?.success?.('Request sent to all eligible nearby drivers.');
    await pollDispatchStatus();
  } catch (err) {
    dispatchError.value = apiErrorMessage(err, 'Failed to send requests.');
  } finally {
    dispatchSending.value = false;
  }
}

async function cancelDispatchBooking() {
  if (!dispatchRide.value?.id) return;
  const ok = window.confirm('Cancel this trip request? This will stop all pending driver requests.');
  if (!ok) return;
  try {
    await callCenterService.cancelDispatch(dispatchRide.value.id, 'Cancelled by operator');
    dispatchStatusValue.value = 'cancelled';
    stopDispatchPolling();
    toastStore?.success?.('Trip cancelled.');
    dispatchDialogOpen.value = false;
    await loadRecentRides();
  } catch (err) {
    dispatchError.value = apiErrorMessage(err, 'Failed to cancel trip.');
  }
}

async function handleBookNow() {
  // Basic validation; booking flow can be extended server-side.
  bookingError.value = '';
  formErrors.phone = normalizedPhone.value ? '' : 'Enter a valid Ethiopian phone number.';
  formErrors.firstName = (form.firstName || '').trim() ? '' : 'First name is required.';
  formErrors.pickup = form.pickup ? '' : 'Pickup is required.';
  formErrors.destination = form.destination ? '' : 'Drop-off is required.';
  const firstError = formErrors.phone || formErrors.firstName || formErrors.pickup || formErrors.destination;
  if (firstError) {
    bookingError.value = firstError;
    toastStore?.error?.(firstError);
    return;
  }

  submitting.value = true;
  try {
    const payload = {
      phone: normalizedPhone.value,
      passengerPhone: normalizedPhone.value,
      firstName: form.firstName.trim(),
      lastName: form.lastName.trim(),
      passengerFirstName: form.firstName.trim(),
      passengerLastName: form.lastName.trim(),
      pickup: form.pickup,
      destination: form.destination,
      serviceType: form.serviceType || 'ride',
      category: form.category || undefined,
      paymentMethod: form.paymentMethod || 'cash',
      notes: form.notes || undefined,
      clientRequestId: clientRequestId.value,
      distanceKm: routeEstimate.value?.distanceKm || undefined,
      durationMin: routeEstimate.value?.durationMin || undefined,
    };
    const res = await callCenterService.createBooking(payload);
    const ride = res?.data || res?.ride || res || {};
    lastBooking.value = {
      reference: ride.reference || ride.id || clientRequestId.value,
      passengerName: `${form.firstName} ${form.lastName}`.trim(),
      fareAmount: ride.fareAmount ?? fareBreakdown.value?.fareAmount ?? 0,
      currency: ride.currency || activeCurrency.value,
      driverName: ride.driverName || '',
    };
    clientRequestId.value = newRequestId();
    await loadRecentRides();
    await openDispatchDialog(ride);
    // Keep form values for context until dialog closes; reset now for next booking.
    resetForm(false);
    toastStore?.success?.('Booking created. Select drivers to send request.');
  } catch (err) {
    console.error('Booking failed:', err);
    const message = apiErrorMessage(err, 'Failed to create booking.');
    bookingError.value = message;
    toastStore?.error?.(message);
  } finally {
    submitting.value = false;
  }
}

// Computed helpers
const normalizedPhone = computed(() => {
  const digits = String(form.phoneLocal || '').replace(/\D+/g, '');
  if (!/^[79]\d{8}$/.test(digits)) return null;
  return `+251${digits}`;
});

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

function buildFareBreakdown(route, cat) {
  const dist = Math.max(0, Number(route?.distanceKm || 0));
  const dur = Math.max(1, Math.round(Number(route?.durationMin || 0)));
  const base = Number(cat?.baseFare || 0);
  const perKm = Number(cat?.perKm || 0);
  const perMin = Number(cat?.perMinute || 0);
  const distFare = Number((dist * perKm).toFixed(2));
  const timeFare = Number((dur * perMin).toFixed(2));
  const subtotal = Number((base + distFare + timeFare).toFixed(2));
  const minimumFare = Number(cat?.minimumFare || 0);
  const fareAmount = Math.max(subtotal, minimumFare);
  const commissionPercent = Number(cat?.commissionPercent || 0);
  const commissionAmount = Number(((100 - commissionPercent) / 100 * fareAmount).toFixed(2));
  const driverEarnings = Number(((commissionPercent / 100) * fareAmount).toFixed(2));
  return {
    currency: cat?.currency || 'ETB',
    category: cat?.category || 'ride_standard',
    label: cat?.label || 'Standard',
    distanceKm: Number(dist.toFixed(2)),
    durationMin: dur,
    baseFare: base,
    perKm,
    perMinute: perMin,
    distanceFare: distFare,
    timeFare,
    subtotal,
    minimumFare,
    fareAmount,
    commissionPercent,
    commissionAmount,
    driverEarnings,
    source: route?.source || 'estimate',
    approximate: Boolean(route?.approximate),
  };
}

async function recalculateRouteAndFare() {
  if (!form.pickup || !form.destination) {
    routeEstimate.value = null;
    fareBreakdown.value = null;
    calculating.value = false;
    return;
  }

  const pickup = form.pickup;
  const destination = form.destination;
  const seq = ++calcSeq;
  calculating.value = true;

  try {
    const route = await callCenterService.estimateRoute(pickup, destination);
    if (seq !== calcSeq) return;
    routeEstimate.value = route;

    const cats = fareCategories.value;
    const cat = cats.find((c) => c.category === form.category) || cats[0];
    fareBreakdown.value = cat ? buildFareBreakdown(route, cat) : null;
  } catch (err) {
    if (seq !== calcSeq) return;
    const distanceKm = Math.max(0.1, calculateDistanceKm(pickup, destination));
    const durationMin = Math.max(1, Math.round(distanceKm * 2));
    const route = {
      distanceKm: Number(distanceKm.toFixed(2)),
      durationMin,
      source: 'client_fallback',
      approximate: true,
      warning: 'Using straight-line road factor estimate.',
    };
    routeEstimate.value = route;
    const cat = fareCategories.value.find((c) => c.category === form.category) || fareCategories.value[0];
    fareBreakdown.value = cat ? buildFareBreakdown(route, cat) : {
      currency: 'ETB',
      category: form.category || 'ride_standard',
      label: 'Standard',
      distanceKm: route.distanceKm,
      durationMin,
      baseFare: 0, perKm: 0, perMinute: 0, distanceFare: 0, timeFare: 0,
      subtotal: 0, minimumFare: 0, fareAmount: 0, commissionPercent: 0, commissionAmount: 0, driverEarnings: 0,
      source: 'client_fallback', approximate: true,
    };
  } finally {
    if (seq === calcSeq) calculating.value = false;
  }
}

watch([() => form.pickup, () => form.destination, () => form.category, () => fareCategories.value.length], () => {
  recalculateRouteAndFare();
});

watch(() => dispatchRadius.value, () => {
  if (dispatchDialogOpen.value) loadNearbyDrivers();
});

watch(() => form.serviceType, (type) => {
  const map = { ride: 'ride_standard', delivery: 'delivery', carwash: 'carwash' };
  const preferred = map[type];
  const match = fareCategories.value.find((c) => c.category === preferred)
    || (type === 'ride' ? fareCategories.value.find((c) => String(c.category || '').startsWith('ride')) : null)
    || fareCategories.value[0];
  if (match) form.category = match.category;
});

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

const pendingRides = computed(() =>
  recentRides.value.filter((r) => ['pending', 'searching'].includes(String(r.status || '').toLowerCase()))
);

const recentBookings = computed(() =>
  recentRides.value.slice(0, showAllRecentBookings.value ? 20 : 5),
);

function rideStatusTone(status) {
  const s = String(status || '').toLowerCase();
  if (['pending', 'searching'].includes(s)) return 'warning';
  if (['driver_assigned', 'accepted', 'driver_arriving', 'arrived', 'in_progress'].includes(s)) return 'info';
  if (s === 'completed') return 'success';
  if (s === 'cancelled') return 'danger';
  return 'neutral';
}

function isPendingRide(ride) {
  return ['pending', 'searching'].includes(String(ride?.status || '').toLowerCase());
}

function applyRideToForm(ride) {
  if (!ride) return;
  const fullName = String(ride.passengerName || '').trim();
  const parts = fullName ? splitFullName(fullName) : { firstName: '', lastName: '' };
  const phone = String(ride.passengerPhone || '').replace(/^\+251/, '').replace(/\D+/g, '').slice(0, 9);
  form.phone = phone;
  form.phoneLocal = phone;
  form.firstName = parts.firstName || form.firstName;
  form.lastName = parts.lastName || '';
  nameLocked.value = Boolean(parts.firstName || parts.lastName);
  if (ride.pickup && Number.isFinite(Number(ride.pickup.lat)) && Number.isFinite(Number(ride.pickup.lng))) {
    form.pickup = {
      name: ride.pickup.name || 'Pickup',
      lat: Number(ride.pickup.lat),
      lng: Number(ride.pickup.lng),
      placeType: ride.pickup.placeType || '',
    };
  }
  if (ride.destination && Number.isFinite(Number(ride.destination.lat)) && Number.isFinite(Number(ride.destination.lng))) {
    form.destination = {
      name: ride.destination.name || 'Drop-off',
      lat: Number(ride.destination.lat),
      lng: Number(ride.destination.lng),
      placeType: ride.destination.placeType || '',
    };
  }
  if (ride.category) form.category = ride.category;
  if (ride.paymentMethod) form.paymentMethod = ride.paymentMethod;
  formErrors.phone = '';
  formErrors.firstName = '';
  formErrors.pickup = '';
  formErrors.destination = '';
  bookingError.value = '';
  toastStore?.success?.('Ride details loaded into the form.');
}

function openRideDetails(ride) {
  selectedRide.value = ride ? { ...ride } : null;
}

function closeRideDetails() {
  selectedRide.value = null;
}

async function openDispatchForSelectedRide() {
  if (!selectedRide.value) return;
  const ride = selectedRide.value;
  closeRideDetails();
  await openDispatchDialog(ride);
}

async function cancelSelectedRide() {
  if (!selectedRide.value?.id) return;
  const ride = selectedRide.value;
  if (!window.confirm(`Cancel booking ${ride.reference || ride.id}?`)) return;
  try {
    await callCenterService.updateRideStatus(ride.id, 'cancelled', 'Cancelled from call center');
    toastStore?.success?.('Booking cancelled.');
    closeRideDetails();
    await loadRecentRides();
  } catch (err) {
    toastStore?.error?.(apiErrorMessage(err, 'Failed to cancel booking.'));
  }
}

function formatRideTime(value) {
  if (!value) return '-';
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return '-';
  return d.toLocaleString();
}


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
  });

  unsubDispatch = realtimeService.on('dispatch:update', () => {
    loadDrivers();
    loadRecentRides();
    if (dispatchDialogOpen.value && dispatchRide.value?.id) {
      pollDispatchStatus();
      loadNearbyDrivers();
    }
  });

  pollTimer = setInterval(() => {
    if (document.visibilityState === 'visible') {
      loadDrivers();
      loadRecentRides();
    }
  }, 8000);
});

onBeforeUnmount(() => {
  clearTimeout(passengerTimer);
  clearInterval(pollTimer);
  stopDispatchPolling();
  stopAcceptedDialogTimer();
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
          <!-- 1. PHONE NUMBER (FIRST FIELD) -->
          <div ref="phoneBoxRef" class="relative">
            <div class="mb-1 flex items-center justify-between gap-2">
              <label for="cc-phone" class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">
                <span>Phone Number</span>
                <span class="text-red-500">*</span>
              </label>
              <span v-if="matchedPassenger" class="inline-flex items-center gap-1 rounded bg-emerald-100 px-1.5 py-0.5 text-[10px] font-bold text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300">
                <CheckCircle2 class="h-3 w-3" />
                Existing passenger ({{ matchedPassenger.totalRides || 0 }} rides)
              </span>
              <span v-else-if="normalizedPhone" class="inline-flex items-center gap-1 rounded bg-neutral-100 px-1.5 py-0.5 text-[10px] font-semibold text-neutral-700 dark:bg-neutral-800 dark:text-neutral-300">
                <Phone class="h-3 w-3" />
                New caller
              </span>
            </div>
            <div class="relative flex items-center">
              <span class="inline-flex h-[42px] items-center rounded-l-lg border border-r-0 border-neutral-300 bg-neutral-100 px-3 font-mono text-sm font-semibold text-neutral-800 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-100">+251</span>
              <input
                id="cc-phone"
                ref="phoneInputRef"
                :value="form.phoneLocal"
                type="tel"
                inputmode="numeric"
                maxlength="9"
                placeholder="9XXXXXXXX"
                autocomplete="off"
                class="w-full rounded-r-lg border bg-white py-2.5 pl-3 pr-9 font-mono text-sm font-semibold text-neutral-950 transition-colors focus:outline-none focus:ring-2 dark:bg-neutral-950 dark:text-white tabular-nums"
                :class="formErrors.phone ? 'border-red-500 focus:border-red-500 focus:ring-red-500/20' : normalizedPhone ? 'border-emerald-500 focus:border-emerald-500 focus:ring-emerald-500/20' : 'border-neutral-300 focus:border-amber-500 focus:ring-amber-500/20 dark:border-neutral-700'"
                @input="handlePhoneInput"
                @focus="passengerMatches.length > 0 && (passengerDropdownOpen = true)"
              />
              <div class="pointer-events-none absolute inset-y-0 right-2.5 flex items-center">
                <Loader2 v-if="passengerSearching" class="h-4 w-4 animate-spin text-neutral-400" />
                <CheckCircle2 v-else-if="normalizedPhone" class="h-4 w-4 text-emerald-600 dark:text-emerald-400" />
              </div>
            </div>
            <p class="mt-1 text-[11px] text-neutral-500 dark:text-neutral-400">Enter 9 digits starting with 9 or 7 (0 is not needed after +251).</p>
            <p v-if="formErrors.phone" class="mt-1 text-[11px] font-medium text-red-600 dark:text-red-400">{{ formErrors.phone }}</p>
            <ul v-if="passengerDropdownOpen && passengerMatches.length > 0" role="listbox" aria-label="Matching passengers" class="absolute left-0 right-0 z-50 mt-1 max-h-56 overflow-y-auto rounded-lg border border-neutral-200 bg-white py-1 shadow-lg dark:border-neutral-700 dark:bg-neutral-900">
              <li v-for="p in passengerMatches" :key="p.id" role="option" class="flex cursor-pointer items-center justify-between gap-2 px-3 py-2 text-xs hover:bg-amber-50 dark:hover:bg-amber-500/15" @mousedown.prevent="applyPassenger(p)">
                <div class="min-w-0">
                  <div class="truncate font-bold text-neutral-950 dark:text-white">{{ p.name }}</div>
                  <div class="font-mono text-[11px] text-neutral-600 dark:text-neutral-400 tabular-nums">{{ p.phone }}</div>
                </div>
                <span class="shrink-0 rounded bg-neutral-100 px-1.5 py-0.5 text-[10px] font-semibold text-neutral-700 dark:bg-neutral-800 dark:text-neutral-300 tabular-nums">{{ p.totalRides || 0 }} rides</span>
              </li>
            </ul>
          </div>

          <!-- 2. FIRST NAME & LAST NAME -->
          <div>
            <div class="mb-1 flex items-center justify-between gap-2">
              <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">Passenger Name <span class="text-red-500">*</span></label>
              <button v-if="nameLocked" type="button" class="inline-flex items-center gap-1 rounded border border-neutral-300 px-2 py-0.5 text-[10px] font-semibold text-neutral-700 hover:bg-neutral-100 dark:border-neutral-700 dark:text-neutral-200 dark:hover:bg-neutral-800" @click="unlockName"><Pencil class="h-3 w-3" />Edit</button>
              <span v-else-if="matchedPassenger" class="inline-flex items-center gap-1 text-[10px] font-semibold text-neutral-500 dark:text-neutral-400"><Lock class="h-3 w-3" /> Saved passenger</span>
            </div>
            <div class="grid grid-cols-2 gap-2.5">
              <div>
                <input id="cc-first-name" v-model="form.firstName" type="text" placeholder="First name" autocomplete="given-name" :readonly="nameLocked" class="w-full rounded-lg border bg-white px-3 py-2.5 text-sm font-medium text-neutral-950 focus:outline-none focus:ring-2 dark:bg-neutral-950 dark:text-white" :class="[formErrors.firstName ? 'border-red-500 focus:border-red-500 focus:ring-red-500/20' : 'border-neutral-300 focus:border-amber-500 focus:ring-amber-500/20 dark:border-neutral-700', nameLocked ? 'bg-neutral-100 text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300 cursor-not-allowed' : '']" @input="formErrors.firstName = ''" />
              </div>
              <div>
                <input id="cc-last-name" v-model="form.lastName" type="text" placeholder="Last name" autocomplete="family-name" :readonly="nameLocked" class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2.5 text-sm font-medium text-neutral-950 focus:border-amber-500 focus:outline-none focus:ring-2 focus:ring-amber-500/20 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" :class="nameLocked ? 'bg-neutral-100 text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300 cursor-not-allowed' : ''" />
              </div>
            </div>
            <p v-if="formErrors.firstName" class="mt-1 text-[11px] font-medium text-red-600 dark:text-red-400">{{ formErrors.firstName }}</p>
          </div>

          <!-- Service Type -->
          <div>
            <label class="mb-1.5 block text-xs font-semibold text-neutral-800 dark:text-neutral-200">Service Type</label>
            <div class="grid grid-cols-3 gap-2">
              <button type="button" class="rounded-lg border px-3 py-2.5 text-xs font-bold transition-colors" :class="form.serviceType==='ride' ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-neutral-200 bg-white text-neutral-700 hover:bg-neutral-50 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200'" @click="form.serviceType='ride'">Ride</button>
              <button type="button" class="rounded-lg border px-3 py-2.5 text-xs font-bold transition-colors" :class="form.serviceType==='delivery' ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-neutral-200 bg-white text-neutral-700 hover:bg-neutral-50 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200'" @click="form.serviceType='delivery'">Delivery</button>
              <button type="button" class="rounded-lg border px-3 py-2.5 text-xs font-bold transition-colors" :class="form.serviceType==='carwash' ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-neutral-200 bg-white text-neutral-700 hover:bg-neutral-50 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200'" @click="form.serviceType='carwash'">CarWash</button>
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
              placeholder="Search pickup place"
              :error="formErrors.pickup"
              @update:model-value="formErrors.pickup = ''"
            />

            <LocationAutocomplete
              id="cc-dropoff"
              v-model="form.destination"
              label="Drop-off"
              badge="D"
              tone="red"
              placeholder="Search drop-off place"
              :near="form.pickup"
              :error="formErrors.destination"
              @update:model-value="formErrors.destination = ''"
            />
          </div>

          <!-- 4. VEHICLE CATEGORY (when multiple active) -->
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

          <!-- 5. DISTANCE, DURATION, PRICE & CALCULATION BREAKDOWN -->
          <FareBreakdownCard
            :route="routeEstimate"
            :fare="fareBreakdown"
            :loading="calculating"
            :currency="activeCurrency"
          />

          <!-- 7. BOOK NOW & RESET ACTIONS -->
          <div
            v-if="bookingError"
            class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs font-medium text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300"
            role="alert"
          >
            {{ bookingError }}
          </div>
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
            :draggable-pins="true"
            @select-location="handleMapClick"
            @move-pickup="handleMovePickup"
            @move-destination="handleMoveDestination"
          >
            <template #overlay>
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

        <!-- Pending / Recent Call Center Bookings -->
        <section class="overflow-hidden rounded-2xl border border-neutral-200 bg-white shadow-xs dark:border-neutral-800 dark:bg-neutral-900">
          <div class="flex items-center justify-between gap-3 border-b border-neutral-200 px-4 py-3 dark:border-neutral-800">
            <div>
              <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">Recent bookings</h2>
              <p class="text-[11px] text-neutral-500 dark:text-neutral-400">
                Last {{ showAllRecentBookings ? 20 : 5 }} rides. Click a row to auto-fill pickup, drop-off, and phone.
              </p>
            </div>
            <div class="flex items-center gap-2">
              <span class="inline-flex items-center rounded-full bg-amber-100 px-2.5 py-1 text-[10px] font-bold text-amber-800 dark:bg-amber-500/15 dark:text-amber-300">
                {{ pendingRides.length }} pending
              </span>
              <button
                type="button"
                class="inline-flex items-center gap-1 rounded-lg border border-neutral-200 bg-white px-2.5 py-1.5 text-[11px] font-semibold text-neutral-700 hover:bg-neutral-50 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200"
                @click="showAllRecentBookings = !showAllRecentBookings"
              >
                {{ showAllRecentBookings ? 'Show 5' : 'Show more' }}
              </button>
              <button
                type="button"
                class="inline-flex items-center gap-1 rounded-lg border border-neutral-200 bg-white px-2.5 py-1.5 text-[11px] font-semibold text-neutral-700 hover:bg-neutral-50 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200"
                @click="loadRecentRides"
              >
                <RefreshCw class="h-3.5 w-3.5" :class="{ 'animate-spin': loadingRides }" />
                Refresh
              </button>
            </div>
          </div>

          <div v-if="loadingRides && recentBookings.length === 0" class="p-6 text-center text-sm text-neutral-500 dark:text-neutral-400">
            Loading bookings...
          </div>
          <div v-else-if="recentBookings.length === 0" class="p-6 text-center text-sm text-neutral-500 dark:text-neutral-400">
            No bookings yet. New call center bookings will appear here.
          </div>
          <div v-else class="max-h-[320px] overflow-auto">
            <table class="min-w-full text-left text-xs">
              <thead class="sticky top-0 bg-neutral-50 text-[11px] uppercase tracking-wide text-neutral-500 dark:bg-neutral-950/60 dark:text-neutral-400">
                <tr>
                  <th class="px-4 py-2 font-semibold">Reference</th>
                  <th class="px-4 py-2 font-semibold">Passenger</th>
                  <th class="px-4 py-2 font-semibold">Route</th>
                  <th class="px-4 py-2 font-semibold">Status</th>
                  <th class="px-4 py-2 font-semibold">Fare</th>
                  <th class="px-4 py-2 font-semibold">Time</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-neutral-100 dark:divide-neutral-800">
                <tr
                  v-for="ride in recentBookings"
                  :key="ride.id"
                  class="cursor-pointer hover:bg-neutral-50 dark:hover:bg-neutral-800/60"
                  title="Click to auto-fill the booking form"
                  @click="applyRideToForm(ride)"
                >
                  <td class="px-4 py-2.5 font-mono font-semibold text-neutral-900 dark:text-neutral-100">
                    {{ ride.reference || ride.id }}
                    <span v-if="isPendingRide(ride)" class="ml-2 inline-flex rounded-full bg-amber-100 px-1.5 py-0.5 text-[9px] font-bold text-amber-800 dark:bg-amber-500/15 dark:text-amber-300">PENDING</span>
                  </td>
                  <td class="px-4 py-2.5">
                    <p class="font-medium text-neutral-900 dark:text-neutral-100">{{ ride.passengerName || '-' }}</p>
                    <p class="text-[11px] text-neutral-500 dark:text-neutral-400">{{ ride.passengerPhone || '' }}</p>
                  </td>
                  <td class="px-4 py-2.5 text-neutral-700 dark:text-neutral-300">
                    <p class="max-w-[220px] truncate">{{ ride.pickup?.name || '-' }} → {{ ride.destination?.name || '-' }}</p>
                  </td>
                  <td class="px-4 py-2.5">
                    <StatusLabel :status="ride.status" :tone="rideStatusTone(ride.status)" />
                  </td>
                  <td class="px-4 py-2.5 font-semibold text-neutral-900 dark:text-neutral-100">
                    {{ formatCurrency(ride.fareAmount || 0, ride.currency || activeCurrency) }}
                  </td>
                  <td class="px-4 py-2.5 text-neutral-500 dark:text-neutral-400">
                    <div class="flex items-center justify-between gap-2">
                      <span>{{ formatRideTime(ride.createdAt) }}</span>
                      <button
                        type="button"
                        class="rounded-md border border-neutral-200 px-2 py-1 text-[10px] font-semibold text-neutral-600 hover:bg-neutral-100 dark:border-neutral-700 dark:text-neutral-300 dark:hover:bg-neutral-800"
                        @click.stop="openRideDetails(ride)"
                      >
                        Details
                      </button>
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>
      </div>
    </div>

    <!-- Booking Details Dialog -->
    <div v-if="selectedRide" class="fixed inset-0 z-[1190] flex items-center justify-center bg-neutral-950/50 p-3 sm:p-6" role="dialog" aria-modal="true" aria-label="Booking details" @click.self="closeRideDetails">
      <div class="w-full max-w-2xl overflow-hidden rounded-2xl border border-neutral-200 bg-white shadow-2xl dark:border-neutral-800 dark:bg-neutral-900">
        <div class="flex items-start justify-between gap-3 border-b border-neutral-200 px-4 py-4 sm:px-6 dark:border-neutral-800">
          <div>
            <p class="text-[11px] font-bold uppercase tracking-[0.18em] text-neutral-500 dark:text-neutral-400">Call Center Booking</p>
            <h2 class="mt-1 font-display text-xl font-bold text-neutral-950 dark:text-white">{{ selectedRide.reference || selectedRide.id }}</h2>
            <div class="mt-2"><StatusLabel :status="selectedRide.status" :tone="rideStatusTone(selectedRide.status)" /></div>
          </div>
          <button type="button" class="rounded-lg border border-neutral-200 bg-white p-2 text-neutral-700 hover:bg-neutral-100 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200" @click="closeRideDetails">
            <X class="h-4 w-4" />
          </button>
        </div>

        <div class="grid gap-4 p-4 sm:grid-cols-2 sm:p-6">
          <div class="rounded-xl border border-neutral-200 bg-neutral-50 p-4 dark:border-neutral-800 dark:bg-neutral-950/40">
            <p class="text-[11px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Passenger</p>
            <p class="mt-1 text-sm font-semibold text-neutral-950 dark:text-white">{{ selectedRide.passengerName || '-' }}</p>
            <p class="text-sm text-neutral-600 dark:text-neutral-300">{{ selectedRide.passengerPhone || '-' }}</p>
          </div>
          <div class="rounded-xl border border-neutral-200 bg-neutral-50 p-4 dark:border-neutral-800 dark:bg-neutral-950/40">
            <p class="text-[11px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Fare / Payment</p>
            <p class="mt-1 text-sm font-semibold text-neutral-950 dark:text-white">{{ formatCurrency(selectedRide.fareAmount || 0, selectedRide.currency || activeCurrency) }}</p>
            <p class="text-sm text-neutral-600 dark:text-neutral-300 capitalize">{{ selectedRide.paymentMethod || 'cash' }} · {{ selectedRide.paymentStatus || 'pending' }}</p>
          </div>
          <div class="rounded-xl border border-neutral-200 bg-neutral-50 p-4 dark:border-neutral-800 dark:bg-neutral-950/40 sm:col-span-2">
            <p class="text-[11px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Route</p>
            <p class="mt-1 text-sm text-neutral-900 dark:text-neutral-100"><span class="font-semibold">Pickup:</span> {{ selectedRide.pickup?.name || selectedRide.pickup?.address || '-' }}</p>
            <p class="mt-1 text-sm text-neutral-900 dark:text-neutral-100"><span class="font-semibold">Drop-off:</span> {{ selectedRide.destination?.name || selectedRide.destination?.address || '-' }}</p>
          </div>
          <div class="rounded-xl border border-neutral-200 bg-neutral-50 p-4 dark:border-neutral-800 dark:bg-neutral-950/40">
            <p class="text-[11px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Driver</p>
            <p class="mt-1 text-sm font-semibold text-neutral-950 dark:text-white">{{ selectedRide.driverName || 'Not assigned' }}</p>
            <p class="text-sm text-neutral-600 dark:text-neutral-300">{{ selectedRide.driverPhone || '' }}</p>
          </div>
          <div class="rounded-xl border border-neutral-200 bg-neutral-50 p-4 dark:border-neutral-800 dark:bg-neutral-950/40">
            <p class="text-[11px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Created</p>
            <p class="mt-1 text-sm font-semibold text-neutral-950 dark:text-white">{{ formatRideTime(selectedRide.createdAt) }}</p>
            <p class="text-sm text-neutral-600 dark:text-neutral-300">Source: {{ selectedRide.source || '-' }}</p>
          </div>
          <div v-if="selectedRide.notes" class="rounded-xl border border-neutral-200 bg-neutral-50 p-4 dark:border-neutral-800 dark:bg-neutral-950/40 sm:col-span-2">
            <p class="text-[11px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Notes</p>
            <p class="mt-1 text-sm text-neutral-900 dark:text-neutral-100">{{ selectedRide.notes }}</p>
          </div>
        </div>

        <div class="flex flex-wrap items-center justify-end gap-2 border-t border-neutral-200 px-4 py-4 sm:px-6 dark:border-neutral-800">
          <button type="button" class="rounded-xl border border-neutral-200 bg-white px-4 py-2.5 text-sm font-semibold text-neutral-700 hover:bg-neutral-50 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200" @click="closeRideDetails">
            Close
          </button>
          <button
            v-if="!['completed','cancelled'].includes(String(selectedRide.status || '').toLowerCase())"
            type="button"
            class="rounded-xl border border-red-200 bg-red-50 px-4 py-2.5 text-sm font-semibold text-red-700 hover:bg-red-100 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300"
            @click="cancelSelectedRide"
          >
            Cancel Booking
          </button>
          <button
            v-if="isPendingRide(selectedRide)"
            type="button"
            class="rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700"
            @click="openDispatchForSelectedRide"
          >
            Find / Dispatch Drivers
          </button>
        </div>
      </div>
    </div>

    <!-- Smart Dispatch Dialog -->
    <div v-if="dispatchDialogOpen" class="fixed inset-0 z-[1200] flex items-center justify-center bg-neutral-950/55 p-3 sm:p-6" role="dialog" aria-modal="true" aria-label="Dispatch booking">
      <div class="flex max-h-[92vh] w-full max-w-6xl flex-col overflow-hidden rounded-2xl border border-neutral-200 bg-white shadow-2xl dark:border-neutral-800 dark:bg-neutral-900">
        <div class="flex items-start justify-between gap-3 border-b border-neutral-200 bg-gradient-to-r from-emerald-50 via-white to-amber-50 px-4 py-4 sm:px-6 dark:border-neutral-800 dark:from-emerald-500/10 dark:via-neutral-900 dark:to-amber-500/10">
          <div>
            <p class="text-[11px] font-bold uppercase tracking-[0.18em] text-emerald-700 dark:text-emerald-300">Smart Dispatch</p>
            <h2 class="mt-1 font-display text-xl font-bold text-neutral-950 dark:text-white">Find Nearby Online Drivers</h2>
            <p class="mt-1 text-xs text-neutral-600 dark:text-neutral-400">
              Ride {{ dispatchRide?.reference || dispatchRide?.id || '' }} · {{ dispatchRide?.passengerName || '' }} · {{ dispatchRide?.pickup?.name || 'Pickup' }} → {{ dispatchRide?.destination?.name || 'Drop-off' }}
            </p>
          </div>
          <button type="button" class="rounded-lg border border-neutral-200 bg-white p-2 text-neutral-700 hover:bg-neutral-100 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200" @click="closeDispatchDialog(true)">
            <X class="h-4 w-4" />
          </button>
        </div>

        <div class="grid min-h-0 flex-1 gap-0 lg:grid-cols-12">
          <!-- Left: drivers -->
          <div class="min-h-0 overflow-y-auto border-b border-neutral-200 p-4 sm:p-5 lg:col-span-8 lg:border-b-0 lg:border-r dark:border-neutral-800">
            <div class="flex flex-wrap items-center gap-2">
              <span class="text-xs font-semibold text-neutral-700 dark:text-neutral-300">Search radius:</span>
              <button v-for="r in [{label:'500m',value:'0.5',key:'500m'},{label:'1 km',value:'1',key:'1km'},{label:'3 km',value:'3',key:'3km'},{label:'5 km',value:'5',key:'5km'},{label:'All',value:'all',key:'all'}]" :key="r.value" type="button"
                class="rounded-full border px-3 py-1.5 text-xs font-semibold transition-colors"
                :class="dispatchRadius===r.value ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-neutral-200 bg-white text-neutral-700 hover:bg-neutral-50 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200'"
                @click="dispatchRadius = r.value">
                {{ r.label }} <span class="ml-1 rounded-full bg-black/10 px-1.5 py-0.5 text-[10px] tabular-nums">{{ dispatchCounts[r.key] ?? 0 }}</span>
              </button>
              <div class="ml-auto flex items-center gap-2">
                <span class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-1 text-[11px] font-semibold text-emerald-800 dark:bg-emerald-500/10 dark:text-emerald-300">
                  <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                  {{ dispatchDrivers.length }} drivers
                </span>
                <button type="button" class="rounded-lg border border-neutral-200 px-2.5 py-1.5 text-xs font-semibold hover:bg-neutral-50 dark:border-neutral-700 dark:hover:bg-neutral-800" @click="loadNearbyDrivers">
                  <RefreshCw class="inline h-3.5 w-3.5" :class="{ 'animate-spin': dispatchLoading }" /> Refresh
                </button>
              </div>
            </div>

            <div v-if="dispatchError" class="mt-3 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300">{{ dispatchError }}</div>

            <div class="mt-4 space-y-3">
              <div v-if="dispatchLoading && dispatchDrivers.length === 0" class="rounded-xl border border-neutral-200 bg-neutral-50 p-6 text-center text-sm text-neutral-500 dark:border-neutral-800 dark:bg-neutral-950">Loading nearby online drivers...</div>
              <div v-else-if="dispatchDrivers.length === 0" class="rounded-xl border border-dashed border-neutral-300 bg-neutral-50 p-8 text-center dark:border-neutral-700 dark:bg-neutral-950">
                <Car class="mx-auto h-8 w-8 text-neutral-400" />
                <p class="mt-2 text-sm font-semibold text-neutral-800 dark:text-neutral-100">No online drivers in this radius</p>
                <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Try a larger radius or wait for drivers to come online. The list updates automatically.</p>
              </div>

              <div v-for="driver in dispatchDrivers" :key="driver.id" class="flex flex-col gap-3 rounded-xl border border-neutral-200 bg-white p-3 sm:flex-row sm:items-center sm:justify-between dark:border-neutral-800 dark:bg-neutral-950/40">
                <div class="flex min-w-0 items-center gap-3">
                  <div class="flex h-12 w-12 shrink-0 items-center justify-center overflow-hidden rounded-full bg-emerald-100 text-sm font-bold text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300">
                    <img v-if="driver.photo || driver.avatarUrl" :src="driver.photo || driver.avatarUrl" alt="" class="h-full w-full object-cover" />
                    <span v-else>{{ (driver.name || 'D').slice(0,1).toUpperCase() }}</span>
                  </div>
                  <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                      <p class="truncate text-sm font-bold text-neutral-950 dark:text-white">{{ driver.name || 'Driver' }}</p>
                      <span class="rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300">ONLINE</span>
                    </div>
                    <p class="mt-0.5 truncate text-xs text-neutral-600 dark:text-neutral-400">
                      {{ driver.vehicleModel || driver.vehicleType || 'Vehicle' }} · <span class="font-mono">{{ driver.plateNumber || '—' }}</span>
                    </p>
                    <div class="mt-1 flex flex-wrap items-center gap-3 text-[11px] text-neutral-600 dark:text-neutral-400">
                      <span>⭐ {{ Number(driver.rating || 0).toFixed(1) }}</span>
                      <span>📍 {{ Number(driver.distanceKm || 0).toFixed(2) }} km</span>
                      <span>⏱ ETA {{ driver.etaMin || 1 }} min</span>
                    <div v-if="driver.walletEligible === false" class="mt-1.5 flex flex-wrap items-center gap-2">
                      <span class="rounded-full bg-red-100 px-2 py-0.5 text-[10px] font-bold text-red-700 dark:bg-red-500/15 dark:text-red-300">
                        {{ driver.eligibilityReason === 'WALLET_INACTIVE' ? 'Wallet inactive' : 'Low wallet' }}
                      </span>
                      <span class="text-[10px] text-neutral-500 dark:text-neutral-400">
                        Balance {{ Number(driver.walletBalance || 0).toFixed(2) }} / Min {{ Number(driver.minimumWalletBalance || 0).toFixed(2) }} ETB
                      </span>
                    </div>
                    </div>
                  </div>
                </div>
                <button type="button" class="inline-flex items-center justify-center rounded-lg bg-neutral-950 px-4 py-2.5 text-xs font-bold text-amber-400 hover:bg-neutral-800 disabled:opacity-50 dark:bg-amber-400 dark:text-neutral-950" :disabled="dispatchSending || !!dispatchAccepted || dispatchStatusValue==='cancelled' || driver.walletEligible === false || driver.canReceiveDispatch === false" @click="sendRequestToDriver(driver)">
                  Send Request
                </button>
              </div>
            </div>
          </div>

          <!-- Right: actions/status -->
          <div class="min-h-0 overflow-y-auto p-4 sm:p-5 lg:col-span-4">
            <div class="rounded-xl border border-neutral-200 bg-neutral-50 p-4 dark:border-neutral-800 dark:bg-neutral-950/50">
              <p class="text-xs font-semibold text-neutral-500 dark:text-neutral-400">Booking status</p>
              <p class="mt-1 text-lg font-bold text-neutral-950 dark:text-white capitalize">{{ dispatchStatusValue || 'pending' }}</p>
              <p class="mt-2 text-xs text-neutral-600 dark:text-neutral-400">Requests go to selected drivers in real time. When one accepts, all others are cancelled automatically.</p>
            </div>

            <div class="mt-4 space-y-2">
              <button type="button" class="inline-flex w-full items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 py-3 text-sm font-bold text-white hover:bg-emerald-700 disabled:opacity-50" :disabled="dispatchSending || dispatchEligibleDrivers.length===0 || !!dispatchAccepted || dispatchStatusValue==='cancelled'" @click="sendRequestToAll">
                <Loader2 v-if="dispatchSending" class="h-4 w-4 animate-spin" />
                Send Request to All ({{ dispatchEligibleDrivers.length }})
              </button>
              <button type="button" class="inline-flex w-full items-center justify-center gap-2 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-bold text-red-700 hover:bg-red-100 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300" :disabled="dispatchStatusValue==='cancelled' || dispatchStatusValue==='completed'" @click="cancelDispatchBooking">
                Cancel Trip
              </button>
            </div>

            <div v-if="dispatchAccepted" class="mt-4 overflow-hidden rounded-2xl border border-emerald-300 bg-emerald-50 shadow-lg dark:border-emerald-500/30 dark:bg-emerald-500/10 animate-[fadeIn_.35s_ease-out]">
              <div class="relative overflow-hidden bg-gradient-to-br from-emerald-600 to-emerald-500 px-4 py-6 text-center text-white">
                <div class="absolute -right-6 -top-6 h-24 w-24 rounded-full bg-white/10"></div>
                <div class="absolute -left-4 bottom-0 h-16 w-16 rounded-full bg-white/10"></div>
                <div class="mx-auto flex h-16 w-16 items-center justify-center rounded-full bg-white/20 ring-4 ring-white/20 animate-[popIn_.45s_ease-out]">
                  <CheckCircle2 class="h-9 w-9" />
                </div>
                <h3 class="mt-3 text-lg font-bold">Driver Accepted Your Request</h3>
                <p class="mt-1 text-xs text-emerald-100">Other pending requests were cancelled automatically.</p>
              </div>
              <div class="space-y-2 p-4 text-sm">
                <div class="flex justify-between gap-3"><span class="text-neutral-500 dark:text-neutral-400">Driver</span><span class="font-semibold text-neutral-950 dark:text-white">{{ dispatchAccepted.name }}</span></div>
                <div class="flex justify-between gap-3"><span class="text-neutral-500 dark:text-neutral-400">Phone</span><span class="font-semibold text-neutral-950 dark:text-white">{{ dispatchAccepted.phone || '-' }}</span></div>
                <div class="flex justify-between gap-3"><span class="text-neutral-500 dark:text-neutral-400">Vehicle</span><span class="font-semibold text-neutral-950 dark:text-white">{{ dispatchAccepted.vehicle || '-' }}</span></div>
                <div class="flex justify-between gap-3"><span class="text-neutral-500 dark:text-neutral-400">Plate</span><span class="font-mono font-semibold text-neutral-950 dark:text-white">{{ dispatchAccepted.plateNumber || '-' }}</span></div>
                <div class="flex justify-between gap-3"><span class="text-neutral-500 dark:text-neutral-400">ETA</span><span class="font-semibold text-neutral-950 dark:text-white">{{ dispatchAccepted.etaMin ? dispatchAccepted.etaMin + ' min' : 'Updating...' }}</span></div>
                <div class="flex justify-between gap-3"><span class="text-neutral-500 dark:text-neutral-400">Status</span><span class="font-semibold text-emerald-700 dark:text-emerald-300">Accepted</span></div>
              </div>
              <div class="flex items-center justify-between gap-3 border-t border-emerald-200 px-4 py-3 dark:border-emerald-500/20">
                <p class="text-[11px] text-neutral-600 dark:text-neutral-300">
                  <span v-if="acceptedDialogKeepOpen">Keeping this open.</span>
                  <span v-else>Auto-closing in {{ acceptedDialogCountdown }}s</span>
                </p>
                <div class="flex items-center gap-2">
                  <button
                    v-if="!acceptedDialogKeepOpen"
                    type="button"
                    class="rounded-lg border border-neutral-200 bg-white px-3 py-1.5 text-[11px] font-semibold text-neutral-700 hover:bg-neutral-50 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200"
                    @click="acceptedDialogKeepOpen = true; stopAcceptedDialogTimer()"
                  >
                    Keep open
                  </button>
                  <button
                    type="button"
                    class="rounded-lg bg-emerald-600 px-3 py-1.5 text-[11px] font-semibold text-white hover:bg-emerald-700"
                    @click="closeDispatchDialog(true)"
                  >
                    Close
                  </button>
                </div>
              </div>
            </div>

            <p class="mt-4 text-[11px] leading-relaxed text-neutral-500 dark:text-neutral-400">
              Live updates: nearby drivers refresh every 5s. Dispatch status refreshes every 3s. On acceptance, remaining pending offers are invalidated by the backend.
            </p>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
@keyframes popIn {
  0% { transform: scale(.6); opacity: 0; }
  70% { transform: scale(1.08); opacity: 1; }
  100% { transform: scale(1); opacity: 1; }
}
@keyframes fadeIn {
  from { opacity: 0; transform: translateY(8px); }
  to { opacity: 1; transform: translateY(0); }
}
</style>
