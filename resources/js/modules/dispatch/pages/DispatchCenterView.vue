<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import { Search, User, Phone, MapPin, Navigation, Calculator, CheckCircle2, AlertCircle, Loader2, X, Clock, Package, Droplets, Send, RefreshCw, Star, BellRing } from 'lucide-vue-next';
import { dispatchService } from '../services/dispatchService';
import { placeService } from '@/modules/places/services/placeService';
import LeafletMap from '@/components/maps/LeafletMap.vue';
import { realtimeService } from '@/services/realtime';

// --- Passenger State ---
const localPhone = ref('');
const firstName = ref('');
const lastName = ref('');
const passengerLoading = ref(false);
const passengerFound = ref(null); // holds found passenger object
const passengerSearchTimer = ref(null);
const showPassengerDropdown = ref(false);
const passengerSuggestions = ref([]);

const fullPhone = computed(() => {
  const cleaned = localPhone.value.replace(/\D/g, '');
  return '+251' + cleaned;
});

const isPhoneValid = computed(() => {
  return /^[79]\d{8}$/.test(localPhone.value.replace(/\D/g, ''));
});

const phoneError = computed(() => {
  const digits = localPhone.value.replace(/\D/g, '');
  if (digits.length === 0) return '';
  if (digits.length > 0 && digits[0] !== '9' && digits[0] !== '7') {
    return 'Must start with 9 or 7 after the country code';
  }
  if (digits.length > 0 && digits.length < 9) {
    return `Enter ${9 - digits.length} more digits`;
  }
  if (digits.length > 9) {
    return 'Too many digits (max 9 after +251)';
  }
  return '';
});

// --- Places State ---
const pickupSearch = ref('');
const destinationSearch = ref('');
const pickupPlace = ref(null); // { id, name, lat, lng }
const destinationPlace = ref(null);

const pickupSuggestions = ref([]);
const destinationSuggestions = ref([]);
const showPickupDropdown = ref(false);
const showDestinationDropdown = ref(false);
const placesLoadingPickup = ref(false);
const placesLoadingDestination = ref(false);

let pickupTimer = ref(null);
let destinationTimer = ref(null);

// Reverse geo for map clicks? We can just use coords if clicked, but prefer search.
// For map click handling:
let activePinTarget = ref('pickup'); // for map click: 'pickup' or 'destination'

const handleMapClick = (coords) => {
  if (activePinTarget.value === 'pickup') {
    pickupPlace.value = { name: `Map pin (${coords.lat.toFixed(4)}, ${coords.lng.toFixed(4)})`, lat: coords.lat, lng: coords.lng };
    pickupSearch.value = pickupPlace.value.name;
  } else {
    destinationPlace.value = { name: `Map pin (${coords.lat.toFixed(4)}, ${coords.lng.toFixed(4)})`, lat: coords.lat, lng: coords.lng };
    destinationSearch.value = destinationPlace.value.name;
  }
  triggerQuote();
};

// --- Quote/Fare State ---
const quoteLoading = ref(false);
const quoteResult = ref(null); // { route: {distanceKm, durationMin, source, approximate}, fare: {...} }
const fareCategories = ref([]);
const selectedCategory = ref('ride_standard');
const driveType = ref('ride');
const paymentMethod = ref('cash');
const notes = ref('');

const driveTypes = [
  { value: 'ride', label: 'Ride', icon: 'Navigation', description: 'Passenger transport' },
  { value: 'delivery', label: 'Delivery', icon: 'Package', description: 'Package delivery' },
  { value: 'car_wash', label: 'Car Wash', icon: 'Droplets', description: 'Vehicle cleaning service' },
];

// --- Booking State ---
const bookingLoading = ref(false);
const bookingSuccess = ref(null);
const bookingError = ref('');
const bookingStatus = ref(null); // latest GET /dispatch/rides/{id}/status poll
let bookingStatusTimer = null;

// --- Driver Selection Dialog State ---
const showDriversDialog = ref(false);
const nearbyDrivers = ref([]); // drivers from GET rides/{id}/drivers + booking response
const driversLoading = ref(false);
const sendingTo = ref(null); // driverId currently being sent to, or 'all'
const dialogError = ref('');
const driverRadiusKm = ref('3'); // default 3km
const driverQuery = ref('');
const driverStatusFilter = ref('all'); // all | online | on_trip
const hideStaleDrivers = ref(false);
const onlyGpsDrivers = ref(false);

// --- Stats ---
const stats = ref(null);

const loadStats = async () => {
  try {
    stats.value = await dispatchService.getStats();
  } catch (e) {
    console.warn('Could not load dispatch stats', e);
  }
};

// Watch local phone -> search passenger
watch(localPhone, (newVal) => {
  const digits = newVal.replace(/\D/g, '');
  // If input starts with 0, strip a leading 0 gracefully
  if (digits.startsWith('0')) {
    localPhone.value = digits.slice(1);
    return;
  }
  if (digits.length > 9) {
    localPhone.value = digits.slice(0, 9);
    return;
  }

  // Only search when at least 3 digits typed
  passengerFound.value = null;
  clearTimeout(passengerSearchTimer.value);

  if (digits.length >= 3) {
    passengerLoading.value = true;
    passengerSearchTimer.value = setTimeout(async () => {
      try {
        const results = await dispatchService.searchPassengers(digits);
        passengerSuggestions.value = results;
        if (results.length > 0) {
          // Auto-complete with first result if exact phone match (9 digits) or top hit
          const match = results.find(r => r.phone === fullPhone.value) || results[0];
          if (match && digits.length >= 9) {
            passengerFound.value = match;
            firstName.value = match.firstName || '';
            lastName.value = match.lastName || '';
          }
          showPassengerDropdown.value = true;
        } else {
          showPassengerDropdown.value = false;
        }
      } catch (e) {
        console.warn(e);
      } finally {
        passengerLoading.value = false;
      }
    }, 300);
  } else {
    showPassengerDropdown.value = false;
  }
});

const selectPassenger = (p) => {
  passengerFound.value = p;
  firstName.value = p.firstName || '';
  lastName.value = p.lastName || '';
  // Normalize phone UI to local part
  if (p.phone) {
    localPhone.value = p.phone.replace('+251', '').replace(/\D/g, '');
  }
  showPassengerDropdown.value = false;
};

// Places search watchers
watch(pickupSearch, (val) => {
  clearTimeout(pickupTimer.value);
  if (pickupPlace.value && pickupSearch.value === pickupPlace.value.name) return; // already selected

  if (val.length < 2) {
    pickupSuggestions.value = [];
    showPickupDropdown.value = false;
    if (val === '') pickupPlace.value = null;
    return;
  }
  placesLoadingPickup.value = true;
  pickupTimer.value = setTimeout(async () => {
    try {
      const res = await placeService.list({ q: val, per_page: 10 });
      pickupSuggestions.value = res.items || [];
      showPickupDropdown.value = true;
    } catch (e) {
      console.warn(e);
    } finally {
      placesLoadingPickup.value = false;
    }
  }, 300);
});

watch(destinationSearch, (val) => {
  clearTimeout(destinationTimer.value);
  if (destinationPlace.value && destinationSearch.value === destinationPlace.value.name) return;

  if (val.length < 2) {
    destinationSuggestions.value = [];
    showDestinationDropdown.value = false;
    if (val === '') destinationPlace.value = null;
    return;
  }
  placesLoadingDestination.value = true;
  destinationTimer.value = setTimeout(async () => {
    try {
      const res = await placeService.list({ q: val, per_page: 10 });
      destinationSuggestions.value = res.items || [];
      showDestinationDropdown.value = true;
    } catch (e) {
      console.warn(e);
    } finally {
      placesLoadingDestination.value = false;
    }
  }, 300);
});

const selectPickup = (place) => {
  pickupPlace.value = { id: place.id, name: place.name, lat: parseFloat(place.latitude || place.lat), lng: parseFloat(place.longitude || place.lng) };
  pickupSearch.value = place.name;
  showPickupDropdown.value = false;
  triggerQuote();
};

const selectDestination = (place) => {
  destinationPlace.value = { id: place.id, name: place.name, lat: parseFloat(place.latitude || place.lat), lng: parseFloat(place.longitude || place.lng) };
  destinationSearch.value = place.name;
  showDestinationDropdown.value = false;
  triggerQuote();
};

const triggerQuote = async () => {
  if (pickupPlace.value?.lat == null || destinationPlace.value?.lat == null) {
    quoteResult.value = null;
    return;
  }
  quoteLoading.value = true;
  try {
    const res = await dispatchService.estimateQuote(
      { lat: pickupPlace.value.lat, lng: pickupPlace.value.lng },
      { lat: destinationPlace.value.lat, lng: destinationPlace.value.lng },
      selectedCategory.value
    );
    quoteResult.value = res;
  } catch (e) {
    console.warn('Quote failed', e);
    quoteResult.value = null;
  } finally {
    quoteLoading.value = false;
  }
};

watch(selectedCategory, () => {
  triggerQuote();
});

// --- Booking Submit ---
const submitBooking = async () => {
  bookingError.value = '';
  bookingSuccess.value = null;

  if (!isPhoneValid.value) {
    bookingError.value = 'Please enter a valid phone number (9 digits starting with 9 or 7).';
    return;
  }
  if (!firstName.value.trim() || !lastName.value.trim()) {
    bookingError.value = 'First name and last name are required.';
    return;
  }
  if (!pickupPlace.value || !destinationPlace.value) {
    bookingError.value = 'Please select pickup and drop-off locations from the database or map.';
    return;
  }

  bookingLoading.value = true;
  try {
    const payload = {
      requestId: 'dispatch_' + Date.now() + '_' + Math.random().toString(36).slice(2, 6),
      firstName: firstName.value.trim(),
      lastName: lastName.value.trim(),
      phone: fullPhone.value,
      pickup: {
        name: pickupPlace.value.name,
        placeId: pickupPlace.value.id || null,
        lat: pickupPlace.value.lat,
        lng: pickupPlace.value.lng,
      },
      destination: {
        name: destinationPlace.value.name,
        placeId: destinationPlace.value.id || null,
        lat: destinationPlace.value.lat,
        lng: destinationPlace.value.lng,
      },
      category: selectedCategory.value,
      driveType: driveType.value,
      paymentMethod: paymentMethod.value,
      notes: notes.value || null,
    };

    const res = await dispatchService.storeRide(payload);
    bookingSuccess.value = res.data;
    // Booking no longer auto-offers: the dispatcher picks who receives the
    // request from the online-driver dialog (backend returns the eligible
    // nearby list under `drivers` so the dialog opens instantly).
    nearbyDrivers.value = Array.isArray(res.drivers) ? res.drivers : [];
    dialogError.value = '';
    showDriversDialog.value = true;
    loadStats();
    startBookingStatusPolling(res.data?.id);
  } catch (e) {
    const d = e.response?.data;
    const parts = [d?.message || e.message || 'Booking failed. Please try again.'];
    if (e.response?.status) parts.push(`(HTTP ${e.response.status})`);
    if (d?.exception) parts.push(String(d.exception));
    if (d?.error && typeof d.error === 'string') parts.push(d.error);
    bookingError.value = parts.filter(Boolean).join(' ');
    console.error(e);
  } finally {
    bookingLoading.value = false;
  }
};

// --- Live dispatch status (searching -> offered -> accepted) ---
const stopBookingStatusPolling = () => {
  if (bookingStatusTimer) {
    clearInterval(bookingStatusTimer);
    bookingStatusTimer = null;
  }
};

const loadBookingStatus = async (rideId = bookingSuccess.value?.id || bookingStatus.value?.rideId) => {
  if (!rideId) return null;
  try {
    const data = await dispatchService.getRideStatus(rideId);
    if (!data) return null;
    bookingStatus.value = data;
    // Terminal states: accepted driver, or ride left the searching flow.
    if (data.status === 'accepted' || data.driver || !['searching', 'pending'].includes(data.status)) {
      stopBookingStatusPolling();
      loadStats();
    }
    return data;
  } catch (e) {
    console.warn('Could not poll dispatch status', e);
    return null;
  }
};

const startBookingStatusPolling = (rideId) => {
  stopBookingStatusPolling();
  if (!rideId) return;
  bookingStatus.value = null;
  const tick = async () => { await loadBookingStatus(rideId); };
  void tick();
  bookingStatusTimer = setInterval(tick, 4000);
};

// --- Driver Dialog Actions ---
const refreshNearbyDrivers = async ({ silent = false } = {}) => {
  const rideId = bookingSuccess.value?.id || bookingStatus.value?.rideId;
  if (!rideId) return;
  if (!silent) {
    driversLoading.value = true;
    dialogError.value = '';
  }
  try {
    const params = { radius_km: driverRadiusKm.value, q: driverQuery.value || undefined, status: driverStatusFilter.value };
    const data = await dispatchService.getNearbyDrivers(rideId, params);
    nearbyDrivers.value = data?.drivers || [];
    if (!silent) dialogError.value = '';
  } catch (e) {
    if (!silent) dialogError.value = e.response?.data?.message || 'Could not refresh nearby drivers.';
  } finally {
    if (!silent) driversLoading.value = false;
  }
};

// Latest offer per driver from the status poll (rideStatus.offers[]), so the
// dialog can show live pending/rejected/expired/accepted states per driver.
const offerByDriverId = computed(() => {
  const map = {};
  for (const offer of bookingStatus.value?.offers || []) {
    map[offer.driverId] = offer;
  }
  return map;
});

const sendRequestToDriver = async (driver) => {
  const rideId = bookingSuccess.value?.id || bookingStatus.value?.rideId;
  if (!rideId || sendingTo.value) return;
  sendingTo.value = driver.id;
  dialogError.value = '';
  try {
    await dispatchService.sendOffer(rideId, { driverId: driver.id });
    // Refresh both lists: status poll updates offer states, dialog list refresh
    // drops this driver (no longer eligible for a new offer on this ride).
    bookingStatus.value = await dispatchService.getRideStatus(rideId);
    try {
      const params = { radius_km: driverRadiusKm.value, q: driverQuery.value || undefined, status: driverStatusFilter.value };
      const data = await dispatchService.getNearbyDrivers(rideId, params);
      nearbyDrivers.value = data?.drivers || [];
    } catch (_) { /* keep current list; status poll is the source of truth */ }
  } catch (e) {
    dialogError.value = e.response?.data?.message || 'Could not send request to this driver.';
  } finally {
    sendingTo.value = null;
  }
};

const sendRequestToAll = async () => {
  const rideId = bookingSuccess.value?.id || bookingStatus.value?.rideId;
  if (!rideId || sendingTo.value) return;
  const count = availableDriverCount.value;
  if (!count) return;
  const ok = window.confirm(`Send this trip request to ${count} online driver${count === 1 ? '' : 's'}?`);
  if (!ok) return;
  sendingTo.value = 'all';
  dialogError.value = '';
  try {
    await dispatchService.sendOffer(rideId, { all: true });
    await loadBookingStatus(rideId);
    await refreshNearbyDrivers({ silent: true });
  } catch (e) {
    dialogError.value = e.response?.data?.message || 'Could not send request to all drivers.';
  } finally {
    sendingTo.value = null;
  }
};

const autoDispatch = ref(false);
const autoDispatchBusy = ref(false);
const lastAutoOfferAt = ref(0);

const showCancelConfirm = ref(false);
const acceptedDismissSec = ref(10);
let acceptedDismissTimer = null;
const stopAcceptedDismiss = () => { if (acceptedDismissTimer) { clearInterval(acceptedDismissTimer); acceptedDismissTimer = null; } };
const searchElapsedSec = ref(0);
let searchTimer = null;
const stopSearchTimer = () => { if (searchTimer) { clearInterval(searchTimer); searchTimer = null; } };
const startSearchTimer = () => { stopSearchTimer(); searchElapsedSec.value = 0; searchTimer = setInterval(() => { searchElapsedSec.value += 1; }, 1000); };
const searchRemainingLabel = computed(() => {
  const remaining = Math.max(0, 180 - searchElapsedSec.value);
  const m = String(Math.floor(remaining / 60)).padStart(2, '0');
  const s = String(remaining % 60).padStart(2, '0');
  return `${m}:${s}`;
});

const cancelDispatchRide = async () => {
  if (!bookingStatus.value || ['cancelled', 'completed', 'in_progress'].includes(bookingStatus.value?.status)) return;
  showCancelConfirm.value = true;
};

const confirmCancelDispatchRide = async () => {
  const rideId = bookingSuccess.value?.id || bookingStatus.value?.rideId;
  if (!rideId || sendingTo.value || autoDispatchBusy.value) return;
  showCancelConfirm.value = false;
  dialogError.value = '';
  try {
    await dispatchService.cancelRide(rideId);
    autoDispatch.value = false;
    await loadBookingStatus(rideId);
    await refreshNearbyDrivers({ silent: true });
  } catch (e) {
    dialogError.value = e.response?.data?.message || 'Could not cancel ride.';
  }
};

const sendNextAuto = async ({ silentError = false } = {}) => {
  const rideId = bookingSuccess.value?.id || bookingStatus.value?.rideId;
  if (!rideId || autoDispatchBusy.value || sendingTo.value) return;
  const st = bookingStatus.value?.status;
  if (st && st !== 'searching') return;
  autoDispatchBusy.value = true;
  lastAutoOfferAt.value = Date.now();
  if (!silentError) dialogError.value = '';
  try {
    const res = await dispatchService.offerNext(rideId);
    if (res?.status === 'no_driver' && !silentError) {
      dialogError.value = 'No eligible online drivers available right now.';
    }
    await loadBookingStatus(rideId);
    await refreshNearbyDrivers({ silent: true });
  } catch (e) {
    if (!silentError) dialogError.value = e.response?.data?.message || 'Auto-dispatch could not send to next driver.';
  } finally {
    autoDispatchBusy.value = false;
  }
};

watch([autoDispatch, bookingStatus, sendingTo], async () => {
  if (!autoDispatch.value) return;
  const rideId = bookingSuccess.value?.id || bookingStatus.value?.rideId;
  if (!rideId) return;
  const st = bookingStatus.value?.status;
  if (st && st !== 'searching') { autoDispatch.value = false; return; }
  if (sendingTo.value || autoDispatchBusy.value) return;
  const offers = bookingStatus.value?.offers || [];
  const hasPending = offers.some((o) => o.status === 'pending' && (o.secondsRemaining ?? 0) > 0);
  if (!hasPending) {
    if (Date.now() - lastAutoOfferAt.value < 6000) return;
    lastAutoOfferAt.value = Date.now();
    await sendNextAuto({ silentError: true });
  }
});

const dispatchTimeline = computed(() => {
  const items = [];
  for (const t of (bookingStatus.value?.timeline || [])) {
    items.push({
      at: t.timestamp || t.at || null,
      label: `Ride ${String(t.status || 'update').replaceAll('_', ' ')}${t.actor ? ` · ${t.actor}` : ''}`,
      tone: t.status === 'cancelled' ? 'red' : (t.status === 'accepted' ? 'green' : 'neutral'),
    });
  }
  for (const o of (bookingStatus.value?.offers || [])) {
    const when = o.respondedAt || o.expiresAt || null;
    if (when) items.push({
      at: when,
      label: `Offer ${o.driverName || o.driverId}: ${o.status}${o.attempt ? ` (attempt ${o.attempt})` : ''}`,
      tone: o.status === 'accepted' ? 'green' : (o.status === 'pending' ? 'amber' : (o.status === 'rejected' ? 'red' : 'neutral')),
    });
  }
  return items
    .filter((i) => i.at)
    .sort((a, b) => new Date(b.at).getTime() - new Date(a.at).getTime())
    .slice(0, 8);
});

const pendingOfferCount = computed(() => {
  return (bookingStatus.value?.offers || []).filter((o) => o.status === 'pending').length;
});

const driverCounts = computed(() => {
  const list = nearbyDrivers.value || [];
  const online = list.filter((d) => d.online && !d.onTrip).length;
  const onTrip = list.filter((d) => d.onTrip).length;
  const offline = list.filter((d) => !d.online && !d.onTrip).length;
  return { total: list.length, online, onTrip, offline };
});
const availableDriverCount = computed(() => driverCounts.value.online);
const onTripNearbyCount = computed(() => driverCounts.value.onTrip);
const mapDrivers = computed(() =>
  filteredNearbyDrivers.value
    .filter((d) => Number.isFinite(Number(d.lat)) && Number.isFinite(Number(d.lng)))
    .map((d) => ({
      id: d.id,
      name: d.name,
      lat: Number(d.lat),
      lng: Number(d.lng),
      onTrip: !!d.onTrip,
      online: !!d.online,
    })),
);

const filteredNearbyDrivers = computed(() => {
  const s = driverStatusFilter.value;
  return (nearbyDrivers.value || []).filter((d) => {
    const isOnline = !!d.online && !d.onTrip;
    const isOnTrip = !!d.onTrip;
    const isOffline = !isOnline && !isOnTrip;
    if (s === 'online' && !isOnline) return false;
    if (s === 'on_trip' && !isOnTrip) return false;
    if (s === 'offline' && !isOffline) return false;
    if (onlyGpsDrivers.value && !(Number.isFinite(Number(d.lat)) && Number.isFinite(Number(d.lng)))) return false;
    if (hideStaleDrivers.value && d.locationStale) return false;
    return true;
  });
});

const formatCountdown = (seconds) => {
  if (seconds == null) return '3:00';
  const m = Math.floor(seconds / 60);
  const s = seconds % 60;
  return `${m}:${String(s).padStart(2, '0')}`;
};

const dispatchStatusText = computed(() => {
  if (bookingStatus.value) {
    const s = bookingStatus.value;
    if (s.driver) {
      return `Accepted by ${s.driver.name || 'a driver'}${s.driver.plate ? ` • ${s.driver.plate}` : ''}${s.driver.phone ? ` • ${s.driver.phone}` : ''}`;
    }
    const pending = (s.offers || []).filter((o) => o.status === 'pending');
    if (pending.length) {
      const first = pending[0];
      const name = first.driverName || 'a driver';
      const secs = first.secondsRemaining != null ? ` — expires in ${formatCountdown(first.secondsRemaining)}` : '';
      return pending.length === 1
        ? `Offer sent to ${name}${secs}`
        : `Offers sent to ${pending.length} drivers${secs} — first to accept wins`;
    }
    if (s.currentOffer) {
      const name = s.currentOffer.driverName || 'nearest driver';
      const km = s.currentOffer.distanceToPickupKm != null ? ` (${s.currentOffer.distanceToPickupKm} km away)` : '';
      const secs = s.currentOffer.secondsRemaining != null ? ` — expires in ${s.currentOffer.secondsRemaining}s` : '';
      return `Offer sent to ${name}${km}${secs}`;
    }
    if (s.status === 'searching') return 'Waiting for a driver to accept in Mekelle…';
    return `Status: ${s.status}`;
  }
  return 'Waiting for a driver to accept in Mekelle.';
});

const resetForm = () => {
  stopBookingStatusPolling();
  showDriversDialog.value = false;
  nearbyDrivers.value = [];
  sendingTo.value = null;
  dialogError.value = '';
  bookingStatus.value = null;
  localPhone.value = '';
  firstName.value = '';
  lastName.value = '';
  passengerFound.value = null;
  pickupSearch.value = '';
  destinationSearch.value = '';
  pickupPlace.value = null;
  destinationPlace.value = null;
  quoteResult.value = null;
  driveType.value = 'ride';
  notes.value = '';
  bookingSuccess.value = null;
};

const realtimeOffs = ref([]);
let statsTimer = null;

const stopStatsPolling = () => {
  if (statsTimer) { clearInterval(statsTimer); statsTimer = null; }
};

const applyDriverPresence = (payload) => {
  if (!payload) return;
  const id = String(payload.driverId ?? payload.id ?? '');
  if (!id) return;
  const onTrip = payload.onTrip === true || payload.availability === 'on_trip' || payload.availability === 'busy';
  const online = payload.isOnline === true || (payload.availability === 'online' && !onTrip);
  const idx = nearbyDrivers.value.findIndex((d) => String(d.id) === id);
  if (idx >= 0) {
    const prev = nearbyDrivers.value[idx];
    const next = {
      ...prev,
      status: onTrip ? 'on_trip' : (online ? 'online' : (payload.availability || prev.status || 'offline')),
      online,
      onTrip,
      activeTripId: payload.activeTripId ?? prev.activeTripId ?? null,
      lastLocationAt: payload.lastSeenAt ?? prev.lastLocationAt ?? null,
    };
    // If driver went offline and not on trip, remove from nearby list.
    if (!next.online && !next.onTrip) {
      nearbyDrivers.value = nearbyDrivers.value.filter((d) => String(d.id) !== id);
      return;
    }
    nearbyDrivers.value = nearbyDrivers.value.map((d) => String(d.id) === id ? next : d);
    return;
  }
  // New online/on-trip driver not in local list: fetch once to get full details.
  if ((online || onTrip) && (bookingSuccess.value?.id || bookingStatus.value?.rideId) && showDriversDialog.value) {
    refreshNearbyDrivers({ silent: true });
  }
};

const startStatsPolling = () => {
  stopStatsPolling();
  statsTimer = setInterval(() => {
    loadStats();
    // No full nearby-drivers refetch here; realtime updates the list.
  }, 15000);
};

let nearbyDriversTimer = null;
const stopNearbyDriversPolling = () => {
  if (nearbyDriversTimer) {
    clearInterval(nearbyDriversTimer);
    nearbyDriversTimer = null;
  }
};
const startNearbyDriversPolling = () => {
  stopNearbyDriversPolling();
  const tick = async () => {
    if (!showDriversDialog.value) return;
    await refreshNearbyDrivers({ silent: true });
  };
  void tick();
  nearbyDriversTimer = setInterval(tick, 5000);
};

let offerCountdownTimer = null;
const stopOfferCountdown = () => {
  if (offerCountdownTimer) { clearInterval(offerCountdownTimer); offerCountdownTimer = null; }
};
const startOfferCountdown = () => {
  stopOfferCountdown();
  offerCountdownTimer = setInterval(() => {
    const offers = bookingStatus.value?.offers;
    if (!Array.isArray(offers) || !offers.length) return;
    bookingStatus.value = {
      ...bookingStatus.value,
      offers: offers.map((o) => {
        if (o.status !== 'pending') return o;
        const sec = Math.max(0, Number(o.secondsRemaining ?? 0) - 1);
        return { ...o, secondsRemaining: sec, status: sec === 0 ? 'expired' : 'pending' };
      }),
    };
  }, 1000);
};

watch(showDriversDialog, (open) => {
  if (open) {
    startNearbyDriversPolling();
    startOfferCountdown();
    startSearchTimer();
  } else {
    stopNearbyDriversPolling();
    stopOfferCountdown();
    stopSearchTimer();
  }
});

watch(
  () => [bookingStatus.value?.status, bookingStatus.value?.driver?.id, showDriversDialog.value],
  () => {
    const accepted = !!bookingStatus.value?.driver || bookingStatus.value?.status === 'accepted';
    if (accepted && showDriversDialog.value) {
      stopSearchTimer();
      if (acceptedDismissTimer) return;
      acceptedDismissSec.value = 10;
      acceptedDismissTimer = setInterval(() => {
        acceptedDismissSec.value -= 1;
        if (acceptedDismissSec.value <= 0) {
          stopAcceptedDismiss();
          showDriversDialog.value = false;
          autoDispatch.value = false;
        }
      }, 1000);
    } else if (!accepted) {
      stopAcceptedDismiss();
      acceptedDismissSec.value = 10;
    }
  },
);

onMounted(() => {
  loadStats();
  startStatsPolling();
  realtimeOffs.value.push(realtimeService.on('driver:presence', (payload) => {
    applyDriverPresence(payload);
    loadStats();
    if (bookingSuccess.value?.id && showDriversDialog.value) {
      loadBookingStatus(bookingSuccess.value.id);
      refreshNearbyDrivers({ silent: true });
    }
  }));
  realtimeOffs.value.push(realtimeService.on('dispatch:update', (evt) => {
    const rideId = bookingSuccess.value?.id || bookingStatus.value?.rideId;
    const evtRideId = String(evt?.data?.rideId || '');
    if (rideId && evtRideId && String(rideId) !== evtRideId) return;
    if (rideId) {
      loadBookingStatus(rideId);
      if (showDriversDialog.value) refreshNearbyDrivers({ silent: true });
    }
    loadStats();
  }));
});

onUnmounted(() => {
  stopBookingStatusPolling();
  stopStatsPolling();
  stopNearbyDriversPolling();
  stopOfferCountdown();
  stopAcceptedDismiss();
  stopSearchTimer();
  realtimeOffs.value.forEach((off) => { if (typeof off === 'function') off(); });
  realtimeOffs.value = [];
});
</script>

<template>
  <div class="p-4 md:p-6 space-y-6 max-w-[1600px] mx-auto">
    <!-- Header -->
    <div class="flex flex-wrap items-center justify-end gap-4">
      <div v-if="stats" class="flex flex-wrap items-center gap-3">
        <div class="min-w-[120px] rounded-2xl border border-emerald-100/80 bg-white/90 px-4 py-3 shadow-sm backdrop-blur dark:border-emerald-900/40 dark:bg-neutral-900/90">
          <span class="block text-[10px] font-bold uppercase tracking-[0.16em] text-neutral-400">Active Rides</span>
          <span class="mt-1 block text-xl font-black text-neutral-900 dark:text-white">{{ stats.active }}</span>
        </div>
        <div class="min-w-[130px] rounded-2xl border border-emerald-100/80 bg-gradient-to-br from-emerald-50 to-white px-4 py-3 shadow-sm dark:border-emerald-900/40 dark:from-emerald-950/30 dark:to-neutral-900">
          <span class="block text-[10px] font-bold uppercase tracking-[0.16em] text-emerald-700/70 dark:text-emerald-400/70">Online</span>
          <span class="mt-1 block text-xl font-black text-emerald-600 dark:text-emerald-400">{{ stats.driversOnline }}</span>
        </div>
        <div class="min-w-[130px] rounded-2xl border border-amber-100/80 bg-gradient-to-br from-amber-50 to-white px-4 py-3 shadow-sm dark:border-amber-900/40 dark:from-amber-950/20 dark:to-neutral-900">
          <span class="block text-[10px] font-bold uppercase tracking-[0.16em] text-amber-700/70 dark:text-amber-400/70">On Trip</span>
          <span class="mt-1 block text-xl font-black text-amber-600 dark:text-amber-400">{{ stats.driversOnTrip ?? 0 }}</span>
        </div>
        <div class="min-w-[120px] rounded-2xl border border-neutral-200/80 bg-white/90 px-4 py-3 shadow-sm backdrop-blur dark:border-neutral-800 dark:bg-neutral-900/90">
          <span class="block text-[10px] font-bold uppercase tracking-[0.16em] text-neutral-400">Offline</span>
          <span class="mt-1 block text-xl font-black text-neutral-700 dark:text-neutral-200">{{ stats.driversOffline ?? 0 }}</span>
        </div>
        <div class="min-w-[140px] rounded-2xl border border-neutral-200/80 bg-white/90 px-4 py-3 shadow-sm backdrop-blur dark:border-neutral-800 dark:bg-neutral-900/90">
          <span class="block text-[10px] font-bold uppercase tracking-[0.16em] text-neutral-400">Completed Today</span>
          <span class="mt-1 block text-xl font-black text-neutral-900 dark:text-white">{{ stats.completedToday }}</span>
        </div>
      </div>
    </div>

    <div class="grid lg:grid-cols-12 gap-6 min-h-[70vh]">
      <!-- Left: Booking Form -->
      <div class="lg:col-span-5 space-y-6">

        <!-- Passenger Card -->
        <div class="overflow-hidden rounded-2xl border border-neutral-200/80 bg-white shadow-[0_10px_30px_-20px_rgba(15,23,42,0.35)] dark:border-neutral-800 dark:bg-neutral-900">
          <div class="flex items-center gap-2 border-b border-neutral-100 bg-gradient-to-r from-emerald-50/80 via-white to-white px-5 py-4 dark:border-neutral-800 dark:from-emerald-950/20 dark:via-neutral-900 dark:to-neutral-900">
            <User class="h-4 w-4 text-emerald-600" />
            <h2 class="font-bold text-sm uppercase tracking-wide text-neutral-700 dark:text-neutral-200">Passenger</h2>
            <div v-if="passengerFound" class="ml-auto flex items-center gap-1.5 text-xs bg-emerald-50 text-emerald-700 px-2 py-1 rounded-full border border-emerald-100 dark:bg-emerald-950/30 dark:border-emerald-900">
              <CheckCircle2 class="h-3.5 w-3.5" />
              Existing passenger • {{ passengerFound.totalRides }} rides
            </div>
          </div>

          <div class="p-5 space-y-4">
            <!-- Phone -->
            <div class="relative">
              <label class="block text-xs font-bold uppercase tracking-wider text-neutral-500 mb-1.5">Phone Number</label>
              <div class="flex rounded-xl border overflow-hidden focus-within:ring-2 focus-within:ring-emerald-500/20"
                   :class="phoneError ? 'border-red-300' : 'border-neutral-300 dark:border-neutral-700 focus-within:border-emerald-500'">
                <div class="bg-neutral-100 dark:bg-neutral-800 px-3 flex items-center font-mono font-bold text-neutral-600 dark:text-neutral-300 text-sm select-none">+251</div>
                <div class="relative flex-1">
                  <Phone class="absolute left-3 top-1/2 -translate-y-1/2 h-4 w-4 text-neutral-400" />
                  <input
                    v-model="localPhone"
                    type="tel"
                    inputmode="numeric"
                    placeholder="9XXXXXXXX (9 digits)"
                    class="w-full py-2.5 pl-9 pr-8 text-sm font-mono outline-none bg-transparent text-neutral-900 dark:text-white placeholder:text-neutral-400"
                    autocomplete="tel-national"
                  />
                  <Loader2 v-if="passengerLoading" class="absolute right-3 top-1/2 -translate-y-1/2 h-4 w-4 animate-spin text-emerald-500" />
                  <CheckCircle2 v-else-if="isPhoneValid" class="absolute right-3 top-1/2 -translate-y-1/2 h-4 w-4 text-emerald-500" />
                </div>
              </div>
              <p v-if="phoneError" class="text-xs text-red-500 mt-1 flex items-center gap-1"><AlertCircle class="h-3 w-3" /> {{ phoneError }}</p>

              <!-- Passenger suggestions dropdown -->
              <div v-if="showPassengerDropdown && passengerSuggestions.length"
                   class="absolute z-50 left-0 right-0 mt-1 bg-white dark:bg-neutral-800 border border-neutral-200 dark:border-neutral-700 rounded-xl shadow-xl overflow-hidden">
                <div class="px-3 py-2 text-[10px] font-bold uppercase tracking-wider text-neutral-400 bg-neutral-50 dark:bg-neutral-900/50">Matches from database</div>
                <button v-for="p in passengerSuggestions" :key="p.id"
                        @click="selectPassenger(p)"
                        class="w-full text-left px-3 py-2.5 hover:bg-emerald-50 dark:hover:bg-emerald-950/20 flex items-center justify-between border-b border-neutral-50 dark:border-neutral-800 last:border-0">
                  <div>
                    <div class="text-sm font-semibold text-neutral-900 dark:text-white">{{ p.firstName }} {{ p.lastName }}</div>
                    <div class="text-xs font-mono text-neutral-500">{{ p.phone }}</div>
                  </div>
                  <span class="text-xs text-neutral-400">{{ p.totalRides }} rides</span>
                </button>
              </div>
            </div>

            <!-- Names -->
            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="block text-xs font-bold uppercase tracking-wider text-neutral-500 mb-1.5">First Name</label>
                <input v-model="firstName" type="text" placeholder="First name"
                       :disabled="passengerFound !== null"
                       class="w-full rounded-xl border border-neutral-300 dark:border-neutral-700 bg-transparent px-3 py-2.5 text-sm outline-none focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/20 text-neutral-900 dark:text-white disabled:opacity-60 disabled:cursor-not-allowed" />
              </div>
              <div>
                <label class="block text-xs font-bold uppercase tracking-wider text-neutral-500 mb-1.5">Last Name</label>
                <input v-model="lastName" type="text" placeholder="Last name"
                       :disabled="passengerFound !== null"
                       class="w-full rounded-xl border border-neutral-300 dark:border-neutral-700 bg-transparent px-3 py-2.5 text-sm outline-none focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/20 text-neutral-900 dark:text-white disabled:opacity-60 disabled:cursor-not-allowed" />
              </div>
            </div>
            <p class="text-[11px] text-neutral-400 leading-relaxed">Type the phone number — if the passenger exists in the database, first & last name auto-fill. New numbers will be registered automatically on booking.</p>
          </div>
        </div>

        <!-- Route Card -->
        <div class="bg-white dark:bg-neutral-900 border border-neutral-200 dark:border-neutral-800 rounded-2xl shadow-sm overflow-hidden">
          <div class="px-5 py-4 border-b border-neutral-100 dark:border-neutral-800 bg-neutral-50/50 dark:bg-neutral-800/20 flex items-center justify-between">
            <div class="flex items-center gap-2">
              <MapPin class="h-4 w-4 text-emerald-600" />
              <h2 class="font-bold text-sm uppercase tracking-wide text-neutral-700 dark:text-neutral-200">Route</h2>
            </div>
            <div class="flex bg-neutral-100 dark:bg-neutral-800 rounded-lg p-0.5 text-xs font-bold">
              <button @click="activePinTarget = 'pickup'"
                      :class="activePinTarget === 'pickup' ? 'bg-emerald-600 text-white shadow' : 'text-neutral-500'"
                      class="px-2.5 py-1 rounded-md transition-colors">Pin: Pickup</button>
              <button @click="activePinTarget = 'destination'"
                      :class="activePinTarget === 'destination' ? 'bg-red-500 text-white shadow' : 'text-neutral-500'"
                      class="px-2.5 py-1 rounded-md transition-colors">Pin: Drop-off</button>
            </div>
          </div>

          <div class="p-5 space-y-4">
            <!-- Pickup -->
            <div class="relative">
              <label class="block text-xs font-bold uppercase tracking-wider text-neutral-500 mb-1.5">Pickup Location</label>
              <div class="flex rounded-xl border border-neutral-300 dark:border-neutral-700 overflow-hidden focus-within:border-emerald-500 focus-within:ring-2 focus-within:ring-emerald-500/20">
                <div class="bg-emerald-50 dark:bg-emerald-950/30 px-3 flex items-center text-emerald-600"><MapPin class="h-4 w-4" /></div>
                <div class="relative flex-1">
                  <input v-model="pickupSearch" type="text" placeholder="Search places in Mekelle database..."
                         class="w-full py-2.5 px-3 text-sm outline-none bg-transparent text-neutral-900 dark:text-white placeholder:text-neutral-400" />
                  <Loader2 v-if="placesLoadingPickup" class="absolute right-3 top-1/2 -translate-y-1/2 h-4 w-4 animate-spin text-emerald-500" />
                </div>
                <button v-if="pickupSearch" @click="pickupSearch=''; pickupPlace=null; showPickupDropdown=false" class="px-2 text-neutral-400 hover:text-red-500"><X class="h-4 w-4" /></button>
              </div>
              <div v-if="showPickupDropdown && pickupSuggestions.length"
                   class="absolute z-50 left-0 right-0 mt-1 bg-white dark:bg-neutral-800 border border-neutral-200 dark:border-neutral-700 rounded-xl shadow-xl overflow-hidden max-h-60 overflow-y-auto">
                <button v-for="place in pickupSuggestions" :key="place.id"
                        @click="selectPickup(place)"
                        class="w-full text-left px-3 py-2.5 hover:bg-emerald-50 dark:hover:bg-emerald-950/20 border-b border-neutral-50 dark:border-neutral-800 last:border-0">
                  <div class="text-sm font-semibold text-neutral-900 dark:text-white">{{ place.name }} <span v-if="place.nameTig" class="text-neutral-400 font-normal text-xs ml-1">• {{ place.nameTig }}</span></div>
                  <div class="text-xs text-neutral-500">{{ place.category }} • {{ parseFloat(place.latitude || place.lat).toFixed(4) }}, {{ parseFloat(place.longitude || place.lng).toFixed(4) }}</div>
                </button>
              </div>
            </div>

            <!-- Destination -->
            <div class="relative">
              <label class="block text-xs font-bold uppercase tracking-wider text-neutral-500 mb-1.5">Drop-off Location</label>
              <div class="flex rounded-xl border border-neutral-300 dark:border-neutral-700 overflow-hidden focus-within:border-red-400 focus-within:ring-2 focus-within:ring-red-500/20">
                <div class="bg-red-50 dark:bg-red-950/30 px-3 flex items-center text-red-500"><Navigation class="h-4 w-4" /></div>
                <div class="relative flex-1">
                  <input v-model="destinationSearch" type="text" placeholder="Search drop-off places..."
                         class="w-full py-2.5 px-3 text-sm outline-none bg-transparent text-neutral-900 dark:text-white placeholder:text-neutral-400" />
                  <Loader2 v-if="placesLoadingDestination" class="absolute right-3 top-1/2 -translate-y-1/2 h-4 w-4 animate-spin text-red-400" />
                </div>
                <button v-if="destinationSearch" @click="destinationSearch=''; destinationPlace=null; showDestinationDropdown=false" class="px-2 text-neutral-400 hover:text-red-500"><X class="h-4 w-4" /></button>
              </div>
              <div v-if="showDestinationDropdown && destinationSuggestions.length"
                   class="absolute z-50 left-0 right-0 mt-1 bg-white dark:bg-neutral-800 border border-neutral-200 dark:border-neutral-700 rounded-xl shadow-xl overflow-hidden max-h-60 overflow-y-auto">
                <button v-for="place in destinationSuggestions" :key="place.id"
                        @click="selectDestination(place)"
                        class="w-full text-left px-3 py-2.5 hover:bg-red-50 dark:hover:bg-red-950/20 border-b border-neutral-50 dark:border-neutral-800 last:border-0">
                  <div class="text-sm font-semibold text-neutral-900 dark:text-white">{{ place.name }} <span v-if="place.nameTig" class="text-neutral-400 font-normal text-xs ml-1">• {{ place.nameTig }}</span></div>
                  <div class="text-xs text-neutral-500">{{ place.category }} • {{ parseFloat(place.latitude || place.lat).toFixed(4) }}, {{ parseFloat(place.longitude || place.lng).toFixed(4) }}</div>
                </button>
              </div>
            </div>

            <p class="text-[11px] text-neutral-400">Or click on the map to drop a pin (choose "Pin: Pickup" / "Pin: Drop-off" above).</p>

            <!-- Drive Type -->
            <div>
              <label class="block text-xs font-bold uppercase tracking-wider text-neutral-500 mb-1.5">Drive Type</label>
              <div class="grid grid-cols-3 gap-2">
                <button
                  v-for="type in driveTypes"
                  :key="type.value"
                  @click="driveType = type.value"
                  :class="[
                    'flex flex-col items-center gap-1.5 px-3 py-3 rounded-xl border-2 transition-all',
                    driveType === type.value
                      ? 'border-emerald-500 bg-emerald-50 dark:bg-emerald-950/30'
                      : 'border-neutral-200 dark:border-neutral-700 hover:border-emerald-300 dark:hover:border-emerald-700'
                  ]"
                >
                  <component :is="type.icon" :class="[driveType === type.value ? 'text-emerald-500' : 'text-neutral-400', 'h-5 w-5']" />
                  <span class="text-sm font-semibold" :class="driveType === type.value ? 'text-emerald-600 dark:text-emerald-400' : 'text-neutral-700 dark:text-neutral-300'">{{ type.label }}</span>
                  <span class="text-[10px] text-neutral-500">{{ type.description }}</span>
                </button>
              </div>
            </div>

            <div>
              <label class="block text-xs font-bold uppercase tracking-wider text-neutral-500 mb-1.5">Notes <span class="normal-case font-normal text-neutral-400">(optional)</span></label>
              <textarea v-model="notes" rows="2" placeholder="e.g. Near church gate, call on arrival..."
                        class="w-full rounded-xl border border-neutral-300 dark:border-neutral-700 bg-transparent px-3 py-2.5 text-sm outline-none focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/20 text-neutral-900 dark:text-white resize-none" />
            </div>
          </div>
        </div>

        <!-- Fare Estimate Card -->
        <div v-if="quoteResult" class="bg-emerald-900 text-white rounded-2xl shadow-sm overflow-hidden relative">
          <div class="absolute inset-0 opacity-10" style="background-image: radial-gradient(circle at 2px 2px, white 1px, transparent 0); background-size: 20px 20px;"></div>
          <div class="relative p-5">
            <div class="flex items-center justify-between">
              <div class="flex items-center gap-2">
                <Calculator class="h-4 w-4 text-emerald-300" />
                <span class="text-xs font-bold uppercase tracking-wider text-emerald-200">Estimated Fare</span>
              </div>
              <span v-if="quoteResult.route.approximate" class="text-[10px] bg-amber-400 text-amber-950 font-bold px-2 py-0.5 rounded-full">APPROXIMATE</span>
              <span v-else class="text-[10px] bg-emerald-400/20 text-emerald-200 border border-emerald-400/30 font-bold px-2 py-0.5 rounded-full">LIVE ROUTE</span>
            </div>

            <div class="mt-4 flex items-end gap-2">
              <span class="text-3xl font-black tracking-tight">{{ quoteResult.fare.fareAmount }} <span class="text-sm font-medium text-emerald-200">{{ quoteResult.fare.currency }}</span></span>
            </div>

            <div class="mt-4 grid grid-cols-3 gap-3 text-center">
              <div class="bg-white/10 rounded-xl py-2.5 backdrop-blur-sm">
                <div class="text-[10px] uppercase tracking-wider text-emerald-200 font-bold">Distance</div>
                <div class="font-bold">{{ quoteResult.route.distanceKm }} km</div>
              </div>
              <div class="bg-white/10 rounded-xl py-2.5 backdrop-blur-sm">
                <div class="text-[10px] uppercase tracking-wider text-emerald-200 font-bold">Duration</div>
                <div class="font-bold flex items-center justify-center gap-1"><Clock class="h-3.5 w-3.5" /> {{ quoteResult.route.durationMin }} min</div>
              </div>
              <div class="bg-white/10 rounded-xl py-2.5 backdrop-blur-sm">
                <div class="text-[10px] uppercase tracking-wider text-emerald-200 font-bold">Driver Earns</div>
                <div class="font-bold">{{ quoteResult.fare.driverEarnings }} ETB</div>
              </div>
            </div>

            <div class="mt-3 text-[11px] text-emerald-200/80 space-y-0.5 border-t border-white/10 pt-3">
              <div class="flex justify-between"><span>Base fare</span><span>{{ quoteResult.fare.baseFare }} ETB</span></div>
              <div class="flex justify-between"><span>Distance</span><span>{{ quoteResult.fare.distanceFare }} ETB</span></div>
              <div class="flex justify-between"><span>Time</span><span>{{ quoteResult.fare.timeFare }} ETB</span></div>
            </div>
          </div>
        </div>

        <div v-else-if="quoteLoading" class="bg-white dark:bg-neutral-900 border border-neutral-200 dark:border-neutral-800 rounded-2xl p-6 flex items-center justify-center gap-2 text-emerald-600">
          <Loader2 class="h-5 w-5 animate-spin" />
          <span class="text-sm font-medium">Calculating route via OSRM...</span>
        </div>

        <!-- Error / Success -->
        <div v-if="bookingError" class="rounded-xl border border-red-200 bg-red-50 dark:bg-red-950/20 dark:border-red-900 p-4 flex gap-3 text-red-700 dark:text-red-300 text-sm">
          <AlertCircle class="h-5 w-5 shrink-0" />
          <span>{{ bookingError }}</span>
        </div>

        <div v-if="bookingSuccess" class="rounded-2xl border border-emerald-200 bg-emerald-50 dark:bg-emerald-950/20 dark:border-emerald-900 p-5">
          <div class="flex items-start gap-3">
            <CheckCircle2 class="h-6 w-6 text-emerald-600 shrink-0 mt-0.5" />
            <div class="flex-1">
              <div class="font-bold text-emerald-900 dark:text-emerald-100">Booking created successfully!</div>
              <div class="text-sm text-emerald-700 dark:text-emerald-300 mt-1">
                Reference: <span class="font-mono font-bold">{{ bookingSuccess.reference }}</span> •
                {{ bookingSuccess.distanceKm }} km • {{ bookingSuccess.fareAmount }} ETB
              </div>
              <div class="text-xs text-emerald-600 dark:text-emerald-400 mt-1 flex items-center gap-1.5">
                <Loader2 v-if="bookingSuccess.status === 'searching' && !bookingStatus?.driver" class="h-3.5 w-3.5 animate-spin shrink-0" />
                <span>
                  <template v-if="bookingStatus?.driver || bookingSuccess.status !== 'searching'">
                    {{ dispatchStatusText }}
                  </template>
                  <span v-else>Status: {{ bookingSuccess.status }} — {{ dispatchStatusText }}</span>
                </span>
              </div>
            </div>
          </div>
          <div class="mt-4 flex gap-2">
            <button v-if="bookingSuccess.status === 'searching' && !bookingStatus?.driver" @click="showDriversDialog = true" class="flex-1 py-2 rounded-xl bg-white dark:bg-neutral-900 border border-emerald-300 dark:border-emerald-800 text-emerald-700 dark:text-emerald-300 text-sm font-bold hover:bg-emerald-100 dark:hover:bg-emerald-950/40 transition-colors flex items-center justify-center gap-1.5">
              <BellRing class="h-4 w-4" /> Drivers ({{ pendingOfferCount }} waiting)
            </button>
            <button @click="resetForm" class="flex-1 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-bold transition-colors">New Booking</button>
          </div>
        </div>

        <!-- Submit -->
        <button v-if="!bookingSuccess"
                @click="submitBooking"
                :disabled="bookingLoading || !isPhoneValid || !pickupPlace || !destinationPlace"
                class="w-full py-3.5 rounded-2xl bg-emerald-600 hover:bg-emerald-700 disabled:opacity-40 disabled:cursor-not-allowed text-white font-bold shadow-lg shadow-emerald-600/20 transition-all flex items-center justify-center gap-2">
          <Loader2 v-if="bookingLoading" class="h-5 w-5 animate-spin" />
          <span v-else>Create Dispatch Booking</span>
        </button>
      </div>

      <!-- Right: Map -->
      <div class="lg:col-span-7">
        <div class="bg-white dark:bg-neutral-900 border border-neutral-200 dark:border-neutral-800 rounded-2xl shadow-sm overflow-hidden flex flex-col">
          <div class="px-5 py-4 border-b border-neutral-100 dark:border-neutral-800 bg-neutral-50/50 dark:bg-neutral-800/20 flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2">
              <MapPin class="h-4 w-4 text-emerald-600" />
              <h2 class="font-bold text-sm uppercase tracking-wide text-neutral-700 dark:text-neutral-200">Mekelle Live Map</h2>
              <span class="text-[10px] font-bold bg-blue-100 text-blue-700 dark:bg-blue-950 dark:text-blue-300 px-2 py-0.5 rounded-full border border-blue-200 dark:border-blue-900">OpenStreetMap</span>
            </div>
            <div class="flex items-center gap-4 text-xs">
              <span class="flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-full bg-emerald-500 ring-2 ring-emerald-200"></span> Pickup</span>
              <span class="flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-full bg-red-500 ring-2 ring-red-200"></span> Drop-off</span>
              <span class="hidden sm:flex items-center gap-1.5 text-neutral-400">Click map to set {{ activePinTarget === 'pickup' ? 'Pickup (green)' : 'Drop-off (red)' }} pin</span>
            </div>
          </div>
          <div class="h-[520px] lg:h-[calc(100vh-240px)] min-h-[480px]">
            <LeafletMap
              :pickup="pickupPlace"
              :destination="destinationPlace"
              :drivers="mapDrivers"
              :center="[13.4967, 39.4792]"
              :zoom="13"
              @select-location="handleMapClick"
            />
          </div>
          <div class="px-5 py-3 bg-neutral-50 dark:bg-neutral-900/50 border-t border-neutral-100 dark:border-neutral-800 text-xs text-neutral-500 flex flex-wrap gap-x-4 gap-y-1">
            <span><b class="text-neutral-700 dark:text-neutral-300">Pickup:</b> {{ pickupPlace?.name || '-' }} <span v-if="pickupPlace" class="font-mono text-neutral-400">({{ pickupPlace.lat.toFixed(4) }}, {{ pickupPlace.lng.toFixed(4) }})</span></span>
            <span><b class="text-neutral-700 dark:text-neutral-300">Drop-off:</b> {{ destinationPlace?.name || '-' }} <span v-if="destinationPlace" class="font-mono text-neutral-400">({{ destinationPlace.lat.toFixed(4) }}, {{ destinationPlace.lng.toFixed(4) }})</span></span>
            <span><b class="text-neutral-700 dark:text-neutral-300">Drivers on map:</b> {{ mapDrivers.length }} <span class="text-neutral-400">(green=online, amber=on trip)</span></span>
          </div>
        </div>
      </div>

    </div>

    <!-- Driver Selection Dialog -->
    <div v-if="showDriversDialog"
         class="fixed inset-0 z-[100] flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm"
         @click.self="showDriversDialog = false">
      <div class="w-full max-w-3xl max-h-[92vh] flex flex-col bg-white dark:bg-neutral-900 rounded-2xl shadow-2xl overflow-hidden border border-neutral-200 dark:border-neutral-800">
        <div class="px-6 py-4 border-b border-neutral-100 dark:border-neutral-800 bg-neutral-50/60 dark:bg-neutral-800/20 flex items-start justify-between gap-3">
          <div>
            <div class="flex items-center gap-2">
              <BellRing class="h-5 w-5 text-emerald-600" />
              <h3 class="font-black text-lg text-neutral-950 dark:text-white">Nearby Drivers (Realtime)</h3>
            </div>
            <p class="text-sm text-neutral-500 dark:text-neutral-400 mt-1">
              Booking <span class="font-mono font-bold">{{ bookingSuccess?.reference || bookingStatus?.reference || '' }}</span>
              ? {{ bookingSuccess?.distanceKm ?? '' }} km ? {{ bookingSuccess?.fareAmount ?? '' }} ETB
            </p>
            <p class="text-xs text-neutral-400 mt-1">{{ pickupPlace?.name }} -> {{ destinationPlace?.name }}</p>
          </div>
          <button @click="showDriversDialog = false" class="p-1.5 rounded-lg text-neutral-400 hover:text-neutral-700 dark:hover:text-neutral-200 hover:bg-neutral-100 dark:hover:bg-neutral-800">
            <X class="h-5 w-5" />
          </button>
        </div>

        <div class="px-6 py-3 border-b border-neutral-100 dark:border-neutral-800 space-y-3">
          <div class="flex flex-wrap items-center gap-2">
            <span v-if="bookingStatus?.status === 'searching' && !bookingStatus?.driver" class="text-xs font-bold uppercase tracking-wider text-neutral-500">
              {{ availableDriverCount }} online / {{ onTripNearbyCount }} on trip / {{ pendingOfferCount }} waiting
            </span>
            <span v-else-if="bookingStatus?.status === 'cancelled'" class="text-xs font-bold uppercase tracking-wider text-red-600">
              Ride cancelled
            </span>
            <span v-else-if="bookingStatus?.status === 'completed'" class="text-xs font-bold uppercase tracking-wider text-emerald-600">
              Ride completed
            </span>
            <span v-else class="text-xs font-bold uppercase tracking-wider text-emerald-600">
              Driver accepted - dispatch in progress
            </span>
            <button @click="refreshNearbyDrivers" :disabled="driversLoading"
                    class="ml-auto flex items-center gap-1.5 text-xs font-bold px-3 py-1.5 rounded-lg border border-neutral-300 dark:border-neutral-700 hover:border-emerald-400 hover:text-emerald-600 disabled:opacity-50">
              <RefreshCw class="h-3.5 w-3.5" :class="driversLoading ? 'animate-spin' : ''" />
              Refresh
            </button>
            <button @click="sendRequestToAll" :disabled="!availableDriverCount || sendingTo !== null || bookingStatus?.status !== 'searching'"
                    class="flex items-center gap-1.5 text-xs font-bold px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white disabled:opacity-40 disabled:cursor-not-allowed shadow-sm">
              <Loader2 v-if="sendingTo === 'all'" class="h-3.5 w-3.5 animate-spin" />
              <Send v-else class="h-3.5 w-3.5" />
              Send all ({{ availableDriverCount }})
            </button>
            <button @click="sendNextAuto()" :disabled="sendingTo !== null || autoDispatchBusy || bookingStatus?.status !== 'searching'"
                    class="flex items-center gap-1.5 text-xs font-bold px-3 py-1.5 rounded-lg border border-blue-300 text-blue-700 dark:text-blue-300 hover:bg-blue-50 dark:hover:bg-blue-950/30 disabled:opacity-40 disabled:cursor-not-allowed">
              <Loader2 v-if="autoDispatchBusy" class="h-3.5 w-3.5 animate-spin" />
              <Navigation v-else class="h-3.5 w-3.5" />
              Send next
            </button>
            <button @click="autoDispatch = !autoDispatch" :disabled="bookingStatus?.status !== 'searching'"
                    class="flex items-center gap-1.5 text-xs font-bold px-3 py-1.5 rounded-lg border transition-colors disabled:opacity-40 disabled:cursor-not-allowed"
                    :class="autoDispatch ? 'bg-amber-500 text-white border-amber-500' : 'border-neutral-300 dark:border-neutral-700 text-neutral-700 dark:text-neutral-200 hover:border-amber-400'">
              <span class="h-2 w-2 rounded-full" :class="autoDispatch ? 'bg-white animate-pulse' : 'bg-amber-500'"></span>
              {{ autoDispatch ? 'Auto-dispatch ON' : 'Auto-dispatch' }}
            </button>
            <button @click="cancelDispatchRide" :disabled="!bookingStatus || ['cancelled','completed','in_progress'].includes(bookingStatus?.status)"
                    class="flex items-center gap-1.5 text-xs font-bold px-3 py-1.5 rounded-lg border border-red-300 text-red-600 hover:bg-red-50 dark:hover:bg-red-950/30 disabled:opacity-40 disabled:cursor-not-allowed">
              <X class="h-3.5 w-3.5" />
              Cancel ride
            </button>
          </div>

          <div class="flex flex-wrap items-center gap-2">
            <div class="flex items-center gap-1.5 flex-wrap">
              <span class="text-[11px] font-bold text-neutral-500 mr-1">Radius:</span>
              <button v-for="r in [{v:'0.5',l:'500 m'},{v:'1',l:'1 km'},{v:'3',l:'3 km'},{v:'6',l:'6 km'},{v:'8',l:'8 km'},{v:'all',l:'All'}]" :key="r.v"
                      @click="driverRadiusKm = r.v; refreshNearbyDrivers({ silent: true })"
                      class="px-2.5 py-1 rounded-lg text-[11px] font-bold border transition-colors"
                      :class="driverRadiusKm===r.v ? 'bg-emerald-600 text-white border-emerald-600' : 'bg-white dark:bg-neutral-900 text-neutral-600 dark:text-neutral-300 border-neutral-200 dark:border-neutral-700 hover:border-emerald-400'">
                {{ r.l }}
              </button>
            </div>
            <div class="flex items-center gap-1.5 ml-auto flex-wrap justify-end">
              <button v-for="s in [{v:'all',l:`All (${driverCounts.total})`},{v:'online',l:`Online (${driverCounts.online})`},{v:'on_trip',l:`On trip (${driverCounts.onTrip})`},{v:'offline',l:`Offline (${driverCounts.offline})`}]" :key="s.v"
                      @click="driverStatusFilter = s.v; refreshNearbyDrivers({ silent: true })"
                      class="px-2.5 py-1 rounded-lg text-[11px] font-bold border transition-colors"
                      :class="driverStatusFilter===s.v ? 'bg-neutral-900 text-white border-neutral-900 dark:bg-white dark:text-neutral-900' : 'bg-white dark:bg-neutral-900 text-neutral-600 dark:text-neutral-300 border-neutral-200 dark:border-neutral-700'">
                {{ s.l }}
              </button>
              <button @click="onlyGpsDrivers = !onlyGpsDrivers"
                      class="px-2.5 py-1 rounded-lg text-[11px] font-bold border transition-colors"
                      :class="onlyGpsDrivers ? 'bg-blue-600 text-white border-blue-600' : 'bg-white dark:bg-neutral-900 text-neutral-600 dark:text-neutral-300 border-neutral-200 dark:border-neutral-700'">
                GPS only
              </button>
              <button @click="hideStaleDrivers = !hideStaleDrivers"
                      class="px-2.5 py-1 rounded-lg text-[11px] font-bold border transition-colors"
                      :class="hideStaleDrivers ? 'bg-red-600 text-white border-red-600' : 'bg-white dark:bg-neutral-900 text-neutral-600 dark:text-neutral-300 border-neutral-200 dark:border-neutral-700'">
                Hide stale
              </button>
            </div>
          </div>
          <div class="flex gap-2">
            <input v-model="driverQuery" @keyup.enter="refreshNearbyDrivers" type="text" placeholder="Search driver name / phone / plate..."
                   class="flex-1 px-3 py-2 rounded-xl border border-neutral-200 dark:border-neutral-700 bg-white dark:bg-neutral-950 text-sm outline-none focus:border-emerald-500" />
            <button @click="refreshNearbyDrivers" class="px-3 py-2 rounded-xl border border-neutral-200 dark:border-neutral-700 text-sm font-bold hover:border-emerald-400">Search</button>
          </div>
        </div>

        <div v-if="dialogError" class="mx-6 mt-4 rounded-xl border border-red-200 bg-red-50 dark:bg-red-950/20 dark:border-red-900 px-4 py-3 text-sm text-red-700 dark:text-red-300 flex gap-2">
          <AlertCircle class="h-4 w-4 shrink-0 mt-0.5" />
          <span>{{ dialogError }}</span>
        </div>

        <div v-if="bookingStatus?.driver || bookingStatus?.status === 'accepted'" class="mx-6 mt-4 rounded-2xl border border-emerald-300 bg-gradient-to-r from-emerald-600 to-teal-500 px-5 py-5 text-white shadow-lg">
          <div class="flex items-center gap-3">
            <div class="h-12 w-12 rounded-full bg-white/20 flex items-center justify-center animate-pulse">
              <CheckCircle2 class="h-7 w-7 text-white" />
            </div>
            <div class="flex-1">
              <div class="text-2xl font-black tracking-tight">Driver Accepted</div>
              <div class="text-sm text-emerald-50 mt-1">
                {{ bookingStatus?.driver?.name || 'Driver' }} <span v-if="bookingStatus?.driver?.phone">• {{ bookingStatus?.driver?.phone }}</span> <span v-if="bookingStatus?.driver?.plate">• {{ bookingStatus?.driver?.plate }}</span>
              </div>
            </div>
            <div class="text-right">
              <div class="text-xs uppercase tracking-wider text-emerald-100">Closing in</div>
              <div class="text-2xl font-black">{{ acceptedDismissSec }}s</div>
            </div>
          </div>
        </div>

        <div v-else class="mx-6 mt-4 rounded-2xl border border-blue-200 dark:border-blue-900 bg-gradient-to-r from-blue-50 to-emerald-50 dark:from-blue-950/20 dark:to-emerald-950/10 px-5 py-4">
          <div class="flex items-center justify-between gap-3">
            <div>
              <div class="text-lg font-black text-neutral-900 dark:text-white">Searching for drivers…</div>
              <div class="text-xs text-neutral-500 dark:text-neutral-300 mt-1">Nearby online/on-trip drivers update in realtime. Search window: 3 minutes.</div>
            </div>
            <div class="text-right">
              <div class="text-[11px] uppercase tracking-wider text-neutral-500">Time left</div>
              <div class="text-2xl font-black text-blue-700 dark:text-blue-300">{{ searchRemainingLabel }}</div>
            </div>
          </div>
          <div class="mt-3 h-2 rounded-full bg-neutral-200 dark:bg-neutral-800 overflow-hidden">
            <div class="h-full rounded-full bg-gradient-to-r from-blue-500 to-emerald-500 transition-all duration-1000" :style="{ width: (Math.max(0, 180 - searchElapsedSec) / 180) * 100 + '%' }"></div>
          </div>
        </div>

        <div class="overflow-y-auto px-6 py-4 space-y-2.5 grow">
          <div v-for="driver in filteredNearbyDrivers" :key="driver.id"
               class="rounded-xl border p-3.5 flex items-center gap-3 transition-colors"
               :class="bookingStatus?.driver?.id === driver.id
                 ? 'border-emerald-400 bg-emerald-50 dark:bg-emerald-950/30'
                 : (driver.onTrip ? 'border-amber-200 dark:border-amber-900/50 bg-amber-50/30 dark:bg-amber-950/10' : 'border-neutral-200 dark:border-neutral-800 hover:border-emerald-300 dark:hover:border-emerald-700')">
            <img v-if="driver.avatarUrl" :src="driver.avatarUrl" :alt="driver.name" class="h-11 w-11 rounded-full object-cover bg-neutral-100 dark:bg-neutral-800" />
            <div v-else class="h-11 w-11 rounded-full flex items-center justify-center font-black"
                 :class="driver.onTrip ? 'bg-amber-100 text-amber-700 dark:bg-amber-950/40 dark:text-amber-300' : 'bg-emerald-100 dark:bg-emerald-950/40 text-emerald-700 dark:text-emerald-300'">
              {{ (driver.name || '?')[0].toUpperCase() }}
            </div>
            <div class="flex-1 min-w-0">
              <div class="flex items-center gap-2 flex-wrap">
                <span class="font-bold text-sm text-neutral-900 dark:text-white truncate">{{ driver.name }}</span>
                <span class="text-[10px] font-bold px-1.5 py-0.5 rounded-full"
                      :class="driver.onTrip ? 'bg-amber-100 text-amber-700 dark:bg-amber-950/40 dark:text-amber-300' : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300'">
                  {{ driver.onTrip ? 'ON TRIP' : 'ONLINE' }}
                </span>
                <span v-if="driver.rating != null" class="flex items-center gap-0.5 text-xs font-bold text-amber-500">
                  <Star class="h-3.5 w-3.5 fill-amber-500" /> {{ Number(driver.rating).toFixed(1) }}
                </span>
                <span v-if="driver.plate" class="text-[10px] font-mono font-bold px-1.5 py-0.5 rounded bg-neutral-100 dark:bg-neutral-800 text-neutral-600 dark:text-neutral-300">{{ driver.plate }}</span>
              </div>
              <div class="text-xs text-neutral-500 flex flex-wrap gap-x-3 gap-y-1 mt-0.5">
                <span class="font-mono">{{ driver.phone }}</span>
                <span><b class="text-emerald-600">{{ driver.distanceToPickupKm }} km</b> from pickup</span>
                <span v-if="driver.activeTripReference" class="text-amber-600 font-semibold">Trip {{ driver.activeTripReference }}</span>
                <span v-if="driver.locationAgeMin != null" :class="driver.locationStale ? 'text-red-500 font-semibold' : 'text-neutral-400'">
                  GPS {{ driver.locationAgeMin }}m ago<span v-if="driver.locationStale"> (stale)</span>
                </span>
                <span v-else class="text-red-500 font-semibold">No GPS fix</span>
              </div>
              <div v-if="driver.onTrip && driver.tripProgressPct != null" class="mt-2">
                <div class="flex items-center justify-between text-[10px] font-bold text-amber-700 dark:text-amber-300 mb-1">
                  <span>Trip progress</span><span>{{ driver.tripProgressPct }}%</span>
                </div>
                <div class="h-1.5 rounded-full bg-amber-100 dark:bg-amber-950/40 overflow-hidden">
                  <div class="h-full rounded-full bg-amber-500" :style="{ width: Math.max(0, Math.min(100, driver.tripProgressPct)) + '%' }"></div>
                </div>
              </div>
              <div v-if="offerByDriverId[driver.id]" class="text-xs mt-1.5 flex items-center gap-1.5"
                   :class="{
                     'text-emerald-600 font-bold': offerByDriverId[driver.id].status === 'pending' || offerByDriverId[driver.id].status === 'accepted',
                     'text-neutral-400': ['rejected', 'expired', 'cancelled'].includes(offerByDriverId[driver.id].status),
                   }">
                <Loader2 v-if="offerByDriverId[driver.id].status === 'pending'" class="h-3.5 w-3.5 animate-spin" />
                <CheckCircle2 v-else-if="offerByDriverId[driver.id].status === 'accepted'" class="h-3.5 w-3.5" />
                <Clock v-else class="h-3.5 w-3.5" />
                <template v-if="offerByDriverId[driver.id].status === 'pending'">
                  Request sent - expires in {{ formatCountdown(offerByDriverId[driver.id].secondsRemaining) }}
                </template>
                <template v-else-if="offerByDriverId[driver.id].status === 'accepted'">Accepted the trip</template>
                <template v-else>Request {{ offerByDriverId[driver.id].status }}</template>
              </div>
            </div>
            <button @click="sendRequestToDriver(driver)"
                    :disabled="sendingTo !== null || bookingStatus?.status !== 'searching' || offerByDriverId[driver.id]?.status === 'pending' || !driver.online || (!driver.eligible && !['rejected','expired','cancelled','no_response'].includes(offerByDriverId[driver.id]?.status))"
                    class="shrink-0 flex items-center gap-1.5 text-xs font-bold px-3 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white disabled:opacity-40 disabled:cursor-not-allowed shadow-sm">
              <Loader2 v-if="sendingTo === driver.id" class="h-3.5 w-3.5 animate-spin" />
              <Send v-else class="h-3.5 w-3.5" />
              {{ driver.onTrip ? 'On trip' : (['rejected','expired','cancelled','no_response'].includes(offerByDriverId[driver.id]?.status) ? 'Retry' : (!driver.eligible && driver.online ? 'Offered' : 'Send')) }}
            </button>
          </div>

          <div v-if="!filteredNearbyDrivers.length" class="text-center py-10">
            <div class="w-14 h-14 mx-auto bg-neutral-100 dark:bg-neutral-800 rounded-2xl flex items-center justify-center text-neutral-400">
              <User class="h-7 w-7" />
            </div>
            <div class="font-bold text-neutral-700 dark:text-neutral-200 mt-3">No drivers found for this filter</div>
            <p class="text-sm text-neutral-400 mt-1 max-w-sm mx-auto">Try a larger radius, clear search, or wait for drivers to come online. List updates automatically.</p>
          </div>
        </div>

        <div v-if="dispatchTimeline.length" class="px-6 py-3 border-t border-neutral-100 dark:border-neutral-800">
          <div class="text-[11px] font-bold uppercase tracking-wider text-neutral-500 mb-2">Dispatch timeline</div>
          <div class="space-y-1.5 max-h-28 overflow-y-auto">
            <div v-for="(ev, i) in dispatchTimeline" :key="i" class="flex items-center gap-2 text-xs">
              <span class="h-1.5 w-1.5 rounded-full shrink-0" :class="ev.tone==='green' ? 'bg-emerald-500' : ev.tone==='red' ? 'bg-red-500' : ev.tone==='amber' ? 'bg-amber-500' : 'bg-neutral-400'"></span>
              <span class="text-neutral-500 font-mono shrink-0">{{ new Date(ev.at).toLocaleTimeString() }}</span>
              <span class="text-neutral-700 dark:text-neutral-200 truncate">{{ ev.label }}</span>
            </div>
          </div>
        </div>

        <div class="px-6 py-4 border-t border-neutral-100 dark:border-neutral-800 bg-neutral-50/50 dark:bg-neutral-900/30 text-xs text-neutral-500 leading-relaxed">
          <b class="text-neutral-700 dark:text-neutral-300">How it works:</b> pick a driver and <b>Send</b>, use <b>Send all</b>, or turn on <b>Auto-dispatch</b> to offer the next nearest driver automatically when an offer expires/rejects. On-trip drivers are visible but cannot receive a new dispatch until available. Status/countdown updates in realtime (no manual refresh needed).
        </div>
      </div>

      <div v-if="showCancelConfirm" class="absolute inset-0 z-[120] flex items-center justify-center p-4 bg-black/50">
        <div class="w-full max-w-md rounded-2xl bg-white dark:bg-neutral-900 border border-neutral-200 dark:border-neutral-800 shadow-2xl p-6">
          <div class="flex items-start gap-3">
            <div class="h-11 w-11 rounded-full bg-red-100 text-red-600 flex items-center justify-center shrink-0">
              <AlertCircle class="h-6 w-6" />
            </div>
            <div>
              <h4 class="text-lg font-black text-neutral-900 dark:text-white">Cancel this ride?</h4>
              <p class="text-sm text-neutral-500 dark:text-neutral-300 mt-1">This will cancel the dispatch request and pending offers. Drivers will be notified.</p>
            </div>
          </div>
          <div class="mt-5 flex items-center justify-end gap-2">
            <button @click="showCancelConfirm = false" class="px-4 py-2 rounded-xl border border-neutral-300 dark:border-neutral-700 text-sm font-bold text-neutral-700 dark:text-neutral-200 hover:bg-neutral-50 dark:hover:bg-neutral-800">Exit</button>
            <button @click="confirmCancelDispatchRide" class="px-4 py-2 rounded-xl bg-red-600 hover:bg-red-700 text-white text-sm font-bold">Cancel ride</button>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
