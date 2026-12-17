<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Plus, Star, MapPin } from 'lucide-vue-next';
import DataTable from '@/components/tables/DataTable.vue';
import SlideDrawer from '@/components/common/SlideDrawer.vue';
import StatusLabel from '@/components/common/StatusLabel.vue';
import LeafletMap from '@/components/maps/LeafletMap.vue';
import { MEKELLE_LANDMARKS } from '@/services/mockDatabase';
import { driverService } from '@/modules/drivers/services/driverService';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/app';
import { useToastStore } from '@/stores/toast';
import { formatCurrency } from '@/utils/formatters';
import { createClient } from '@ably/pubsub-device';

const { t } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const drivers = ref([]);
const loading = ref(false);
const filterMode = ref('all');
const selectedDriver = ref(null);
const createOpen = ref(false);
const editing = ref(false);
const editForm = ref({});
const imagePreview = ref('');
const mapDriver = ref(null);
const serviceTypeOptions = [
  { value: 'ride', label: 'Ride' },
  { value: 'delivery', label: 'Delivery' },
  { value: 'carwash', label: 'Car Wash' },
];

const newDriver = ref({
  firstName: '',
  lastName: '',
  phone: '+251',
  email: '',
  vehicleModel: '',
  vehicleColor: '',
  plateNumber: '',
  vehicleType: 'sedan',
  drivingLicenseNumber: '',
  serviceTypes: ['ride'],
  profileImage: null,
  carImage: null,
  driverLicenseImage: null,
  libreImage: null,
  nationalIdFrontImage: null,
  nationalIdBackImage: null,
});
const phoneError = ref('');

function normalizeEthiopianPhone(value) {
  let phone = String(value || '').replace(/[\s\-()]+/g, '').trim();
  if (phone.startsWith('+251')) phone = phone.slice(4);
  else if (phone.startsWith('251') && phone.length > 9) phone = phone.slice(3);
  if (phone.startsWith('0')) phone = phone.slice(1);
  phone = phone.replace(/\D+/g, '');
  return phone ? `+251${phone}` : '+251';
}

function isValidEthiopianPhone(value) {
  return /^\+251[97]\d{8}$/.test(normalizeEthiopianPhone(value));
}

function onPhoneInput(e) {
  const raw = e.target.value;
  const normalized = normalizeEthiopianPhone(raw);
  newDriver.value.phone = normalized;
  phoneError.value = normalized.length > 4 && !isValidEthiopianPhone(normalized)
    ? 'Use +251 followed by 9 or 7 and 8 digits (e.g. +2519XXXXXXXX).'
    : '';
}

function setFile(field, event) {
  const file = event.target.files?.[0] || null;
  newDriver.value[field] = file;
}

function toggleServiceType(type) {
  const current = newDriver.value.serviceTypes;
  if (current.includes(type)) {
    newDriver.value.serviceTypes = current.filter((t) => t !== type);
  } else {
    newDriver.value.serviceTypes = [...current, type];
  }
}

const statusOf = (d) => (d?.availability === 'on_trip' || d?.onTrip) ? 'on_trip' : (d?.availability || 'offline');
const filteredDrivers = computed(() => {
  if (filterMode.value === 'online') return drivers.value.filter((d) => statusOf(d) === 'online');
  if (filterMode.value === 'on_trip') return drivers.value.filter((d) => statusOf(d) === 'on_trip');
  if (filterMode.value === 'offline') return drivers.value.filter((d) => statusOf(d) === 'offline' || statusOf(d) === 'busy');
  if (filterMode.value === 'pending') return drivers.value.filter((d) => d.verificationStatus === 'pending');
  if (filterMode.value === 'suspended') return drivers.value.filter((d) => d.verificationStatus === 'suspended');
  return drivers.value;
});
const onlineCount = computed(() => drivers.value.filter((d) => statusOf(d) === 'online').length);
const onTripCount = computed(() => drivers.value.filter((d) => statusOf(d) === 'on_trip').length);
const offlineCount = computed(() => drivers.value.filter((d) => ['offline','busy'].includes(statusOf(d))).length);
function getDriverLatLng(driver) {
  const candidates = [
    driver?.locationRecord,
    driver?.location,
  ];

  for (const location of candidates) {
    if (!location) continue;
    const lat = Number(location.lat ?? location.latitude);
    const lng = Number(location.lng ?? location.longitude);
    if (Number.isFinite(lat) && Number.isFinite(lng)) {
      return {
        lat,
        lng,
        accuracy: location.accuracy ?? location.accuracyM ?? null,
        lastSeenAt: location.lastSeenAt ?? location.last_seen_at ?? location.recordedAt ?? null,
      };
    }
  }
  return null;
}

function formatTime(value) {
  if (!value) return '-';
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? '-' : date.toLocaleString();
}

function isStaleLastSeen(value) {
  if (!value) return true;
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return true;
  return Date.now() - date.getTime() > 180000;
}

const columns = computed(() => [
  { key: 'name', label: t('drivers.title'), sortable: true },
  { key: 'vehicle', label: t('drivers.vehicle'), sortable: true },
  { key: 'availability', label: t('app.filter'), sortable: true },
  { key: 'verificationStatus', label: t('drivers.verification'), sortable: true },
  { key: 'location', label: 'Location', sortable: false },
  { key: 'lastUpdate', label: 'Last update', sortable: false },
  { key: 'viewMap', label: 'Map', sortable: false },
  { key: 'totalTrips', label: 'Trips', align: 'right', sortable: true },
  { key: 'totalDistanceKm', label: 'Total Distance (km)', align: 'right', sortable: true },
  { key: 'driverEarnings', label: 'Driver Earnings', align: 'right', sortable: true },
  { key: 'companyEarnings', label: 'Company Earnings', align: 'right', sortable: true },
  { key: 'walletBalance', label: t('drivers.wallet'), align: 'right', sortable: true },
]);

const realtimeState = ref('connecting'); // connecting | live | polling | offline
const lastUpdatedAt = ref(null);
let pollTimer = null;
let ablyClient = null;
let ablyChannel = null;

function cacheKey() { return `drivers_cache_${tenantStore.activeCompanyId || 'all'}`; }
function loadCache() {
  try {
    const raw = localStorage.getItem(cacheKey());
    if (!raw) return false;
    const parsed = JSON.parse(raw);
    if (Array.isArray(parsed?.data)) {
      drivers.value = parsed.data;
      lastUpdatedAt.value = parsed.at || null;
      return true;
    }
  } catch (_) {}
  return false;
}
function saveCache(list) {
  try { localStorage.setItem(cacheKey(), JSON.stringify({ at: new Date().toISOString(), data: list })); } catch (_) {}
}

async function loadDrivers(opts = {}) {
  const silent = !!opts.silent;
  if (!silent) loading.value = drivers.value.length === 0;
  try {
    const list = await driverService.list(tenantStore.activeCompanyId);
    drivers.value = Array.isArray(list) ? list : [];
    lastUpdatedAt.value = new Date().toISOString();
    saveCache(drivers.value);
    if (realtimeState.value !== 'live') realtimeState.value = ablyClient ? 'polling' : realtimeState.value;
  } catch (e) {
    if (!drivers.value.length) loadCache();
    if (realtimeState.value !== 'live') realtimeState.value = 'offline';
    if (!silent) toastStore.push({ title: 'Network issue', description: 'Showing cached drivers data if available.', variant: 'warning' });
  } finally {
    loading.value = false;
  }
}

function upsertDriver(payload) {
  if (!payload) return;
  const id = payload.driverId || payload.id;
  if (!id) return;
  const idx = drivers.value.findIndex((d) => d.id === id);
  const incomingLocation = payload.location || null;
  const incomingLocationRecord = payload.locationRecord || (payload.latitude && payload.longitude ? {
    latitude: payload.latitude,
    longitude: payload.longitude,
    accuracy: payload.accuracy ?? null,
    recordedAt: payload.recorded_at ?? null,
    lastSeenAt: payload.last_seen_at ?? payload.lastSeenAt ?? null,
  } : null);
  const normalized = {
    ...(idx >= 0 ? drivers.value[idx] : {}),
    id,
    name: payload.name || (idx >= 0 ? drivers.value[idx].name : 'Driver'),
    phone: payload.phone || (idx >= 0 ? drivers.value[idx].phone : ''),
    availability: payload.availability || (payload.isOnline ? 'online' : 'offline'),
    onTrip: !!payload.onTrip || payload.availability === 'on_trip',
    activeTripId: payload.activeTripId ?? (idx >= 0 ? drivers.value[idx].activeTripId : null),
    activeTripStatus: payload.activeTripStatus ?? (idx >= 0 ? drivers.value[idx].activeTripStatus : null),
    activeTripProgressPct: payload.activeTripProgressPct ?? payload.tripProgressPct ?? (idx >= 0 ? drivers.value[idx].activeTripProgressPct : null),
    connectionStatus: payload.connectionStatus ?? (idx >= 0 ? drivers.value[idx].connectionStatus : null),
    location: incomingLocation || (idx >= 0 ? drivers.value[idx].location : null),
    locationRecord: incomingLocationRecord || (idx >= 0 ? drivers.value[idx].locationRecord : null),
    lastSeenAt: payload.lastSeenAt || payload.last_seen_at || (idx >= 0 ? drivers.value[idx].lastSeenAt : null),
    lastLocationAt: payload.lastLocationAt || payload.last_seen_at || (idx >= 0 ? drivers.value[idx].lastLocationAt : null),
  };
  if (normalized.onTrip) normalized.availability = 'on_trip';
  if (idx >= 0) drivers.value[idx] = { ...drivers.value[idx], ...normalized };
  else drivers.value.unshift(normalized);
  saveCache(drivers.value);
}

async function startRealtime() {
  try {
    const { data } = await (await import('@/services/api')).httpClient.get('/admin/realtime/config');
    const cfg = data?.data || data || {};
    if (!cfg.enabled) {
      realtimeState.value = 'polling';
      return;
    }
    const { httpClient } = await import('@/services/api');
    ablyClient = createClient({
      authCallback: async (_, callback) => {
        try {
          const tokenRes = await httpClient.post('/admin/realtime/ably-token');
          callback(null, tokenRes.data?.data?.tokenRequest || tokenRes.data?.tokenRequest);
        } catch (err) {
          callback(err?.message || 'Ably token error', null);
        }
      },
    });
    ablyClient.connection.on((stateChange) => {
      if (stateChange?.current === 'connected') realtimeState.value = 'live';
      else if (stateChange?.current === 'disconnected' || stateChange?.current === 'suspended') realtimeState.value = 'polling';
      else if (stateChange?.current === 'failed' || stateChange?.current === 'closed') realtimeState.value = 'polling';
    });
    const channelName = cfg.channels?.drivers || `${cfg.channelPrefix || 'yeha'}:drivers`;
    ablyChannel = ablyClient.channels.get(channelName);
    ablyChannel.subscribe((msg) => {
      const p = msg?.data || {};
      // event types from backend: availability.changed, driver.heartbeat
      upsertDriver(p);
      // when heartbeat/availability arrives, refresh counts quickly but keep it light
      realtimeState.value = 'live';
    });
    realtimeState.value = 'live';
  } catch (e) {
    console.warn('Ably realtime unavailable, falling back to polling', e);
    realtimeState.value = 'polling';
  }
}

function stopRealtime() {
  try { ablyChannel?.unsubscribe(); } catch (_) {}
  try { ablyClient?.close(); } catch (_) {}
  ablyChannel = null;
  ablyClient = null;
}

function startPolling() {
  stopPolling();
  pollTimer = setInterval(() => {
    if (document.visibilityState === 'hidden') return;
    loadDrivers({ silent: true });
  }, 10000);
}
function stopPolling() { if (pollTimer) { clearInterval(pollTimer); pollTimer = null; } }

async function handleCreateDriver() {
  const phone = normalizeEthiopianPhone(newDriver.value.phone);
  newDriver.value.phone = phone;
  if (!newDriver.value.firstName.trim() || !newDriver.value.lastName.trim() || !newDriver.value.plateNumber.trim()) return;
  if (!isValidEthiopianPhone(phone)) {
    phoneError.value = 'Use +251 followed by 9 or 7 and 8 digits (e.g. +251914000000).';
    return;
  }
  if (!newDriver.value.serviceTypes.length) {
    toastStore.push({ title: 'Service type required', description: 'Select at least one service type.', variant: 'warning' });
    return;
  }

  const created = await driverService.create(tenantStore.activeCompanyId, {
    firstName: newDriver.value.firstName.trim(),
    lastName: newDriver.value.lastName.trim(),
    phone,
    email: newDriver.value.email.trim(),
    vehicleModel: newDriver.value.vehicleModel.trim() || 'Vehicle',
    vehicleColor: newDriver.value.vehicleColor.trim() || 'N/A',
    plateNumber: newDriver.value.plateNumber.trim(),
    drivingLicenseNumber: newDriver.value.drivingLicenseNumber.trim(),
    vehicleType: newDriver.value.vehicleType,
    serviceTypes: newDriver.value.serviceTypes,
    availability: 'offline',
    verificationStatus: 'pending',
    location: MEKELLE_LANDMARKS[1],
    profileImage: newDriver.value.profileImage,
    carImage: newDriver.value.carImage,
    driverLicenseImage: newDriver.value.driverLicenseImage,
    libreImage: newDriver.value.libreImage,
    nationalIdFrontImage: newDriver.value.nationalIdFrontImage,
    nationalIdBackImage: newDriver.value.nationalIdBackImage,
    documents: [
      {
        id: `doc_${Date.now()}`,
        type: 'driving_license',
        documentNumber: newDriver.value.drivingLicenseNumber || 'PENDING',
        expiresAt: '2029-01-01',
        status: 'pending',
      },
    ],
  });

  drivers.value.unshift(created);
  createOpen.value = false;
  phoneError.value = '';
  newDriver.value = {
    firstName: '',
    lastName: '',
    phone: '+251',
    email: '',
    vehicleModel: '',
    vehicleColor: '',
    plateNumber: '',
    vehicleType: 'sedan',
    drivingLicenseNumber: '',
    serviceTypes: ['ride'],
    profileImage: null,
    carImage: null,
    driverLicenseImage: null,
    libreImage: null,
    nationalIdFrontImage: null,
    nationalIdBackImage: null,
  };
  toastStore.push({ title: created.name, description: t('drivers.registerDriver'), variant: 'success' });
}

async function handleVerification(drv, status) {
  try {
    const updated = await driverService.updateVerification(drv.id, status);
    const idx = drivers.value.findIndex((d) => d.id === updated.id);
    if (idx !== -1) drivers.value[idx] = updated;
    selectedDriver.value = null;
    editing.value = false;
    const msg = status === 'approved'
      ? `${updated.name} approved. SMS notification sent.`
      : status === 'rejected'
        ? `${updated.name} rejected.`
        : `${updated.name} suspended.`;
    toastStore.push({ title: status === 'approved' ? 'Driver Approved' : 'Driver Updated', description: msg, variant: status === 'approved' ? 'success' : 'info' });
  } catch (e) {
    toastStore.push({ title: 'Action failed', description: e?.message || 'Please try again.', variant: 'error' });
  }
}

function startEdit(driver) {
  editing.value = true;
  editForm.value = {
    firstName: driver.firstName || driver.name?.split(' ')?.[0] || '',
    lastName: driver.lastName || driver.name?.split(' ').slice(1).join(' ') || '',
    phone: driver.phone || '',
    email: driver.email || '',
    vehicleModel: driver.vehicleModel || '',
    plateNumber: driver.plateNumber || '',
    drivingLicenseNumber: driver.drivingLicenseNumber || '',
    serviceTypes: Array.isArray(driver.serviceTypes) ? [...driver.serviceTypes] : ['ride'],
  };
}

async function saveEdit() {
  if (!selectedDriver.value) return;
  try {
    const updated = await driverService.update(selectedDriver.value.id, { ...editForm.value });
    const idx = drivers.value.findIndex((d) => d.id === updated.id);
    if (idx !== -1) drivers.value[idx] = updated;
    selectedDriver.value = updated;
    editing.value = false;
    toastStore.push({ title: 'Driver updated', description: `${updated.name} saved successfully.`, variant: 'success' });
  } catch (e) {
    toastStore.push({ title: 'Update failed', description: e?.message || 'Please try again.', variant: 'error' });
  }
}

async function deleteDriver(driver) {
  if (!driver || !confirm(`Delete ${driver.name}? This cannot be undone.`)) return;
  try {
    await driverService.remove(driver.id);
    drivers.value = drivers.value.filter((d) => d.id !== driver.id);
    selectedDriver.value = null;
    editing.value = false;
    toastStore.push({ title: 'Driver deleted', description: `${driver.name} was removed.`, variant: 'warning' });
  } catch (e) {
    toastStore.push({ title: 'Delete failed', description: e?.message || 'Please try again.', variant: 'error' });
  }
}

onMounted(async () => {
  loadCache();
  await loadDrivers();
  startPolling();
  startRealtime();
});
watch(() => tenantStore.activeCompanyId, async () => {
  loadCache();
  await loadDrivers();
});
onBeforeUnmount(() => {
  stopPolling();
  stopRealtime();
});
</script>

<template>
  <div class="space-y-4">
    <DataTable :columns="columns" :rows="filteredDrivers" :loading="loading" @row-click="(d) => (selectedDriver = d)">
      <template #toolbar>
        <div class="flex flex-wrap items-center gap-2">
          <div class="flex flex-wrap items-center gap-1 rounded-lg bg-neutral-100 p-1 dark:bg-neutral-800">
            <button
              v-for="tab in ['all', 'online', 'on_trip', 'offline', 'pending', 'suspended']"
              :key="tab"
              type="button"
              @click="filterMode = tab"
              class="rounded-md px-3 py-1.5 text-xs font-semibold capitalize transition-colors"
              :class="filterMode === tab ? 'bg-white text-neutral-950 shadow-xs dark:bg-neutral-900 dark:text-white' : 'text-neutral-700 hover:text-neutral-950 dark:text-neutral-200 dark:hover:text-white'"
            >
              {{ tab === 'all' ? t('app.all') : tab === 'on_trip' ? `On Trip (${onTripCount})` : tab === 'online' ? `Online (${onlineCount})` : tab === 'offline' ? `Offline (${offlineCount})` : t(`statuses.${tab}`) }}
            </button>
          </div>
          <div class="inline-flex items-center gap-2 rounded-lg border border-neutral-200 bg-white px-3 py-1.5 text-xs font-semibold dark:border-neutral-700 dark:bg-neutral-900">
            <span class="h-2 w-2 rounded-full" :class="realtimeState==='live' ? 'bg-emerald-500 animate-pulse' : realtimeState==='connecting' || realtimeState==='polling' ? 'bg-amber-500 animate-pulse' : 'bg-red-500'"></span>
            <span>{{ realtimeState==='live' ? 'Real-time (Ably)' : realtimeState==='connecting' ? 'Connecting...' : realtimeState==='polling' ? 'Live polling' : 'Offline cache' }}</span>
            <span v-if="lastUpdatedAt" class="text-neutral-500 dark:text-neutral-400">? {{ new Date(lastUpdatedAt).toLocaleTimeString() }}</span>
          </div>
        </div>

        <button
          v-if="authStore.can('drivers', 'create')"
          type="button"
          @click="createOpen = true"
          class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-950 px-3.5 py-2 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950"
        >
          <Plus class="h-3.5 w-3.5" />
          <span>{{ t('drivers.registerDriver') }}</span>
        </button>
      </template>

      <template #cell-name="{ row }">
        <div class="flex items-center gap-2.5">
          <img
            v-if="row.avatarUrl"
            :src="row.avatarUrl"
            :alt="row.name"
            referrerPolicy="no-referrer"
            class="h-8 w-8 rounded-full object-cover"
          />
          <div v-else class="flex h-8 w-8 items-center justify-center rounded-full bg-neutral-900 text-[11px] font-bold text-amber-300">
            {{ row.name.slice(0, 2).toUpperCase() }}
          </div>
          <div>
            <div class="font-bold text-neutral-950 dark:text-white">{{ row.name }}</div>
            <div class="text-xs font-medium text-neutral-700 dark:text-neutral-300">{{ row.phone }}</div>
          </div>
        </div>
      </template>

      <template #cell-vehicle="{ row }">
        <div class="font-medium text-neutral-950 dark:text-white">{{ row.vehicleModel }}</div>
        <div class="text-xs font-mono font-medium text-neutral-700 dark:text-neutral-300">{{ row.plateNumber }}</div>
      </template>

      <template #cell-availability="{ row }">
        <div class="space-y-1">
          <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[11px] font-bold uppercase tracking-wide"
            :class="statusOf(row)==='online' ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : statusOf(row)==='on_trip' ? 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' : 'bg-neutral-200 text-neutral-700 dark:bg-neutral-800 dark:text-neutral-300'">
            <span class="h-1.5 w-1.5 rounded-full" :class="statusOf(row)==='online' ? 'bg-emerald-500 animate-pulse' : statusOf(row)==='on_trip' ? 'bg-amber-500 animate-pulse' : 'bg-neutral-500'"></span>
            {{ statusOf(row) === 'on_trip' ? (row.connectionStatus === 'disconnected' ? 'ON TRIP (Connection Lost)' : 'ON TRIP') : statusOf(row) === 'online' ? (row.connectionStatus === 'disconnected' ? 'ONLINE (Reconnecting)' : 'ONLINE') : 'OFFLINE' }}
          </span>
          <div v-if="row.activeTripId" class="text-[10px] text-neutral-500 dark:text-neutral-400">Trip: {{ row.activeTripId }}</div>
          <div v-if="statusOf(row) === 'on_trip'" class="w-28">
            <div class="flex items-center justify-between text-[10px] text-neutral-500 mb-0.5">
              <span>Progress</span>
              <span class="font-semibold text-neutral-700 dark:text-neutral-200">{{ row.activeTripProgressPct ?? 0 }}%</span>
            </div>
            <div class="h-1.5 w-full overflow-hidden rounded-full bg-neutral-200 dark:bg-neutral-700">
              <div class="h-full rounded-full bg-amber-500" :style="{ width: Math.max(0, Math.min(100, Number(row.activeTripProgressPct ?? 0))) + '%' }"></div>
            </div>
          </div>
        </div>
      </template>

      <template #cell-verificationStatus="{ row }">
        <StatusLabel :status="row.verificationStatus" />
      </template>

      <template #cell-location="{ row }">
        <div class="text-xs text-neutral-800 dark:text-neutral-200">
          <template v-if="statusOf(row) === 'on_trip'">
            <span class="inline-flex items-center rounded-full bg-amber-50 px-2 py-1 text-[10px] font-semibold text-amber-700 dark:bg-amber-950/30 dark:text-amber-300">Hidden during trip</span>
          </template>
          <template v-else-if="getDriverLatLng(row)">
            <div class="font-mono">{{ getDriverLatLng(row).lat.toFixed(5) }}, {{ getDriverLatLng(row).lng.toFixed(5) }}</div>
            <div class="text-[11px] text-neutral-500">Acc: {{ getDriverLatLng(row).accuracy != null ? Number(getDriverLatLng(row).accuracy).toFixed(0) + 'm' : '-' }}</div>
          </template>
          <template v-else>
            <span class="text-neutral-500">No location</span>
          </template>
        </div>
      </template>

      <template #cell-lastUpdate="{ row }">
        <div class="text-xs">
          <div class="text-neutral-800 dark:text-neutral-200">{{ formatTime((getDriverLatLng(row) || {}).lastSeenAt || row.lastLocationAt) }}</div>
          <div v-if="isStaleLastSeen((getDriverLatLng(row) || {}).lastSeenAt || row.lastLocationAt)" class="text-[11px] font-semibold text-amber-600">Stale</div>
        </div>
      </template>

      <template #cell-viewMap="{ row }">
        <button
          type="button"
          class="inline-flex items-center gap-1 rounded-lg border border-neutral-300 px-2 py-1 text-xs font-semibold text-neutral-800 hover:bg-neutral-100 disabled:opacity-50 dark:border-neutral-700 dark:text-neutral-200 dark:hover:bg-neutral-800"
          :disabled="!getDriverLatLng(row) || statusOf(row) === 'on_trip'"
          @click.stop="mapDriver = row"
        >
          <MapPin class="h-3.5 w-3.5" />
          {{ statusOf(row) === 'on_trip' ? 'Hidden' : 'View' }}
        </button>
      </template>

      <template #cell-rating="{ row }">
        <span class="inline-flex items-center gap-1 font-semibold text-neutral-950 dark:text-white">
          <Star class="h-3.5 w-3.5 text-amber-500 fill-amber-500" />
          {{ row.rating.toFixed(2) }}
        </span>
      </template>

      <template #cell-totalTrips="{ row }">
        <span class="font-semibold tabular-nums">{{ Number(row.totalTrips || 0) }}</span>
      </template>

      <template #cell-totalDistanceKm="{ row }">
        <span class="font-semibold tabular-nums">{{ Number(row.totalDistanceKm || 0).toFixed(2) }}</span>
      </template>

      <template #cell-driverEarnings="{ row }">
        <span class="font-semibold tabular-nums">{{ formatCurrency(Number(row.driverEarnings || 0), tenantStore.branding.currency) }}</span>
      </template>

      <template #cell-companyEarnings="{ row }">
        <span class="font-semibold tabular-nums">{{ formatCurrency(Number(row.companyEarnings || 0), tenantStore.branding.currency) }}</span>
      </template>

      <template #cell-walletBalance="{ row }">
        <span class="font-semibold tabular-nums">{{ formatCurrency(Number(row.walletBalance || 0), tenantStore.branding.currency) }}</span>
      </template>
    </DataTable>

    <!-- Driver Detail Drawer -->
    <SlideDrawer
      :open="Boolean(selectedDriver)"
      :title="selectedDriver?.name || ''"
      :subtitle="selectedDriver ? `${selectedDriver.vehicleModel || ''} • ${selectedDriver.plateNumber || ''}` : ''"
      @close="selectedDriver = null; editing = false"
    >
      <div v-if="selectedDriver" class="space-y-5 text-sm">
        <div class="flex items-center gap-4">
          <img v-if="selectedDriver.avatarUrl" :src="selectedDriver.avatarUrl" alt="Profile" class="h-16 w-16 rounded-full object-cover border border-neutral-200 dark:border-neutral-700" />
          <div v-else class="h-16 w-16 rounded-full bg-amber-100 text-amber-800 flex items-center justify-center font-bold text-lg">{{ (selectedDriver.name || 'D').slice(0,1) }}</div>
          <div class="min-w-0">
            <div class="font-bold text-neutral-950 dark:text-white">{{ selectedDriver.name }}</div>
            <div class="text-xs text-neutral-600 dark:text-neutral-300">{{ selectedDriver.phone }}</div>
            <div class="text-xs text-neutral-600 dark:text-neutral-300">{{ selectedDriver.email || 'No email' }}</div>
          </div>
        </div>

        <div class="grid grid-cols-2 gap-4 rounded-xl border border-neutral-200 p-4 dark:border-neutral-800">
          <div><div class="text-xs text-neutral-600 dark:text-neutral-300">Status</div><div class="mt-1"><StatusLabel :status="selectedDriver.verificationStatus || 'pending'" /></div></div>
          <div><div class="text-xs text-neutral-600 dark:text-neutral-300">Availability</div><div class="mt-1 font-semibold capitalize">{{ statusOf(selectedDriver) === 'on_trip' ? 'On Trip' : (statusOf(selectedDriver) || 'offline') }}</div></div>
          <div><div class="text-xs text-neutral-600 dark:text-neutral-300">License No.</div><div class="mt-1 font-semibold">{{ selectedDriver.drivingLicenseNumber || '-' }}</div></div>
          <div><div class="text-xs text-neutral-600 dark:text-neutral-300">Service Types</div><div class="mt-1 font-semibold">{{ (selectedDriver.serviceTypes || []).join(', ') || '-' }}</div></div>
          <div><div class="text-xs text-neutral-600 dark:text-neutral-300">Trips</div><div class="mt-1 font-bold tabular-nums">{{ Number(selectedDriver.totalTrips || 0) }}</div></div>
          <div><div class="text-xs text-neutral-600 dark:text-neutral-300">Total Distance (km)</div><div class="mt-1 font-bold tabular-nums">{{ Number(selectedDriver.totalDistanceKm || 0).toFixed(2) }}</div></div>
          <div><div class="text-xs text-neutral-600 dark:text-neutral-300">Driver Earnings</div><div class="mt-1 font-bold tabular-nums">{{ formatCurrency(Number(selectedDriver.driverEarnings || 0), tenantStore.branding.currency) }}</div></div>
          <div><div class="text-xs text-neutral-600 dark:text-neutral-300">Company Earnings</div><div class="mt-1 font-bold tabular-nums">{{ formatCurrency(Number(selectedDriver.companyEarnings || 0), tenantStore.branding.currency) }}</div></div>
          <div><div class="text-xs text-neutral-600 dark:text-neutral-300">{{ t('drivers.wallet') }}</div><div class="mt-1 font-bold tabular-nums">{{ formatCurrency(Number(selectedDriver.walletBalance || 0), tenantStore.branding.currency) }}</div></div>
        </div>

        <div>
          <h4 class="font-display text-xs font-bold uppercase tracking-wider text-neutral-800 dark:text-neutral-200">Documents / Images</h4>
          <div class="mt-2 grid grid-cols-2 gap-3">
            <button v-if="selectedDriver.avatarUrl" type="button" @click="imagePreview = selectedDriver.avatarUrl" class="block rounded-lg border border-neutral-200 p-2 text-xs text-left dark:border-neutral-800"><img :src="selectedDriver.avatarUrl" class="h-24 w-full object-cover rounded mb-1" /><span>Profile</span></button>
            <button v-if="selectedDriver.carImage" type="button" @click="imagePreview = selectedDriver.carImage" class="block rounded-lg border border-neutral-200 p-2 text-xs text-left dark:border-neutral-800"><img :src="selectedDriver.carImage" class="h-24 w-full object-cover rounded mb-1" /><span>Car</span></button>
            <button v-if="selectedDriver.driverLicenseImage" type="button" @click="imagePreview = selectedDriver.driverLicenseImage" class="block rounded-lg border border-neutral-200 p-2 text-xs text-left dark:border-neutral-800"><img :src="selectedDriver.driverLicenseImage" class="h-24 w-full object-cover rounded mb-1" /><span>Driver License</span></button>
            <button v-if="selectedDriver.libreImage" type="button" @click="imagePreview = selectedDriver.libreImage" class="block rounded-lg border border-neutral-200 p-2 text-xs text-left dark:border-neutral-800"><img :src="selectedDriver.libreImage" class="h-24 w-full object-cover rounded mb-1" /><span>Livre</span></button>
            <button v-if="selectedDriver.nationalIdFrontImage" type="button" @click="imagePreview = selectedDriver.nationalIdFrontImage" class="block rounded-lg border border-neutral-200 p-2 text-xs text-left dark:border-neutral-800"><img :src="selectedDriver.nationalIdFrontImage" class="h-24 w-full object-cover rounded mb-1" /><span>National ID Front</span></button>
            <button v-if="selectedDriver.nationalIdBackImage" type="button" @click="imagePreview = selectedDriver.nationalIdBackImage" class="block rounded-lg border border-neutral-200 p-2 text-xs text-left dark:border-neutral-800"><img :src="selectedDriver.nationalIdBackImage" class="h-24 w-full object-cover rounded mb-1" /><span>National ID Back</span></button>
          </div>
        </div>

        <div v-if="editing" class="space-y-3 rounded-xl border border-neutral-200 p-4 dark:border-neutral-800">
          <h4 class="font-bold text-neutral-950 dark:text-white">Edit Driver</h4>
          <div class="grid grid-cols-2 gap-2">
            <input v-model="editForm.firstName" placeholder="First name" class="rounded-lg border px-3 py-2 text-xs dark:bg-neutral-950 dark:border-neutral-700" />
            <input v-model="editForm.lastName" placeholder="Last name" class="rounded-lg border px-3 py-2 text-xs dark:bg-neutral-950 dark:border-neutral-700" />
            <input v-model="editForm.phone" placeholder="+2519..." class="rounded-lg border px-3 py-2 text-xs dark:bg-neutral-950 dark:border-neutral-700" />
            <input v-model="editForm.email" placeholder="Email" class="rounded-lg border px-3 py-2 text-xs dark:bg-neutral-950 dark:border-neutral-700" />
            <input v-model="editForm.vehicleModel" placeholder="Vehicle model" class="rounded-lg border px-3 py-2 text-xs dark:bg-neutral-950 dark:border-neutral-700" />
            <input v-model="editForm.plateNumber" placeholder="Plate" class="rounded-lg border px-3 py-2 text-xs dark:bg-neutral-950 dark:border-neutral-700" />
            <input v-model="editForm.drivingLicenseNumber" placeholder="License No" class="rounded-lg border px-3 py-2 text-xs col-span-2 dark:bg-neutral-950 dark:border-neutral-700" />
          </div>
          <div class="flex gap-2">
            <button type="button" @click="saveEdit" class="rounded-lg bg-neutral-950 px-4 py-2 text-xs font-bold text-amber-300">Save</button>
            <button type="button" @click="editing=false" class="rounded-lg border px-4 py-2 text-xs font-bold">Cancel</button>
          </div>
        </div>

        <div class="flex flex-wrap gap-2 border-t border-neutral-200 pt-4 dark:border-neutral-800">
          <button
            v-if="authStore.can('drivers', 'approve') && selectedDriver.verificationStatus !== 'approved'"
            type="button"
            @click="handleVerification(selectedDriver, 'approved')"
            class="min-w-[110px] rounded-lg bg-emerald-700 px-4 py-2 text-xs font-bold text-white hover:bg-emerald-800"
          >{{ t('app.approve') }}</button>
          <button
            v-if="authStore.can('drivers', 'approve') && selectedDriver.verificationStatus !== 'rejected'"
            type="button"
            @click="handleVerification(selectedDriver, 'rejected')"
            class="min-w-[110px] rounded-lg border border-red-400 px-4 py-2 text-xs font-bold text-red-800 hover:bg-red-50 dark:border-red-700 dark:text-red-300"
          >{{ t('app.reject') }}</button>
          <button
            v-if="authStore.can('drivers', 'approve') && selectedDriver.verificationStatus !== 'suspended'"
            type="button"
            @click="handleVerification(selectedDriver, 'suspended')"
            class="min-w-[110px] rounded-lg border border-amber-400 px-4 py-2 text-xs font-bold text-amber-800 hover:bg-amber-50 dark:border-amber-500 dark:text-amber-300"
          >{{ t('app.suspend') }}</button>
          <button
            v-if="authStore.can('drivers', 'approve') && selectedDriver.verificationStatus !== 'pending'"
            type="button"
            @click="handleVerification(selectedDriver, 'pending')"
            class="min-w-[110px] rounded-lg border border-neutral-400 px-4 py-2 text-xs font-bold text-neutral-900 hover:bg-neutral-100 dark:border-neutral-600 dark:text-white"
          >Pending</button>
          <button type="button" @click="startEdit(selectedDriver)" class="min-w-[110px] rounded-lg border border-sky-400 px-4 py-2 text-xs font-bold text-sky-800 hover:bg-sky-50 dark:text-sky-300">Edit</button>
          <button type="button" @click="deleteDriver(selectedDriver)" class="min-w-[110px] rounded-lg bg-red-700 px-4 py-2 text-xs font-bold text-white hover:bg-red-800">Delete</button>
        </div>
      </div>
    </SlideDrawer>
    <!-- Register Driver Drawer -->
    <SlideDrawer :open="createOpen" :title="t('drivers.registerDriver')" @close="createOpen = false">
      <form class="space-y-4" @submit.prevent="handleCreateDriver">
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">First Name</label>
            <input v-model="newDriver.firstName" required type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Last Name</label>
            <input v-model="newDriver.lastName" required type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Phone Number (Ethiopia)</label>
            <input
              :value="newDriver.phone"
              @input="onPhoneInput"
              required
              type="tel"
              placeholder="+2519XXXXXXXX"
              class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white"
            />
            <p class="mt-1 text-[11px] text-neutral-600 dark:text-neutral-300">Format: +251 then 9/7 + 8 digits (0 after +251 is removed automatically).</p>
            <p v-if="phoneError" class="mt-1 text-[11px] font-medium text-red-600">{{ phoneError }}</p>
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Email (optional)</label>
            <input v-model="newDriver.email" type="email" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Vehicle Model / Name</label>
            <input v-model="newDriver.vehicleModel" required type="text" placeholder="Toyota Corolla 2022" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Plate Number</label>
            <input v-model="newDriver.plateNumber" required type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Driving License Number</label>
            <input v-model="newDriver.drivingLicenseNumber" type="text" placeholder="TG-DL-..." class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Vehicle Color</label>
            <input v-model="newDriver.vehicleColor" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
        </div>

        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Drive Method (select one or more)</label>
          <div class="mt-2 flex flex-wrap gap-3">
            <label
              v-for="opt in serviceTypeOptions"
              :key="opt.value"
              class="inline-flex items-center gap-2 rounded-full border px-3 py-2 text-xs font-semibold cursor-pointer"
              :class="newDriver.serviceTypes.includes(opt.value)
                ? 'border-amber-500 bg-amber-50 text-amber-900 dark:border-amber-400 dark:bg-amber-950/30 dark:text-amber-200'
                : 'border-neutral-300 text-neutral-800 dark:border-neutral-700 dark:text-neutral-200'"
            >
              <input
                type="checkbox"
                class="h-3.5 w-3.5 rounded-full border-neutral-400 text-amber-600 focus:ring-amber-500"
                :checked="newDriver.serviceTypes.includes(opt.value)"
                @change="toggleServiceType(opt.value)"
              />
              <span>{{ opt.label }}</span>
            </label>
          </div>
        </div>

        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Profile Image</label>
            <input type="file" accept="image/*" @change="setFile('profileImage', $event)" class="mt-1 block w-full text-xs text-neutral-700 dark:text-neutral-200 file:mr-3 file:rounded-md file:border-0 file:bg-neutral-900 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-amber-300" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Car Image</label>
            <input type="file" accept="image/*" @change="setFile('carImage', $event)" class="mt-1 block w-full text-xs text-neutral-700 dark:text-neutral-200 file:mr-3 file:rounded-md file:border-0 file:bg-neutral-900 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-amber-300" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Driver License Image</label>
            <input type="file" accept="image/*" @change="setFile('driverLicenseImage', $event)" class="mt-1 block w-full text-xs text-neutral-700 dark:text-neutral-200 file:mr-3 file:rounded-md file:border-0 file:bg-neutral-900 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-amber-300" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Livre Image</label>
            <input type="file" accept="image/*" @change="setFile('libreImage', $event)" class="mt-1 block w-full text-xs text-neutral-700 dark:text-neutral-200 file:mr-3 file:rounded-md file:border-0 file:bg-neutral-900 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-amber-300" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">National ID (Front)</label>
            <input type="file" accept="image/*" @change="setFile('nationalIdFrontImage', $event)" class="mt-1 block w-full text-xs text-neutral-700 dark:text-neutral-200 file:mr-3 file:rounded-md file:border-0 file:bg-neutral-900 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-amber-300" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">National ID (Back)</label>
            <input type="file" accept="image/*" @change="setFile('nationalIdBackImage', $event)" class="mt-1 block w-full text-xs text-neutral-700 dark:text-neutral-200 file:mr-3 file:rounded-md file:border-0 file:bg-neutral-900 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-amber-300" />
          </div>
        </div>
      </form>
      <template #footer>
        <div class="flex justify-end gap-2">
          <button type="button" @click="createOpen = false" class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-semibold text-neutral-900 dark:border-neutral-700 dark:text-white">{{ t('app.cancel') }}</button>
          <button type="button" @click="handleCreateDriver" class="rounded-lg bg-neutral-950 px-4 py-2 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950">{{ t('app.create') }}</button>
        </div>
      </template>
    </SlideDrawer>

    <div v-if="imagePreview" class="fixed inset-0 z-[120] flex items-center justify-center bg-black/70 p-4" @click.self="imagePreview = ''">
      <div class="relative max-h-[90vh] max-w-5xl w-full">
        <button type="button" class="absolute right-2 top-2 rounded-lg bg-white/90 px-3 py-1.5 text-xs font-bold text-neutral-900" @click="imagePreview = ''">Close</button>
        <img :src="imagePreview" alt="Preview" class="max-h-[90vh] w-full rounded-xl object-contain bg-white" />
      </div>
    </div>

    <div v-if="mapDriver" class="fixed inset-0 z-[130] flex items-center justify-center bg-black/70 p-4" @click.self="mapDriver = null">
      <div class="relative w-full max-w-4xl rounded-xl bg-white dark:bg-neutral-900 overflow-hidden border border-neutral-200 dark:border-neutral-800">
        <div class="flex items-center justify-between px-4 py-3 border-b border-neutral-200 dark:border-neutral-800">
          <div>
            <div class="font-bold text-neutral-950 dark:text-white">{{ mapDriver.name }}</div>
            <div class="text-xs text-neutral-600 dark:text-neutral-300">
              {{ getDriverLatLng(mapDriver) ? `${getDriverLatLng(mapDriver).lat.toFixed(5)}, ${getDriverLatLng(mapDriver).lng.toFixed(5)}` : 'No location' }}
              <span v-if="getDriverLatLng(mapDriver)?.accuracy != null"> • Acc {{ Number(getDriverLatLng(mapDriver).accuracy).toFixed(0) }}m</span>
              <span> • {{ statusOf(mapDriver) === 'on_trip' ? 'On Trip' : statusOf(mapDriver) }}</span>
            </div>
            <div class="text-[11px] text-neutral-500">Last update: {{ formatTime((getDriverLatLng(mapDriver) || {}).lastSeenAt || mapDriver.lastLocationAt) }}</div>
          </div>
          <button type="button" class="rounded-lg border border-neutral-300 px-3 py-1.5 text-xs font-semibold dark:border-neutral-700" @click="mapDriver = null">Close</button>
        </div>
        <div class="h-[60vh] min-h-[320px]">
          <LeafletMap
            v-if="getDriverLatLng(mapDriver)"
            :pickup="{ lat: getDriverLatLng(mapDriver).lat, lng: getDriverLatLng(mapDriver).lng }"
            :destination="null"
            :center="[getDriverLatLng(mapDriver).lat, getDriverLatLng(mapDriver).lng]"
            :zoom="15"
          />
          <div v-else class="h-full flex items-center justify-center text-sm text-neutral-500">No location available</div>
        </div>
      </div>
    </div>
  </div>
</template>
