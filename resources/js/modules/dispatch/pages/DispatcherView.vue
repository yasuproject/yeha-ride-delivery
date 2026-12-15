<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { MapPin, Navigation, Phone, Search, UserPlus } from 'lucide-vue-next';
import DispatchMap from '@/components/maps/DispatchMap.vue';
import StatusLabel from '@/components/common/StatusLabel.vue';
import { httpClient } from '@/services/api';
import { driverService } from '@/modules/drivers/services/driverService';
import { realtimeService } from '@/services/realtime';
import { rideService } from '@/modules/rides/services/rideService';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/app';
import { useToastStore } from '@/stores/toast';
import { formatCurrency, formatShortTime } from '@/utils/formatters';

const { t } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const drivers = ref([]);
const rides = ref([]);
const passengerLookup = ref(null);
const passengerPhoneLocal = ref(''); // digits after +251
const lookupLoading = ref(false);
const selectedPassenger = ref(null);
const passengerFirstName = ref('');
const passengerLastName = ref('');
const passengerNameLocked = ref(false);
const bookingNotes = ref('');

const pickupQuery = ref('');
const destinationQuery = ref('');
const pickupResults = ref([]);
const destinationResults = ref([]);
const pickup = ref({ name: 'Mekelle', lat: 13.4967, lng: 39.4753, address: 'Mekelle' });
const destination = ref({ name: 'Ayder Referral Hospital', lat: 13.4932, lng: 39.4692, address: 'Ayder Referral Hospital' });
const paymentMethod = ref('cash');
const selectedDriverId = ref(null);
const selectedBookingId = ref(null);
const editingBookingId = ref(null);
const driverSearch = ref('');
const creating = ref(false);
const loading = ref(false);
const loadError = ref('');
const realtimeStatus = ref('Polling');
const pickMode = ref('pickup'); // pickup | destination

const fareQuote = ref({ fareAmount: 0, distanceKm: 0, durationMin: 0, currency: 'ETB' });
const quoting = ref(false);
const isValidEthiopianPhone = computed(() => /^\+251[97]\d{8}$/.test(fullPhone()));

function toPoint(place) {
  return {
    name: place.name || place.address || '',
    address: place.name || place.address || '',
    lat: Number(place.latitude ?? place.lat),
    lng: Number(place.longitude ?? place.lng),
    placeId: place.id || place.placeId || null,
  };
}

async function searchPlaces(q, target) {
  const term = q.trim();
  if (term.length < 2) { target.value = []; return; }
  try {
    const { data } = await httpClient.get('/places', { params: { q: term, per_page: 8, active: true } });
    target.value = (data.data || []).map((p) => ({ ...p, display: p.name }));
  } catch {
    target.value = [];
  }
}

let pickupTimer; let destTimer;
watch(pickupQuery, (v) => { clearTimeout(pickupTimer); pickupTimer = setTimeout(() => searchPlaces(v, pickupResults), 250); });
watch(destinationQuery, (v) => { clearTimeout(destTimer); destTimer = setTimeout(() => searchPlaces(v, destinationResults), 250); });

function choosePickup(p) { pickup.value = toPoint(p); pickupQuery.value = p.name; pickupResults.value = []; void quoteFare(); }
function chooseDestination(p) { destination.value = toPoint(p); destinationQuery.value = p.name; destinationResults.value = []; void quoteFare(); }

function handleMapClick(point) {
  const p = { name: pickMode.value === 'pickup' ? 'Selected pickup' : 'Selected dropoff', address: `${point.lat.toFixed(5)}, ${point.lng.toFixed(5)}`, lat: point.lat, lng: point.lng, placeId: null };
  if (pickMode.value === 'pickup') { pickup.value = p; pickupQuery.value = p.address; }
  else { destination.value = p; destinationQuery.value = p.address; }
  void quoteFare();
}

async function quoteFare() {
  if (!pickup.value?.lat || !destination.value?.lat) return;
  quoting.value = true;
  try {
    const { data } = await httpClient.post('/public/routes/estimate', {
      pickup: { lat: pickup.value.lat, lng: pickup.value.lng },
      destination: { lat: destination.value.lat, lng: destination.value.lng },
      category: 'standard',
    });
    const d = data.data || data;
    fareQuote.value = {
      fareAmount: d.fareAmount ?? d.fare ?? 0,
      distanceKm: d.distanceKm ?? d.distance ?? 0,
      durationMin: d.durationMin ?? d.duration ?? 0,
      currency: d.currency || 'ETB',
    };
  } catch {
    // fallback: keep previous quote
  } finally { quoting.value = false; }
}

const activeQueue = computed(() => rides.value.filter((r) => !['completed', 'cancelled'].includes(r.status)));
const selectedBooking = computed(() => rides.value.find((r) => r.id === selectedBookingId.value) || activeQueue.value[0] || null);
const lanes = computed(() => {
  const by = (statuses) => rides.value.filter((r) => statuses.includes(r.status)).slice(0, 8);
  return [
    { key: 'incoming', label: 'Incoming', items: by(['pending']), tone: 'amber' },
    { key: 'searching', label: 'Searching', items: rides.value.filter((r) => r.status === 'searching' && !(r.pendingOffers > 0)).slice(0, 8), tone: 'amber' },
    { key: 'waiting', label: 'Waiting acceptance', items: rides.value.filter((r) => r.status === 'searching' && r.pendingOffers > 0).slice(0, 8), tone: 'amber' },
    { key: 'assigned', label: 'Assigned', items: by(['driver_assigned']), tone: 'blue' },
    { key: 'accepted', label: 'Accepted', items: by(['accepted']), tone: 'blue' },
    { key: 'arriving', label: 'Arriving', items: by(['driver_arriving']), tone: 'blue' },
    { key: 'arrived', label: 'Arrived', items: by(['arrived']), tone: 'emerald' },
    { key: 'started', label: 'In trip', items: by(['in_progress']), tone: 'emerald' },
    { key: 'completed', label: 'Completed', items: by(['completed']), tone: 'neutral' },
    { key: 'cancelled', label: 'Cancelled', items: by(['cancelled']), tone: 'red' },
  ];
});
const stats = computed(() => ({
  total: rides.value.length,
  active: activeQueue.value.length,
  available: drivers.value.filter((d) => d.availability === 'online' && d.connectionStatus === 'connected').length,
  online: drivers.value.filter((d)=>d.availability==='online').length,
  onTrip: drivers.value.filter((d)=>d.availability==='busy' || d.availability==='on_trip').length,
  completed: rides.value.filter((r)=>r.status==='completed').length,
  cancelled: rides.value.filter((r)=>r.status==='cancelled').length,
}));

const nearbyDrivers = computed(() => {
  const q = driverSearch.value.trim().toLowerCase();
  return drivers.value
    .filter((d) => d.verificationStatus === 'approved')
    .filter((d) => !q || (d.name || '').toLowerCase().includes(q) || (d.plateNumber || '').toLowerCase().includes(q))
    .map((d) => {
      const dlat = d.location?.lat; const dlng = d.location?.lng;
      const dist = (dlat && dlng && pickup.value?.lat) ? haversineKm(pickup.value.lat, pickup.value.lng, dlat, dlng) : null;
      return { ...d, distanceFromPickup: dist == null ? null : Number(dist.toFixed(2)) };
    })
    .sort((a, b) => {
      if (a.availability === 'online' && b.availability !== 'online') return -1;
      if (a.availability !== 'online' && b.availability === 'online') return 1;
      return (a.distanceFromPickup ?? 999) - (b.distanceFromPickup ?? 999);
    });
});

function haversineKm(lat1,lng1,lat2,lng2){const R=6371;const toRad=(d)=>d*Math.PI/180;const dLat=toRad(lat2-lat1);const dLng=toRad(lng2-lng1);const a=Math.sin(dLat/2)**2+Math.cos(toRad(lat1))*Math.cos(toRad(lat2))*Math.sin(dLng/2)**2;return R*2*Math.atan2(Math.sqrt(a),Math.sqrt(1-a));}

async function loadDispatchData() {
  loading.value = true;
  loadError.value = '';
  try {
    const cid = tenantStore.activeCompanyId;
    const [drv, rds] = await Promise.all([driverService.list(cid), rideService.list(cid)]);
    drivers.value = drv;
    rides.value = rds;
  } catch (e) {
    loadError.value = e?.message || 'Could not load dispatch data.';
  } finally {
    loading.value = false;
  }
}

function fullPhone() {
  const d = (passengerPhoneLocal.value || '').replace(/\D/g, '');
  return d.length ? `+251${d}` : '';
}
function onPhoneInput(e) {
  let v = (e?.target?.value || passengerPhoneLocal.value || '').replace(/\D/g, '');
  if (v.length > 9) v = v.slice(0, 9);
  if (v.length === 1 && v !== '7' && v !== '9') v = '';
  passengerPhoneLocal.value = v;
  selectedPassenger.value = null;
  passengerLookup.value = null;
  passengerFirstName.value = '';
  passengerLastName.value = '';
  passengerNameLocked.value = false;
}
async function lookupPassenger() {
  const phone = fullPhone();
  if (!/^\\+251[97]\\d{8}$/.test(phone)) {
    toastStore.push({ title: 'Invalid phone', description: 'Enter 9 digits starting with 9 or 7 (e.g. 9XXXXXXXX).', variant: 'error' });
    return;
  }
  lookupLoading.value = true;
  try {
    const { data } = await httpClient.get('/dispatch/passengers/lookup', { params: { phone } });
    passengerLookup.value = data;
    if (data.exists && data.data) {
      selectedPassenger.value = data.data;
      const name = (data.data.name || '').trim();
      const parts = name.split(/\s+/).filter(Boolean);
      passengerFirstName.value = parts[0] || name;
      passengerLastName.value = parts.slice(1).join(' ');
      passengerNameLocked.value = true;
      toastStore.push({ title: data.data.name || 'Passenger found', description: 'Passenger found', variant: 'success' });
    } else {
      selectedPassenger.value = null;
      passengerFirstName.value = '';
      passengerLastName.value = '';
      passengerNameLocked.value = false;
      toastStore.push({ title: 'Not found', description: 'Enter first and last name, then create booking.', variant: 'warning' });
    }
  } catch (e) {
    toastStore.push({ title: 'Lookup failed', description: e?.response?.data?.message || e?.message || 'Could not lookup passenger.', variant: 'error' });
  } finally { lookupLoading.value = false; }
}

async function ensurePassengerForBooking() {
  const phone = fullPhone();
  if (!/^\\+251[97]\\d{8}$/.test(phone)) throw new Error('Enter a valid Ethiopian phone (+251 and 9 digits starting with 9 or 7).');
  if (selectedPassenger.value) return selectedPassenger.value;
  if (!passengerFirstName.value.trim() || !passengerLastName.value.trim()) throw new Error('First and last name are required for new passengers.');
  const { data } = await httpClient.post('/dispatch/passengers', {
    firstName: passengerFirstName.value.trim(),
    lastName: passengerLastName.value.trim(),
    phone,
  });
  selectedPassenger.value = data.data;
  passengerNameLocked.value = true;
  return data.data;
}


async function handleCreateBooking() {
  try {
    const passenger = await ensurePassengerForBooking();
    if (!pickup.value?.lat || !destination.value?.lat) {
      toastStore.push({ title: 'Missing location', description: 'Select pickup and destination from places.', variant: 'error' });
      return;
    }
    creating.value = true;
    const chosenDriver = drivers.value.find((d) => d.id === selectedDriverId.value && d.availability === 'online');
    const payload = {
      passengerId: passenger.id,
      passengerName: passenger.name || `${passengerFirstName.value} ${passengerLastName.value}`.trim(),
      passengerPhone: passenger.phone || fullPhone(),
      pickup: { name: pickup.value.name || pickup.value.address, lat: pickup.value.lat, lng: pickup.value.lng, placeId: pickup.value.placeId || null },
      destination: { name: destination.value.name || destination.value.address, lat: destination.value.lat, lng: destination.value.lng, placeId: destination.value.placeId || null },
      paymentMethod: 'cash',
      source: 'dispatcher',
      notes: bookingNotes.value.trim() || null,
      actorName: `${authStore.user?.name || 'Dispatcher'} (Dispatcher)`,
      driverId: chosenDriver?.id,
      driverName: chosenDriver?.name,
      driverPhone: chosenDriver?.phone,
      driverPlate: chosenDriver?.plateNumber,
    };
    const created = await rideService.createDispatchBooking(tenantStore.activeCompanyId, tenantStore.fareConfig, payload);
    rides.value.unshift(created);
    selectedBookingId.value = created.id;
    bookingNotes.value = '';
    toastStore.push({ title: created.reference || 'Booking created', description: chosenDriver ? `Dispatched to ${chosenDriver.name}` : 'Booking created and searching', variant: 'success' });
  } catch (e) {
    toastStore.push({ title: 'Booking failed', description: e?.response?.data?.message || e?.message || 'Could not create booking.', variant: 'error' });
  } finally { creating.value = false; }
}

async function handleAssignToActive(driver) {
  selectedDriverId.value = driver.id;
  if (!selectedBooking.value) return;
  try {
    const updated = await rideService.assignDriver(selectedBooking.value.id, { id: driver.id, name: driver.name, phone: driver.phone, plateNumber: driver.plateNumber }, `${authStore.user?.name || 'Dispatcher'} (Dispatcher)`);
    const idx = rides.value.findIndex((r) => r.id === updated.id);
    if (idx !== -1) rides.value[idx] = updated;
    toastStore.push({ title: updated.reference, description: `${t('dispatch.assignDriver')}: ${driver.name}`, variant: 'success' });
  } catch (e) {
    toastStore.push({ title: 'Assign failed', description: e?.response?.data?.message || e?.message || 'Could not assign driver.', variant: 'error' });
  }
}

async function handleCancelBooking(rideId) {
  try {
    const { data } = await httpClient.post(`/dispatch/bookings/${rideId}/cancel`, { actorName: `${authStore.user?.name || 'Dispatcher'} (Dispatcher)` });
    const updated = data.data || data;
    const idx = rides.value.findIndex((r) => r.id === updated.id);
    if (idx !== -1) rides.value[idx] = updated; else await loadDispatchData();
    toastStore.push({ title: updated.reference || 'Booking', description: t('statuses.cancelled'), variant: 'warning' });
  } catch (e) {
    toastStore.push({ title: 'Cancel failed', description: e?.response?.data?.message || e?.message || 'Could not cancel.', variant: 'error' });
  }
}

async function handleRetryBooking(rideId) {
  try {
    const { data } = await httpClient.post(`/dispatch/bookings/${rideId}/retry`, { actorName: `${authStore.user?.name || 'Dispatcher'} (Dispatcher)` });
    const updated = data.data || data;
    const idx = rides.value.findIndex((r) => r.id === updated.id);
    if (idx !== -1) rides.value[idx] = updated;
    toastStore.push({ title: updated.reference || 'Booking', description: 'Search retried', variant: 'success' });
  } catch (e) {
    toastStore.push({ title: 'Retry failed', description: e?.response?.data?.message || e?.message || 'Could not retry.', variant: 'error' });
  }
}

async function handleEditBooking(ride) {
  if (!ride || !['pending', 'searching'].includes(ride.status)) {
    toastStore.push({ title: 'Cannot edit', description: 'Only pending or searching bookings can be edited.', variant: 'warning' });
    return;
  }
  try {
    const passenger = selectedPassenger.value || { id: ride.passengerId || '', name: ride.passengerName, phone: ride.passengerPhone };
    const phone = passenger.phone || fullPhone();
    const name = passenger.name || `${passengerFirstName.value} ${passengerLastName.value}`.trim();
    const { data } = await httpClient.patch(`/dispatch/bookings/${ride.id}`, {
      passengerName: name,
      passengerPhone: phone,
      pickup: { name: pickup.value.name || pickup.value.address, lat: pickup.value.lat, lng: pickup.value.lng, placeId: pickup.value.placeId || null },
      destination: { name: destination.value.name || destination.value.address, lat: destination.value.lat, lng: destination.value.lng, placeId: destination.value.placeId || null },
      paymentMethod: 'cash',
      notes: bookingNotes.value.trim() || 'Booking edited',
    });
    const updated = data.data || data;
    const idx = rides.value.findIndex((r) => r.id === updated.id);
    if (idx !== -1) rides.value[idx] = updated;
    editingBookingId.value = null;
    toastStore.push({ title: updated.reference, description: 'Booking updated', variant: 'success' });
  } catch (e) {
    toastStore.push({ title: 'Edit failed', description: e?.message || e?.response?.data?.message || 'Could not update booking.', variant: 'error' });
  }
}

function startEditBooking(ride) {
  editingBookingId.value = ride.id;
  selectedBookingId.value = ride.id;
  const phone = (ride.passengerPhone || '').replace(/^\+251/, '');
  passengerPhoneLocal.value = phone.replace(/\D/g, '').slice(0, 9);
  selectedPassenger.value = { id: ride.passengerId || '', name: ride.passengerName || '', phone: ride.passengerPhone || '' };
  const name = (ride.passengerName || '').trim();
  const parts = name.split(/\s+/).filter(Boolean);
  passengerFirstName.value = parts[0] || name;
  passengerLastName.value = parts.slice(1).join(' ');
  passengerNameLocked.value = !!ride.passengerId;
  pickup.value = ride.pickup || pickup.value;
  pickupQuery.value = ride.pickup?.name || ride.pickup?.address || '';
  destination.value = ride.destination || destination.value;
  destinationQuery.value = ride.destination?.name || ride.destination?.address || '';
  bookingNotes.value = '';
  void quoteFare();
  toastStore.push({ title: 'Editing booking', description: 'Update the form, then save changes.', variant: 'info' });
}

let unbindRealtime = [];
let refreshTimer = null;
async function connectRealtime() {
  try {
    await realtimeService.connect(tenantStore.activeCompanyId);
    realtimeStatus.value = realtimeService.getConnectionInfo().mode === 'ably' ? 'Ably live' : 'Polling';
  } catch {
    realtimeStatus.value = 'Polling';
  }
}

onMounted(() => {
  void loadDispatchData();
  void quoteFare();
  void connectRealtime();
  const events = ['ride:requested', 'ride:accepted', 'ride:rejected', 'ride:expired', 'ride:assigned', 'ride:cancelled', 'ride:arriving', 'ride:arrived', 'ride:started', 'ride:completed', 'driver:presence'];
  unbindRealtime = events.map((event) => realtimeService.on(event, () => { void loadDispatchData(); }));
  refreshTimer = setInterval(() => { void loadDispatchData(); }, 10000);
});
onBeforeUnmount(() => {
  unbindRealtime.forEach((unbind) => unbind());
  clearInterval(refreshTimer);
  void realtimeService.disconnect();
  clearTimeout(pickupTimer);
  clearTimeout(destTimer);
});
watch(() => tenantStore.activeCompanyId, () => {
  void loadDispatchData();
  void connectRealtime();
});
</script>

<template>
  <div class="space-y-4">
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-7">
      <div class="rounded-xl border border-neutral-200 bg-white px-4 py-3 dark:border-neutral-800 dark:bg-neutral-900"><div class="text-xs font-semibold text-neutral-700 dark:text-neutral-200">Total bookings</div><div class="mt-1 font-display text-lg font-bold tabular-nums">{{ stats.total }}</div></div>
      <div class="rounded-xl border border-neutral-200 bg-white px-4 py-3 dark:border-neutral-800 dark:bg-neutral-900"><div class="text-xs font-semibold text-neutral-700 dark:text-neutral-200">Active</div><div class="mt-1 font-display text-lg font-bold tabular-nums text-amber-700 dark:text-amber-300">{{ stats.active }}</div></div>
      <div class="rounded-xl border border-neutral-200 bg-white px-4 py-3 dark:border-neutral-800 dark:bg-neutral-900"><div class="text-xs font-semibold text-neutral-700 dark:text-neutral-200">Available</div><div class="mt-1 font-display text-lg font-bold tabular-nums text-emerald-700 dark:text-emerald-300">{{ stats.available }}</div></div>
      <div class="rounded-xl border border-neutral-200 bg-white px-4 py-3 dark:border-neutral-800 dark:bg-neutral-900"><div class="text-xs font-semibold text-neutral-700 dark:text-neutral-200">Online drivers</div><div class="mt-1 font-display text-lg font-bold tabular-nums text-emerald-700 dark:text-emerald-300">{{ stats.online }}</div></div>
      <div class="rounded-xl border border-neutral-200 bg-white px-4 py-3 dark:border-neutral-800 dark:bg-neutral-900"><div class="text-xs font-semibold text-neutral-700 dark:text-neutral-200">Drivers on trip</div><div class="mt-1 font-display text-lg font-bold tabular-nums">{{ stats.onTrip }}</div></div>
      <div class="rounded-xl border border-neutral-200 bg-white px-4 py-3 dark:border-neutral-800 dark:bg-neutral-900"><div class="text-xs font-semibold text-neutral-700 dark:text-neutral-200">Completed</div><div class="mt-1 font-display text-lg font-bold tabular-nums text-emerald-700 dark:text-emerald-300">{{ stats.completed }}</div></div>
      <div class="rounded-xl border border-neutral-200 bg-white px-4 py-3 dark:border-neutral-800 dark:bg-neutral-900"><div class="text-xs font-semibold text-neutral-700 dark:text-neutral-200">Cancelled</div><div class="mt-1 font-display text-lg font-bold tabular-nums text-red-700 dark:text-red-300">{{ stats.cancelled }}</div></div>
    </div>

    <div class="flex items-center justify-between rounded-lg border border-neutral-200 bg-white px-3 py-2 text-xs dark:border-neutral-800 dark:bg-neutral-900">
      <span class="font-semibold text-neutral-700 dark:text-neutral-200">{{ loading ? 'Refreshing live dispatch data...' : 'Dispatch data is current' }}</span>
      <span class="rounded-full px-2 py-1 font-bold" :class="realtimeStatus === 'Ably live' ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300'">{{ realtimeStatus }}</span>
    </div>
    <div v-if="loadError" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs font-semibold text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300">{{ loadError }}</div>

    <div class="grid gap-4 xl:grid-cols-12 xl:items-start">
      <div class="space-y-4 xl:col-span-4">
        <div class="rounded-xl border border-neutral-200 bg-white p-4 dark:border-neutral-800 dark:bg-neutral-900">
                    <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">Create Ride Booking</h2>

          <div class="mt-3 space-y-2">
            <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">Passenger phone number (Ethiopia)</label>
            <div class="flex gap-2 items-stretch">
              <span class="inline-flex items-center rounded-lg border border-neutral-300 bg-neutral-100 px-3 text-xs font-semibold text-neutral-700 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200">+251</span>
              <input :value="passengerPhoneLocal" @input="onPhoneInput" inputmode="numeric" maxlength="9" placeholder="9XXXXXXXX (no leading 0)" class="flex-1 rounded-lg border border-neutral-300 bg-neutral-50 py-2 px-3 text-xs text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" @keyup.enter="lookupPassenger" />
              <button type="button" @click="lookupPassenger" class="rounded-lg bg-emerald-700 px-3 py-2 text-xs font-bold text-white" :disabled="lookupLoading">{{ lookupLoading ? '...' : 'Lookup' }}</button>
            </div>
            <p class="text-[11px] text-neutral-500">Only numbers starting with 9 or 7 (9 digits). Do not enter a leading 0.</p>
          </div>

          <div class="mt-3 grid grid-cols-2 gap-2">
            <div>
              <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">First name</label>
              <input v-model="passengerFirstName" type="text" :readonly="passengerNameLocked" :class="passengerNameLocked ? 'bg-neutral-200 dark:bg-neutral-800' : 'bg-neutral-50 dark:bg-neutral-950'" placeholder="First name" class="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 text-xs text-neutral-950 dark:border-neutral-700 dark:text-white" />
            </div>
            <div>
              <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">Last name</label>
              <input v-model="passengerLastName" type="text" :readonly="passengerNameLocked" :class="passengerNameLocked ? 'bg-neutral-200 dark:bg-neutral-800' : 'bg-neutral-50 dark:bg-neutral-950'" placeholder="Last name" class="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 text-xs text-neutral-950 dark:border-neutral-700 dark:text-white" />
            </div>
          </div>
          <div v-if="selectedPassenger" class="mt-2 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs dark:border-emerald-900 dark:bg-emerald-950/30">
            <div class="font-bold text-emerald-900 dark:text-emerald-200">{{ selectedPassenger.name }}</div>
            <div class="text-emerald-800 dark:text-emerald-300">{{ selectedPassenger.phone }} <span v-if="selectedPassenger.totalRides"> - {{ selectedPassenger.totalRides }} rides</span></div>
          </div>
          <div v-else-if="isValidEthiopianPhone" class="mt-2 text-[11px] text-amber-700 dark:text-amber-300">Passenger not found. Enter first and last name; they will be saved when you create the booking.</div>

          <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">{{ t('dispatch.pickupLocation') }}</label>
              <input v-model="pickupQuery" type="text" :placeholder="pickup.address || 'Search pickup place'" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
              <div v-if="pickupResults.length" class="absolute z-20 mt-1 max-h-44 w-full overflow-auto rounded-lg border border-neutral-200 bg-white shadow-lg dark:border-neutral-700 dark:bg-neutral-900">
                <button v-for="p in pickupResults" :key="p.id" type="button" @click="choosePickup(p)" class="block w-full px-3 py-2 text-left text-xs hover:bg-neutral-50 dark:hover:bg-neutral-800">
                  <div class="font-semibold">{{ p.name }}</div>
                  <div class="text-[11px] text-neutral-500">{{ p.category }} · {{ Number(p.latitude).toFixed(5) }}, {{ Number(p.longitude).toFixed(5) }}</div>
                </button>
              </div>
              <div class="mt-1 text-[11px] text-neutral-500"><MapPin class="mr-1 inline h-3 w-3" />{{ pickup.name }} ({{ pickup.lat?.toFixed?.(5) }}, {{ pickup.lng?.toFixed?.(5) }})</div>
            </div>
            <div class="relative">
              <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">{{ t('dispatch.destinationLocation') }}</label>
              <input v-model="destinationQuery" type="text" :placeholder="destination.address || 'Search destination place'" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
              <div v-if="destinationResults.length" class="absolute z-20 mt-1 max-h-44 w-full overflow-auto rounded-lg border border-neutral-200 bg-white shadow-lg dark:border-neutral-700 dark:bg-neutral-900">
                <button v-for="p in destinationResults" :key="p.id" type="button" @click="chooseDestination(p)" class="block w-full px-3 py-2 text-left text-xs hover:bg-neutral-50 dark:hover:bg-neutral-800">
                  <div class="font-semibold">{{ p.name }}</div>
                  <div class="text-[11px] text-neutral-500">{{ p.category }} · {{ Number(p.latitude).toFixed(5) }}, {{ Number(p.longitude).toFixed(5) }}</div>
                </button>
              </div>
              <div class="mt-1 text-[11px] text-neutral-500"><MapPin class="mr-1 inline h-3 w-3" />{{ destination.name }} ({{ destination.lat?.toFixed?.(5) }}, {{ destination.lng?.toFixed?.(5) }})</div>
            </div>

            <div>
              <label class="block text-xs font-semibold text-neutral-800 dark:text-neutral-200">Dispatcher notes</label>
              <textarea v-model="bookingNotes" rows="2" placeholder="Landmark, passenger instructions..." class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"></textarea>
            </div>
          </div>

          <div class="mt-4 grid grid-cols-3 gap-2 border-t border-neutral-200 pt-3 text-xs dark:border-neutral-800">
            <div><div class="font-medium text-neutral-700 dark:text-neutral-300">{{ t('dispatch.distance') }}</div><div class="font-bold text-neutral-950 dark:text-white tabular-nums">{{ fareQuote.distanceKm || 0 }} {{ t('app.km') }}</div></div>
            <div><div class="font-medium text-neutral-700 dark:text-neutral-300">{{ t('dispatch.duration') }}</div><div class="font-bold text-neutral-950 dark:text-white tabular-nums">{{ fareQuote.durationMin || 0 }} {{ t('app.min') }}</div></div>
            <div><div class="font-medium text-neutral-700 dark:text-neutral-300">{{ t('dispatch.farePreview') }}</div><div class="font-bold text-amber-800 dark:text-amber-300 tabular-nums">{{ formatCurrency(fareQuote.fareAmount || 0, tenantStore.branding.currency) }}</div></div>
          </div>

          <div v-if="editingBookingId" class="mt-4 grid grid-cols-2 gap-2">
            <button type="button" @click="editingBookingId=null" class="rounded-lg border border-neutral-300 py-2.5 text-xs font-bold text-neutral-700 dark:border-neutral-700 dark:text-neutral-200">Cancel edit</button>
            <button type="button" @click="handleEditBooking(selectedBooking)" class="rounded-lg bg-blue-700 py-2.5 text-xs font-bold text-white hover:bg-blue-800">Save changes</button>
          </div>
          <button v-else type="button" @click="handleCreateBooking" :disabled="creating" class="mt-4 w-full rounded-lg bg-neutral-950 py-2.5 text-xs font-bold text-amber-300 hover:bg-neutral-800 disabled:opacity-60 dark:bg-amber-400 dark:text-neutral-950 dark:hover:bg-amber-300">{{ creating ? 'Creating...' : t('dispatch.createBooking') }}</button>
        </div>

        <div class="rounded-xl border border-neutral-200 bg-white p-4 dark:border-neutral-800 dark:bg-neutral-900">
          <h3 class="font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('dispatch.activeBookings') }}</h3>
          <div class="mt-3 max-h-72 space-y-2.5 overflow-y-auto overscroll-contain pr-1">
            <div v-for="ride in activeQueue" :key="ride.id" @click="selectedBookingId = ride.id" class="cursor-pointer rounded-lg border p-3 text-xs transition-colors" :class="selectedBooking?.id === ride.id ? 'border-amber-500 bg-amber-50/60 dark:bg-amber-950/30' : 'border-neutral-200 hover:bg-neutral-50 dark:border-neutral-800 dark:hover:bg-neutral-800/50'">
              <div class="flex items-center justify-between gap-2"><span class="font-bold text-neutral-950 dark:text-white">{{ ride.reference }}</span><StatusLabel :status="ride.status" /></div>
              <div class="mt-1 font-semibold text-neutral-900 dark:text-neutral-100">{{ ride.passengerName }} <a :href="`tel:${ride.passengerPhone}`" @click.stop class="font-normal text-emerald-700 hover:underline dark:text-emerald-300">{{ ride.passengerPhone }}</a></div>
              <div class="mt-0.5 truncate font-medium text-neutral-700 dark:text-neutral-300">{{ ride.pickup?.address || ride.pickup?.name }} → {{ ride.destination?.address || ride.destination?.name }}</div>
              <div class="mt-2 flex items-center justify-between gap-2">
                <span class="font-medium text-neutral-700 dark:text-neutral-300">{{ ride.driverName ? `${ride.driverName} (${ride.driverPlate || ''})` : t('statuses.searching') }}</span>
                <div class="flex gap-2">
                  <button v-if="['pending','searching'].includes(ride.status)" type="button" @click.stop="startEditBooking(ride)" class="font-semibold text-blue-700 hover:underline dark:text-blue-300">Edit</button>
                  <button v-if="['searching','pending','driver_assigned','accepted'].includes(ride.status)" type="button" @click.stop="handleRetryBooking(ride.id)" class="font-semibold text-amber-700 hover:underline dark:text-amber-300">Retry</button>
                  <button type="button" @click.stop="handleCancelBooking(ride.id)" class="font-semibold text-red-700 hover:underline dark:text-red-300">{{ t('app.cancel') }}</button>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="xl:col-span-5 flex flex-col">
        <div class="mb-2 flex items-center gap-2 text-xs">
          <span class="font-semibold text-neutral-700 dark:text-neutral-300">Map pick mode:</span>
          <button type="button" @click="pickMode='pickup'" :class="pickMode==='pickup' ? 'bg-emerald-700 text-white' : 'bg-neutral-100 dark:bg-neutral-800'" class="rounded px-2 py-1 font-semibold">Pickup</button>
          <button type="button" @click="pickMode='destination'" :class="pickMode==='destination' ? 'bg-red-600 text-white' : 'bg-neutral-100 dark:bg-neutral-800'" class="rounded px-2 py-1 font-semibold">Dropoff</button>
          <span class="text-neutral-500">Click map to set {{ pickMode }}</span>
        </div>
        <DispatchMap :drivers="drivers" :rides="rides" :selected-driver-id="selectedDriverId" :pickup="selectedBooking ? (selectedBooking.pickup || pickup) : pickup" :destination="selectedBooking ? (selectedBooking.destination || destination) : destination" @select-driver="(d) => (selectedDriverId = d.id)" @map-click="handleMapClick" />
      </div>

      <div class="flex flex-col rounded-xl border border-neutral-200 bg-white p-4 xl:col-span-3 dark:border-neutral-800 dark:bg-neutral-900">
        <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('dispatch.availableDrivers') }}</h2>
        <div class="relative mt-3">
          <Search class="pointer-events-none absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-neutral-700 dark:text-neutral-300" />
          <input v-model="driverSearch" type="text" :placeholder="t('app.search')" class="w-full rounded-lg border border-neutral-300 bg-neutral-50 py-1.5 pl-8 pr-3 text-xs text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
        </div>
        <div class="mt-3 max-h-[600px] space-y-2.5 overflow-y-auto overscroll-contain pr-1">
          <div v-for="drv in nearbyDrivers" :key="drv.id" @click="selectedDriverId = drv.id" class="cursor-pointer rounded-lg border p-3 text-xs transition-colors" :class="selectedDriverId === drv.id ? 'border-amber-500 bg-amber-50/60 dark:bg-amber-950/30' : 'border-neutral-200 hover:bg-neutral-50 dark:border-neutral-800 dark:hover:bg-neutral-800/50'">
            <div class="flex items-start gap-2.5">
              <img v-if="drv.avatarUrl" :src="drv.avatarUrl" :alt="drv.name" referrerPolicy="no-referrer" class="h-9 w-9 shrink-0 rounded-full object-cover border border-neutral-300 dark:border-neutral-700" />
              <div v-else class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-neutral-900 text-[11px] font-bold text-amber-300">{{ (drv.name || 'DR').slice(0, 2).toUpperCase() }}</div>
              <div class="min-w-0 flex-1">
                <div class="flex items-center justify-between gap-1"><span class="truncate font-bold text-neutral-950 dark:text-white">{{ drv.name }}</span><StatusLabel :status="drv.availability" /></div>
                <div class="mt-0.5 font-medium text-neutral-800 dark:text-neutral-200">{{ drv.vehicleModel }} · {{ drv.plateNumber }}</div>
                <div class="mt-1 flex items-center gap-2 text-[11px] font-medium text-neutral-700 dark:text-neutral-300 tabular-nums"><span class="inline-flex items-center gap-1"><Navigation class="h-3 w-3" />{{ drv.distanceFromPickup ?? '—' }} km {{ t('dispatch.away') }}</span><span>·</span><span>{{ t('dispatch.lastUpdated') }} {{ formatShortTime(drv.lastLocationAt) }}</span></div>
                <div class="mt-2 flex items-center justify-between gap-2">
                  <a :href="`tel:${drv.phone}`" @click.stop class="inline-flex items-center gap-1 text-[11px] font-medium text-emerald-700 hover:underline dark:text-emerald-300"><Phone class="h-3 w-3" />{{ drv.phone }}</a>
                  <button v-if="selectedBooking" type="button" @click.stop="handleAssignToActive(drv)" class="rounded-md bg-neutral-950 px-2.5 py-1 text-[11px] font-bold text-amber-300 hover:bg-neutral-800 dark:bg-amber-400 dark:text-neutral-950">{{ selectedBooking.driverId ? t('dispatch.reassignDriver') : t('dispatch.assignDriver') }}</button>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

    <div class="rounded-xl border border-neutral-200 bg-white p-4 dark:border-neutral-800 dark:bg-neutral-900">
      <h3 class="font-display text-sm font-bold text-neutral-950 dark:text-white">Live dispatch board</h3>
      <div class="mt-3 grid gap-3 md:grid-cols-2 xl:grid-cols-5">
        <div v-for="lane in lanes" :key="lane.key" class="rounded-lg border border-neutral-200 p-3 dark:border-neutral-800">
          <div class="flex items-center justify-between"><div class="text-xs font-bold text-neutral-800 dark:text-neutral-200">{{ lane.label }}</div><div class="text-xs font-bold text-neutral-500">{{ lane.items.length }}</div></div>
          <div class="mt-2 space-y-2">
            <button v-for="r in lane.items" :key="r.id" type="button" @click="selectedBookingId=r.id" class="w-full rounded-md border border-neutral-200 px-2 py-2 text-left text-[11px] hover:bg-neutral-50 dark:border-neutral-700 dark:hover:bg-neutral-800">
              <div class="flex items-center justify-between gap-2"><span class="font-bold">{{ r.reference || r.id }}</span><StatusLabel :status="r.status" /></div>
              <div class="mt-1 truncate text-neutral-700 dark:text-neutral-300">{{ r.passengerName }} ? {{ r.pickup?.name || r.pickup?.address }}</div>
              <div class="mt-1 truncate text-neutral-500">{{ r.driverName || 'No driver assigned' }}</div>
            </button>
            <div v-if="lane.items.length===0" class="rounded-md bg-neutral-50 px-2 py-3 text-center text-[11px] text-neutral-500 dark:bg-neutral-950">No bookings</div>
          </div>
        </div>
      </div>
    </div>
</template>
