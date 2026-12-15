<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { importLibrary, setOptions } from '@googlemaps/js-api-loader';
import { Crosshair, Layers, Minus, Plus } from 'lucide-vue-next';
import { useI18n } from 'vue-i18n';
import { appEnv } from '@/config/env';
import { useThemeStore } from '@/stores/theme';

const props = defineProps({
  drivers: {
    type: Array,
    default: () => [],
  },
  rides: {
    type: Array,
    default: () => [],
  },
  selectedDriverId: {
    type: String,
    default: null,
  },
  pickup: {
    type: Object,
    default: null,
  },
  destination: {
    type: Object,
    default: null,
  },
});

const emit = defineEmits({
  'select-driver': (driver) => true,
  'map-click': (point) => point && typeof point.lat === 'number',
});

const { t, locale } = useI18n();
const themeStore = useThemeStore();

const mapContainerRef = ref(null);
const usingGoogleMaps = ref(false);
const mapLoadFailed = ref(false);
const zoomLevel = ref(13);
const mapType = ref('roadmap');

let mapsOptionsInitialized = false;
let mapInstance = null;
let infoWindow = null;
let driverMarkers = [];
let bookingMarkers = [];
let waypointMarkers = [];
let routePolyline = null;
let lastRouteKey = '';

const MEKELLE_CENTER = { lat: 13.4967, lng: 39.4753 };

function createMarkerBadge(label, bgColor, textColor, isSelected = false) {
  const el = document.createElement('div');
  el.style.display = 'flex';
  el.style.alignItems = 'center';
  el.style.gap = '6px';
  el.style.padding = '5px 9px';
  el.style.borderRadius = '8px';
  el.style.background = bgColor;
  el.style.color = textColor;
  el.style.fontFamily = 'Plus Jakarta Sans, sans-serif';
  el.style.fontSize = '11px';
  el.style.fontWeight = '700';
  el.style.boxShadow = isSelected
    ? '0 0 0 3px rgba(212, 175, 55, 0.75), 0 6px 16px rgba(0,0,0,0.35)'
    : '0 4px 10px rgba(0,0,0,0.28)';
  el.style.border = '1px solid rgba(255,255,255,0.25)';
  el.style.cursor = 'pointer';
  el.textContent = label;
  return el;
}

function isQuotaError(err) {
  const msg = String((err && err.message) || err || '');
  return (
    msg.includes('RESOURCE_EXHAUSTED') ||
    msg.includes('OVER_QUERY_LIMIT') ||
    msg.includes('OverQuotaMapError') ||
    msg.includes('429')
  );
  const activeMapBookings = computed(() =>
    props.rides.filter((ride) => !['completed', 'cancelled'].includes(ride.status) && ride.pickup?.lat && ride.pickup?.lng)
  );
}

async function initGoogleMap() {
  if (!mapContainerRef.value || !appEnv.googleMapsApiKey) {
    usingGoogleMaps.value = false;
    return;
  }

  try {
    if (!mapsOptionsInitialized) {
      setOptions({
        key: appEnv.googleMapsApiKey,
        v: 'weekly',
        language: locale.value === 'ti' ? 'ti' : locale.value === 'am' ? 'am' : 'en',
        region: 'ET',
      });
      mapsOptionsInitialized = true;
    }

    const { Map, InfoWindow } = (await importLibrary('maps'));
    mapInstance = new Map(mapContainerRef.value, {
      center: MEKELLE_CENTER,
      zoom: zoomLevel.value,
      mapId: appEnv.googleMapsMapId || 'DEMO_MAP_ID',
      disableDefaultUI: true,
      gestureHandling: 'greedy',
      mapTypeId: mapType.value,
      colorScheme: themeStore.isDark ? 'DARK' : 'LIGHT',
      internalUsageAttributionIds: ['gmp_mcp_codeassist_v1_aistudio'],
    });

    infoWindow = new InfoWindow();
    mapInstance.addListener('click', (e) => {
      const lat = e?.latLng?.lat?.();
      const lng = e?.latLng?.lng?.();
      if (typeof lat === 'number' && typeof lng === 'number') emit('map-click', { lat, lng });
    });
    usingGoogleMaps.value = true;
    mapLoadFailed.value = false;

    await syncMarkersAndRoute();
  } catch (err) {
    if (isQuotaError(err)) {
      window.dispatchEvent(new CustomEvent('gmp-quota-exceeded'));
    }
    usingGoogleMaps.value = false;
    mapLoadFailed.value = true;
  }
}

function clearMapOverlays() {
  driverMarkers.forEach((m) => (m.map = null));
  driverMarkers = [];
  bookingMarkers.forEach((m) => (m.map = null));
  bookingMarkers = [];
  waypointMarkers.forEach((m) => (m.map = null));
  waypointMarkers = [];
  if (routePolyline) {
    routePolyline.setMap(null);
    routePolyline = null;
  }
}

async function syncMarkersAndRoute() {
  if (!mapInstance || !usingGoogleMaps.value) return;

  try {
    const { AdvancedMarkerElement } = (await importLibrary('marker'));
    const { Polyline } = (await importLibrary('maps'));

    driverMarkers.forEach((m) => (m.map = null));
    driverMarkers = [];
    bookingMarkers.forEach((m) => (m.map = null));
    bookingMarkers = [];
    waypointMarkers.forEach((m) => (m.map = null));
    waypointMarkers = [];

    for (const driver of props.drivers) {
      const selected = driver.id === props.selectedDriverId;
      const bg =
        driver.availability === 'online'
          ? '#111111'
          : driver.availability === 'busy'
          ? '#B45309'
          : '#525252';
      const fg = driver.availability === 'online' ? '#D4AF37' : '#FFFFFF';
      const badge = createMarkerBadge(driver.name.split(' ')[0], bg, fg, selected);

      const marker = new AdvancedMarkerElement({
        map: mapInstance,
        position: { lat: driver.location.lat, lng: driver.location.lng },
        title: `${driver.name} (${driver.plateNumber})`,
        content: badge,
      });

      marker.addListener('click', () => {
        emit('select-driver', driver);
        if (infoWindow && mapInstance) {
          const container = document.createElement('div');
          container.style.fontFamily = 'DM Sans, sans-serif';
          container.style.fontSize = '12px';
          container.style.color = '#111111';
          container.style.padding = '2px 4px';

          const titleEl = document.createElement('div');
          titleEl.style.fontWeight = '700';
          titleEl.textContent = driver.name;

          const subEl = document.createElement('div');
          subEl.style.color = '#525252';
          subEl.textContent = `${driver.vehicleModel} A� ${driver.plateNumber}`;

          const locEl = document.createElement('div');
          locEl.style.color = '#737373';
          locEl.style.marginTop = '2px';
          locEl.textContent = driver.location.address;

          container.append(titleEl, subEl, locEl);
          infoWindow.setContent(container);
          infoWindow.open({ map: mapInstance, anchor: marker });
        }
      });

      driverMarkers.push(marker);
    }

    for (const ride of props.rides.filter((item) => !['completed', 'cancelled'].includes(item.status))) {
      const pickup = ride.pickup;
      if (!pickup?.lat || !pickup?.lng) continue;
      const marker = new AdvancedMarkerElement({
        map: mapInstance,
        position: { lat: Number(pickup.lat), lng: Number(pickup.lng) },
        title: `${ride.reference || ride.id}: ${pickup.name || pickup.address || 'Pickup'}`,
        content: createMarkerBadge(ride.reference || 'Booking', '#7C3AED', '#FFFFFF'),
      });
      bookingMarkers.push(marker);
    }

    if (props.pickup) {
      const pickupMarker = new AdvancedMarkerElement({
        map: mapInstance,
        position: { lat: props.pickup.lat, lng: props.pickup.lng },
        title: `Pickup: ${props.pickup.address}`,
        content: createMarkerBadge('Pickup', '#16A34A', '#FFFFFF', true),
      });
      waypointMarkers.push(pickupMarker);
    }

    if (props.destination) {
      const destMarker = new AdvancedMarkerElement({
        map: mapInstance,
        position: { lat: props.destination.lat, lng: props.destination.lng },
        title: `Destination: ${props.destination.address}`,
        content: createMarkerBadge('Dropoff', '#DC2626', '#FFFFFF', true),
      });
      waypointMarkers.push(destMarker);
    }

    if (props.pickup && props.destination) {
      const routeKey = `${props.pickup.lat},${props.pickup.lng}->${props.destination.lat},${props.destination.lng}`;
      if (routeKey !== lastRouteKey) {
        lastRouteKey = routeKey;
        if (routePolyline) {
          routePolyline.setMap(null);
          routePolyline = null;
        }

        let pathPoints = [
          { lat: props.pickup.lat, lng: props.pickup.lng },
          { lat: props.destination.lat, lng: props.destination.lng },
        ];

        try {
          const routesLib = (await importLibrary('routes'));
          if (routesLib?.Route?.computeRoutes) {
            const { routes } = await routesLib.Route.computeRoutes({
              origin: { lat: props.pickup.lat, lng: props.pickup.lng },
              destination: { lat: props.destination.lat, lng: props.destination.lng },
              travelMode: 'DRIVING',
              fields: ['path'],
            });
            if (routes?.[0]?.path?.length) {
              pathPoints = routes[0].path.map((pt) => ({
                lat: pt.lat(),
                lng: pt.lng(),
              }));
            }
          }
        } catch (routeErr) {
          if (isQuotaError(routeErr)) {
            window.dispatchEvent(new CustomEvent('gmp-quota-exceeded'));
          }
        }

        routePolyline = new Polyline({
          path: pathPoints,
          strokeColor: '#D4AF37',
          strokeOpacity: 0.92,
          strokeWeight: 4,
          map: mapInstance,
        });
      }
    } else if (routePolyline) {
      routePolyline.setMap(null);
      routePolyline = null;
      lastRouteKey = '';
    }
  } catch (err) {
    if (isQuotaError(err)) {
      window.dispatchEvent(new CustomEvent('gmp-quota-exceeded'));
    }
  }
}

function recenter() {
  zoomLevel.value = 13;
  if (mapInstance) {
    mapInstance.panTo(MEKELLE_CENTER);
    mapInstance.setZoom(13);
  }
}

function zoomIn() {
  zoomLevel.value = Math.min(18, zoomLevel.value + 1);
  if (mapInstance) mapInstance.setZoom(zoomLevel.value);
}

function zoomOut() {
  zoomLevel.value = Math.max(10, zoomLevel.value - 1);
  if (mapInstance) mapInstance.setZoom(zoomLevel.value);
}

function toggleMapType() {
  mapType.value = mapType.value === 'roadmap' ? 'hybrid' : 'roadmap';
  if (mapInstance) mapInstance.setMapTypeId(mapType.value);
}

// Fallback SVG projection around Mekelle, Tigray bounds
function projectPoint(lat, lng) {
  const minLat = 13.450;
  const maxLat = 13.535;
  const minLng = 39.445;
  const maxLng = 39.555;
  const x = ((lng - minLng) / (maxLng - minLng)) * 100;
  const y = (1 - (lat - minLat) / (maxLat - minLat)) * 100;
  return {
    x: Math.max(6, Math.min(94, x)),
    y: Math.max(8, Math.min(92, y)),
  };
}

const fallbackPickup = computed(() =>
  props.pickup ? projectPoint(props.pickup.lat, props.pickup.lng) : null
);
const fallbackDest = computed(() =>
  props.destination ? projectPoint(props.destination.lat, props.destination.lng) : null
);

watch(
  () => [props.drivers, props.rides, props.selectedDriverId, props.pickup, props.destination],
  () => {
    void syncMarkersAndRoute();
    if (mapInstance && props.selectedDriverId) {
      const target = props.drivers.find((d) => d.id === props.selectedDriverId);
      if (target) {
        mapInstance.panTo({ lat: target.location.lat, lng: target.location.lng });
      }
    }
  },
  { deep: true }
);

watch(
  () => themeStore.isDark,
  () => {
    if (appEnv.googleMapsApiKey) {
      clearMapOverlays();
      mapInstance = null;
      void initGoogleMap();
    }
  }
);

onMounted(() => {
  if (appEnv.googleMapsApiKey) {
    void initGoogleMap();
  }
});

onBeforeUnmount(() => {
  clearMapOverlays();
  mapInstance = null;
});
</script>

<template>
  <div class="relative h-full min-h-[460px] w-full overflow-hidden rounded-xl border border-neutral-200 bg-neutral-100 dark:border-neutral-800 dark:bg-neutral-900">
    <!-- Google Maps Container -->
    <div
      v-show="usingGoogleMaps && !mapLoadFailed"
      ref="mapContainerRef"
      class="h-full min-h-[460px] w-full"
    />

    <!-- Tactical Meklle, Tigray Coordinate Fallback Map (when no API key or offline) -->
    <div
      v-if="!usingGoogleMaps || mapLoadFailed"
      class="relative h-full min-h-[460px] w-full overflow-hidden bg-neutral-100 dark:bg-neutral-950"
      @click="(e) => { const r = e.currentTarget.getBoundingClientRect(); const x=(e.clientX-r.left)/r.width; const y=(e.clientY-r.top)/r.height; const minLat=13.45,maxLat=13.535,minLng=39.445,maxLng=39.555; const lat=maxLat-y*(maxLat-minLat); const lng=minLng+x*(maxLng-minLng); emit('map-click',{lat:Number(lat.toFixed(6)),lng:Number(lng.toFixed(6))}); }"
    >
      <svg class="absolute inset-0 h-full w-full" viewBox="0 0 1000 600" preserveAspectRatio="none" aria-hidden="true">
        <defs>
          <pattern id="yeha-grid" width="40" height="40" patternUnits="userSpaceOnUse">
            <path
              d="M 40 0 L 0 0 0 40"
              fill="none"
              :stroke="themeStore.isDark ? 'rgba(255,255,255,0.04)' : 'rgba(0,0,0,0.05)'"
              stroke-width="1"
            />
          </pattern>
        </defs>
        <rect width="1000" height="600" fill="url(#yeha-grid)" />
        <!-- Arterial corridors of Mekelle -->
        <path
          d="M 120 320 Q 380 280 560 310 T 880 220"
          fill="none"
          :stroke="themeStore.isDark ? '#262626' : '#E5E5E5'"
          stroke-width="8"
        />
        <path
          d="M 390 60 L 420 290 L 580 520"
          fill="none"
          :stroke="themeStore.isDark ? '#262626' : '#E5E5E5'"
          stroke-width="7"
        />
        <line
          v-if="fallbackPickup && fallbackDest"
          :x1="fallbackPickup.x * 10"
          :y1="fallbackPickup.y * 6"
          :x2="fallbackDest.x * 10"
          :y2="fallbackDest.y * 6"
          stroke="#D4AF37"
          stroke-width="4"
          stroke-dasharray="8 6"
        />
      </svg>

      <!-- Pickup & Destination Fallback Pins -->
      <div
        v-if="fallbackPickup && pickup"
        class="absolute -translate-x-1/2 -translate-y-1/2 rounded-md bg-emerald-600 px-2 py-1 text-[11px] font-semibold text-white shadow"
        :style="{ left: `${fallbackPickup.x}%`, top: `${fallbackPickup.y}%` }"
      >
        Pickup A� {{ pickup.address.split(',')[0] }}
      </div>
      <div
        v-if="fallbackDest && destination"
        class="absolute -translate-x-1/2 -translate-y-1/2 rounded-md bg-red-600 px-2 py-1 text-[11px] font-semibold text-white shadow"
        :style="{ left: `${fallbackDest.x}%`, top: `${fallbackDest.y}%` }"
      >
        Dropoff A� {{ destination.address.split(',')[0] }}
      </div>

      <!-- Driver Markers -->
      <button
        v-for="drv in drivers"
        :key="drv.id"
        type="button"
        @click="emit('select-driver', drv)"
        class="absolute -translate-x-1/2 -translate-y-1/2 rounded-lg border px-2.5 py-1 text-[11px] font-semibold shadow-md transition-transform hover:scale-105"
        :class="[
          drv.id === selectedDriverId ? 'ring-2 ring-amber-400 scale-105' : '',
          drv.availability === 'online'
            ? 'border-amber-500/50 bg-neutral-950 text-amber-400'
            : drv.availability === 'busy'
            ? 'border-amber-700/40 bg-amber-700 text-white'
            : 'border-neutral-400 bg-neutral-600 text-white',
        ]"
        :style="{
          left: `${projectPoint(drv.location.lat, drv.location.lng).x}%`,
          top: `${projectPoint(drv.location.lat, drv.location.lng).y}%`,
        }"
      >
        {{ drv.name.split(' ')[0] }} A� {{ drv.plateNumber.slice(-5) }}
      </button>

      <button
        v-for="ride in activeMapBookings"
        :key="ride.id"
        type="button"
        @click="emit('map-click', { lat: Number(ride.pickup.lat), lng: Number(ride.pickup.lng) })"
        class="absolute -translate-x-1/2 -translate-y-1/2 rounded-md border border-violet-300 bg-violet-700 px-2 py-1 text-[10px] font-bold text-white shadow"
        :style="{
          left: `${projectPoint(Number(ride.pickup.lat), Number(ride.pickup.lng)).x}%`,
          top: `${projectPoint(Number(ride.pickup.lat), Number(ride.pickup.lng)).y}%`,
        }"
      >
        {{ ride.reference || 'Booking' }}
      </button>
    </div>

    <!-- Map Overlay Label & Controls -->
    <div class="pointer-events-none absolute left-4 top-4 flex items-center gap-2">
      <div class="pointer-events-auto rounded-lg border border-neutral-300 bg-white px-3 py-1.5 text-xs font-bold text-neutral-950 shadow-sm dark:border-neutral-700 dark:bg-neutral-900 dark:text-white">
        {{ usingGoogleMaps && !mapLoadFailed ? t('dispatch.mapReady') : t('dispatch.tacticalMap') }}
      </div>
    </div>

    <div class="absolute right-4 top-4 flex flex-col gap-1.5">
      <button
        type="button"
        @click="zoomIn"
        class="flex h-9 w-9 items-center justify-center rounded-lg border border-neutral-200 bg-white text-neutral-700 shadow-sm hover:bg-neutral-50 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-200 dark:hover:bg-neutral-800"
        title="Zoom In"
      >
        <Plus class="h-4 w-4" />
      </button>
      <button
        type="button"
        @click="zoomOut"
        class="flex h-9 w-9 items-center justify-center rounded-lg border border-neutral-200 bg-white text-neutral-700 shadow-sm hover:bg-neutral-50 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-200 dark:hover:bg-neutral-800"
        title="Zoom Out"
      >
        <Minus class="h-4 w-4" />
      </button>
      <button
        type="button"
        @click="recenter"
        class="flex h-9 w-9 items-center justify-center rounded-lg border border-neutral-200 bg-white text-neutral-700 shadow-sm hover:bg-neutral-50 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-200 dark:hover:bg-neutral-800"
        :title="t('dispatch.recenterMap')"
      >
        <Crosshair class="h-4 w-4" />
      </button>
      <button
        v-if="usingGoogleMaps"
        type="button"
        @click="toggleMapType"
        class="flex h-9 w-9 items-center justify-center rounded-lg border border-neutral-200 bg-white text-neutral-700 shadow-sm hover:bg-neutral-50 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-200 dark:hover:bg-neutral-800"
        title="Toggle Satellite / Roadmap"
      >
        <Layers class="h-4 w-4" />
      </button>
    </div>
  </div>
</template>
