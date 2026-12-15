<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import { Search, User, Phone, MapPin, Navigation, Calculator, CheckCircle2, AlertCircle, Loader2, X, Clock, Package, Droplets } from 'lucide-vue-next';
import { dispatchService } from '../services/dispatchService';
import { placeService } from '@/modules/places/services/placeService';
import LeafletMap from '@/components/maps/LeafletMap.vue';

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
const bookingDispatch = ref(null); // immediate offerNext() outcome from storeRide
const bookingStatus = ref(null); // latest GET /dispatch/rides/{id}/status poll
let bookingStatusTimer = null;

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
    bookingDispatch.value = res.dispatch || null;
    loadStats();
    startBookingStatusPolling(res.data?.id);
  } catch (e) {
    bookingError.value = e.response?.data?.message || e.message || 'Booking failed. Please try again.';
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

const startBookingStatusPolling = (rideId) => {
  stopBookingStatusPolling();
  if (!rideId) return;
  bookingStatus.value = null;
  const tick = async () => {
    try {
      const data = await dispatchService.getRideStatus(rideId);
      if (!data) return;
      bookingStatus.value = data;
      // Terminal states: accepted driver, or ride left the searching flow.
      if (data.status === 'accepted' || data.driver || !['searching', 'pending'].includes(data.status)) {
        stopBookingStatusPolling();
        loadStats();
      }
    } catch (e) {
      console.warn('Could not poll dispatch status', e);
    }
  };
  tick();
  bookingStatusTimer = setInterval(tick, 4000);
};

const dispatchStatusText = computed(() => {
  if (bookingStatus.value) {
    const s = bookingStatus.value;
    if (s.driver) {
      return `Accepted by ${s.driver.name || 'a driver'}${s.driver.plate ? ` • ${s.driver.plate}` : ''}${s.driver.phone ? ` • ${s.driver.phone}` : ''}`;
    }
    if (s.currentOffer) {
      const name = s.currentOffer.driverName || 'nearest driver';
      const km = s.currentOffer.distanceToPickupKm != null ? ` (${s.currentOffer.distanceToPickupKm} km away)` : '';
      const secs = s.currentOffer.secondsRemaining != null ? ` — expires in ${s.currentOffer.secondsRemaining}s` : '';
      return `Offer sent to ${name}${km}${secs}`;
    }
    if (s.status === 'searching') return 'Searching for the nearest online driver in Mekelle…';
    return `Status: ${s.status}`;
  }
  if (bookingDispatch.value?.status === 'offered') {
    const d = bookingDispatch.value;
    return `Offer sent to ${d.driverName || 'nearest driver'}${d.distanceToPickupKm != null ? ` (${d.distanceToPickupKm} km away)` : ''} — waiting for accept/reject`;
  }
  if (bookingDispatch.value?.status === 'no_driver') {
    return 'No online driver available right now — the nearest driver coming online will be alerted automatically.';
  }
  if (bookingDispatch.value?.status === 'max_attempts') {
    return 'All nearby drivers were contacted without acceptance. Please follow up manually.';
  }
  return 'Searching for nearest driver in Mekelle.';
});

const resetForm = () => {
  stopBookingStatusPolling();
  bookingDispatch.value = null;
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

onMounted(() => {
  loadStats();
  // Auto-select pickup target initially? User clicks tabs to switch.
});

onUnmounted(() => {
  stopBookingStatusPolling();
});
</script>

<template>
  <div class="p-4 md:p-6 space-y-6 max-w-[1600px] mx-auto">
    <!-- Header -->
    <div class="flex flex-wrap items-center justify-between gap-4">
      <div>
        <h1 class="font-display text-2xl font-black text-neutral-950 dark:text-white">Dispatch Center</h1>
        <p class="text-sm text-neutral-500 dark:text-neutral-400">Telephone bookings • Mekelle Operations</p>
      </div>
      <div v-if="stats" class="flex items-center gap-3">
        <div class="bg-white dark:bg-neutral-900 border border-neutral-200 dark:border-neutral-800 rounded-xl px-4 py-2 shadow-sm">
          <span class="block text-[10px] font-bold uppercase tracking-wider text-neutral-400">Active</span>
          <span class="text-lg font-bold text-neutral-900 dark:text-white">{{ stats.active }}</span>
        </div>
        <div class="bg-white dark:bg-neutral-900 border border-neutral-200 dark:border-neutral-800 rounded-xl px-4 py-2 shadow-sm">
          <span class="block text-[10px] font-bold uppercase tracking-wider text-neutral-400">Drivers Online</span>
          <span class="text-lg font-bold text-emerald-600">{{ stats.driversOnline }}</span>
        </div>
        <div class="bg-white dark:bg-neutral-900 border border-neutral-200 dark:border-neutral-800 rounded-xl px-4 py-2 shadow-sm">
          <span class="block text-[10px] font-bold uppercase tracking-wider text-neutral-400">Completed Today</span>
          <span class="text-lg font-bold text-neutral-900 dark:text-white">{{ stats.completedToday }}</span>
        </div>
      </div>
    </div>

    <div class="grid lg:grid-cols-12 gap-6">
      <!-- Left: Booking Form -->
      <div class="lg:col-span-5 space-y-6">

        <!-- Passenger Card -->
        <div class="bg-white dark:bg-neutral-900 border border-neutral-200 dark:border-neutral-800 rounded-2xl shadow-sm overflow-hidden">
          <div class="px-5 py-4 border-b border-neutral-100 dark:border-neutral-800 bg-neutral-50/50 dark:bg-neutral-800/20 flex items-center gap-2">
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
          <button @click="resetForm" class="mt-4 w-full py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-bold transition-colors">New Booking</button>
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
              :center="[13.4967, 39.4792]"
              :zoom="13"
              @select-location="handleMapClick"
            />
          </div>
          <div class="px-5 py-3 bg-neutral-50 dark:bg-neutral-900/50 border-t border-neutral-100 dark:border-neutral-800 text-xs text-neutral-500 flex flex-wrap gap-x-4 gap-y-1">
            <span><b class="text-neutral-700 dark:text-neutral-300">Pickup:</b> {{ pickupPlace?.name || '—' }} <span v-if="pickupPlace" class="font-mono text-neutral-400">({{ pickupPlace.lat.toFixed(4) }}, {{ pickupPlace.lng.toFixed(4) }})</span></span>
            <span><b class="text-neutral-700 dark:text-neutral-300">Drop-off:</b> {{ destinationPlace?.name || '—' }} <span v-if="destinationPlace" class="font-mono text-neutral-400">({{ destinationPlace.lat.toFixed(4) }}, {{ destinationPlace.lng.toFixed(4) }})</span></span>
          </div>
        </div>
      </div>

    </div>
  </div>
</template>

<style scoped>
.font-display {
  font-family: 'Inter', system-ui, sans-serif;
}
</style>
