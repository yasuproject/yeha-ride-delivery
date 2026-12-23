<template>
  <div class="relative h-full w-full min-h-[300px] overflow-hidden rounded-xl border border-neutral-200 bg-neutral-100 dark:border-neutral-800 dark:bg-neutral-900">
    <div
      ref="mapContainer"
      class="h-full w-full"
      :class="selectionMode ? 'leaflet-picking-cursor' : ''"
    ></div>

    <!-- Loading overlay -->
    <div
      v-if="loading && !loadError"
      class="absolute inset-0 z-[1000] flex items-center justify-center bg-white/80 backdrop-blur-xs dark:bg-neutral-950/80"
      role="status"
      aria-live="polite"
    >
      <div class="flex items-center gap-2 rounded-lg border border-neutral-200 bg-white px-3.5 py-2 text-xs font-medium text-neutral-800 shadow-xs dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-200">
        <svg class="h-4 w-4 animate-spin text-amber-600 dark:text-amber-400" viewBox="0 0 24 24" fill="none">
          <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
          <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" />
        </svg>
        <span>Loading free OpenStreetMap…</span>
      </div>
    </div>

    <!-- Error state -->
    <div
      v-if="loadError"
      class="absolute inset-0 z-[1000] flex flex-col items-center justify-center gap-2 bg-neutral-50 px-6 text-center dark:bg-neutral-900"
      role="alert"
    >
      <p class="text-sm font-semibold text-neutral-900 dark:text-white">Map could not be loaded</p>
      <p class="text-xs text-neutral-600 dark:text-neutral-400">{{ loadError }}</p>
      <button
        type="button"
        class="mt-2 rounded-lg border border-neutral-300 bg-white px-3 py-1.5 text-xs font-semibold text-neutral-900 hover:bg-neutral-100 dark:border-neutral-700 dark:bg-neutral-800 dark:text-white dark:hover:bg-neutral-700"
        @click="initMap"
      >
        Retry map
      </button>
    </div>

    <!-- Optional slot for floating controls / mode pill -->
    <slot name="overlay" />
  </div>
</template>

<script setup>
import { onMounted, onUnmounted, ref, watch } from 'vue';

const props = defineProps({
  pickup: { type: Object, default: null }, // { lat, lng, name? }
  destination: { type: Object, default: null }, // { lat, lng, name? }
  drivers: { type: Array, default: () => [] }, // [{ id, name, lat, lng, onTrip, online, plateNumber? }]
  routeCoords: { type: Array, default: () => [] }, // [[lat, lng], ...]
  center: { type: Array, default: () => [13.4967, 39.4792] }, // Mekelle
  zoom: { type: Number, default: 13 },
  selectionMode: { type: String, default: null }, // 'pickup' | 'dropoff' | null
  draggablePins: { type: Boolean, default: false },
  selectedDriverId: { type: [String, Number], default: null },
});

const emit = defineEmits(['select-location', 'move-pickup', 'move-destination', 'select-driver']);

const mapContainer = ref(null);
const loading = ref(true);
const loadError = ref('');

let map = null;
let pickupMarker = null;
let destinationMarker = null;
let routeLine = null;
let driverMarkers = new Map();
let resizeObserver = null;
let lastRouteKey = '';

function escapeHtml(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function loadLeaflet() {
  return new Promise((resolve, reject) => {
    if (typeof window !== 'undefined' && window.L) {
      resolve(window.L);
      return;
    }

    const existingCss = document.querySelector('link[data-leaflet-css]');
    if (!existingCss) {
      const link = document.createElement('link');
      link.rel = 'stylesheet';
      link.href = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';
      link.setAttribute('data-leaflet-css', '1');
      document.head.appendChild(link);
    }

    const existingScript = document.querySelector('script[data-leaflet-js]');
    if (existingScript) {
      existingScript.addEventListener('load', () => resolve(window.L), { once: true });
      existingScript.addEventListener('error', () => reject(new Error('Failed to load Leaflet library.')), { once: true });
      return;
    }

    const script = document.createElement('script');
    script.src = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js';
    script.async = true;
    script.setAttribute('data-leaflet-js', '1');
    script.onload = () => {
      if (window.L) resolve(window.L);
      else reject(new Error('Leaflet script loaded but window.L is unavailable.'));
    };
    script.onerror = () => reject(new Error('Check internet access to OpenStreetMap / unpkg.com.'));
    document.head.appendChild(script);
  });
}

async function initMap() {
  loading.value = true;
  loadError.value = '';
  try {
    const L = await loadLeaflet();
    if (!mapContainer.value) return;

    if (map) {
      map.remove();
      map = null;
      pickupMarker = null;
      destinationMarker = null;
      routeLine = null;
      driverMarkers.clear();
      lastRouteKey = '';
    }

    map = L.map(mapContainer.value, {
      zoomControl: false,
      scrollWheelZoom: false,
      doubleClickZoom: false,
      touchZoom: false,
      boxZoom: false,
      keyboard: false,
      dragging: true,
    }).setView(props.center, props.zoom);

    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 19,
      attribution: '&copy; OpenStreetMap contributors',
    }).addTo(map);

    map.on('click', (e) => {
      emit('select-location', {
        lat: Number(e.latlng.lat.toFixed(6)),
        lng: Number(e.latlng.lng.toFixed(6)),
      });
    });

    if (typeof ResizeObserver !== 'undefined' && mapContainer.value) {
      resizeObserver?.disconnect();
      resizeObserver = new ResizeObserver(() => {
        if (map) map.invalidateSize({ animate: false });
      });
      resizeObserver.observe(mapContainer.value);
    }

    loading.value = false;
    setTimeout(() => map?.invalidateSize({ animate: false }), 120);
    updateMarkers();
    updateDriverMarkers();
  } catch (err) {
    loading.value = false;
    loadError.value = err?.message || 'Unable to initialize map.';
  }
}

function createPinIcon(L, letter, bg, ringColor) {
  return L.divIcon({
    className: 'yeha-map-pin',
    html: `<div style="display:flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:9999px;background:${bg};color:#ffffff;font-weight:700;font-size:12px;border:2.5px solid #ffffff;box-shadow:0 2px 8px rgba(0,0,0,0.35),0 0 0 2px ${ringColor};">${letter}</div>`,
    iconSize: [28, 28],
    iconAnchor: [14, 14],
    tooltipAnchor: [0, -14],
  });
}

function hasValidCoords(point) {
  if (!point) return false;
  const lat = Number(point.lat);
  const lng = Number(point.lng);
  return Number.isFinite(lat) && Number.isFinite(lng) && (lat !== 0 || lng !== 0);
}

function updateMarkers() {
  if (!map || !window.L) return;
  const L = window.L;

  if (hasValidCoords(props.pickup)) {
    const lat = Number(props.pickup.lat);
    const lng = Number(props.pickup.lng);
    const tooltipText = `Pickup: ${escapeHtml(props.pickup.name || `${lat.toFixed(5)}, ${lng.toFixed(5)}`)}`;
    if (!pickupMarker) {
      const icon = createPinIcon(L, 'P', '#059669', 'rgba(5,150,105,0.28)');
      pickupMarker = L.marker([lat, lng], {
        icon,
        draggable: props.draggablePins,
        zIndexOffset: 600,
      }).addTo(map);
      pickupMarker.bindTooltip(tooltipText, { direction: 'top', offset: [0, -10] });
      pickupMarker.on('dragend', () => {
        const pos = pickupMarker.getLatLng();
        emit('move-pickup', {
          lat: Number(pos.lat.toFixed(6)),
          lng: Number(pos.lng.toFixed(6)),
        });
      });
    } else {
      pickupMarker.setLatLng([lat, lng]);
      pickupMarker.setTooltipContent(tooltipText);
      if (pickupMarker.dragging) {
        if (props.draggablePins) pickupMarker.dragging.enable();
        else pickupMarker.dragging.disable();
      }
    }
  } else if (pickupMarker) {
    map.removeLayer(pickupMarker);
    pickupMarker = null;
  }

  if (hasValidCoords(props.destination)) {
    const lat = Number(props.destination.lat);
    const lng = Number(props.destination.lng);
    const tooltipText = `Drop-off: ${escapeHtml(props.destination.name || `${lat.toFixed(5)}, ${lng.toFixed(5)}`)}`;
    if (!destinationMarker) {
      const icon = createPinIcon(L, 'D', '#dc2626', 'rgba(220,38,38,0.28)');
      destinationMarker = L.marker([lat, lng], {
        icon,
        draggable: props.draggablePins,
        zIndexOffset: 600,
      }).addTo(map);
      destinationMarker.bindTooltip(tooltipText, { direction: 'top', offset: [0, -10] });
      destinationMarker.on('dragend', () => {
        const pos = destinationMarker.getLatLng();
        emit('move-destination', {
          lat: Number(pos.lat.toFixed(6)),
          lng: Number(pos.lng.toFixed(6)),
        });
      });
    } else {
      destinationMarker.setLatLng([lat, lng]);
      destinationMarker.setTooltipContent(tooltipText);
      if (destinationMarker.dragging) {
        if (props.draggablePins) destinationMarker.dragging.enable();
        else destinationMarker.dragging.disable();
      }
    }
  } else if (destinationMarker) {
    map.removeLayer(destinationMarker);
    destinationMarker = null;
  }

  if (hasValidCoords(props.pickup) && hasValidCoords(props.destination)) {
    const hasPolyline = Array.isArray(props.routeCoords) && props.routeCoords.length >= 2;
    const latlngs = hasPolyline
      ? props.routeCoords
      : [
          [Number(props.pickup.lat), Number(props.pickup.lng)],
          [Number(props.destination.lat), Number(props.destination.lng)],
        ];

    const lineStyle = hasPolyline
      ? { color: '#059669', weight: 5, opacity: 0.9, dashArray: null }
      : { color: '#059669', weight: 4, opacity: 0.85, dashArray: '8, 8' };

    if (!routeLine) {
      routeLine = L.polyline(latlngs, lineStyle).addTo(map);
    } else {
      routeLine.setLatLngs(latlngs);
      routeLine.setStyle(lineStyle);
    }

    const nextKey = `${Number(props.pickup.lat).toFixed(4)},${Number(props.pickup.lng).toFixed(4)}|${Number(props.destination.lat).toFixed(4)},${Number(props.destination.lng).toFixed(4)}`;
    if (nextKey !== lastRouteKey) {
      lastRouteKey = nextKey;
      map.fitBounds(L.latLngBounds(latlngs), { padding: [48, 48], maxZoom: 16 });
    }
  } else {
    lastRouteKey = '';
    if (routeLine) {
      map.removeLayer(routeLine);
      routeLine = null;
    }
  }
}

function updateDriverMarkers() {
  if (!map || !window.L) return;
  const L = window.L;
  const nextIds = new Set();

  for (const d of props.drivers || []) {
    const lat = Number(d?.lat);
    const lng = Number(d?.lng);
    if (!Number.isFinite(lat) || !Number.isFinite(lng) || (lat === 0 && lng === 0)) continue;

    const id = String(d.id ?? `${lat},${lng}`);
    nextIds.add(id);

    const isOnTrip = Boolean(d.onTrip);
    const isSelected = props.selectedDriverId !== null && props.selectedDriverId !== '' && String(props.selectedDriverId) === id;
    const bg = isOnTrip ? '#d97706' : '#10b981';
    const outerRing = isSelected ? '0 0 0 4px #D4AF37' : isOnTrip ? '0 0 0 3px rgba(217,119,6,0.28)' : '0 0 0 3px rgba(16,185,129,0.28)';
    const size = isSelected ? 18 : 14;
    const label = escapeHtml(d.name || 'Driver');
    const plate = d.plateNumber ? ` · ${escapeHtml(d.plateNumber)}` : '';
    const statusText = isOnTrip ? 'On trip' : 'Online';
    const tooltipHtml = `<div style="font-size:11px;line-height:1.3;"><strong>${label}</strong>${plate}<br/><span style="color:${bg};font-weight:600;">${statusText}</span></div>`;

    const icon = L.divIcon({
      className: 'yeha-driver-pin',
      html: `<div style="width:${size}px;height:${size}px;border-radius:9999px;background:${bg};border:2px solid #ffffff;box-shadow:0 1px 5px rgba(0,0,0,0.4),${outerRing};cursor:pointer;"></div>`,
      iconSize: [size, size],
      iconAnchor: [size / 2, size / 2],
    });

    const existing = driverMarkers.get(id);
    if (!existing) {
      const marker = L.marker([lat, lng], {
        icon,
        zIndexOffset: isSelected ? 550 : 300,
      }).addTo(map);
      marker.bindTooltip(tooltipHtml, { direction: 'top', offset: [0, -8] });
      marker.on('click', (e) => {
        L.DomEvent.stopPropagation(e);
        emit('select-driver', d);
      });
      driverMarkers.set(id, marker);
    } else {
      existing.setLatLng([lat, lng]);
      existing.setIcon(icon);
      existing.setZIndexOffset(isSelected ? 550 : 300);
      existing.setTooltipContent(tooltipHtml);
      existing.off('click');
      existing.on('click', (e) => {
        L.DomEvent.stopPropagation(e);
        emit('select-driver', d);
      });
    }
  }

  for (const [id, marker] of driverMarkers.entries()) {
    if (!nextIds.has(id)) {
      map.removeLayer(marker);
      driverMarkers.delete(id);
    }
  }
}

function recenter() {
  if (!map) return;
  map.setView(props.center, props.zoom, { animate: true });
}

function fitRoute() {
  if (!map || !window.L) return;
  const L = window.L;
  const points = [];
  if (hasValidCoords(props.pickup)) points.push([Number(props.pickup.lat), Number(props.pickup.lng)]);
  if (hasValidCoords(props.destination)) points.push([Number(props.destination.lat), Number(props.destination.lng)]);
  if (points.length === 2) {
    map.fitBounds(L.latLngBounds(points), { padding: [48, 48], maxZoom: 16 });
  } else if (points.length === 1) {
    map.setView(points[0], 15, { animate: true });
  } else {
    recenter();
  }
}

function focusPoint(lat, lng, zoom = 15) {
  if (!map) return;
  const nLat = Number(lat);
  const nLng = Number(lng);
  if (!Number.isFinite(nLat) || !Number.isFinite(nLng)) return;
  map.setView([nLat, nLng], zoom, { animate: true });
}

defineExpose({ recenter, fitRoute, focusPoint });

onMounted(() => {
  initMap();
});

watch(
  () => [props.pickup, props.destination, props.routeCoords, props.draggablePins],
  () => updateMarkers(),
  { deep: true }
);

watch(
  () => [props.drivers, props.selectedDriverId],
  () => updateDriverMarkers(),
  { deep: true }
);

onUnmounted(() => {
  resizeObserver?.disconnect();
  if (map) {
    map.remove();
    map = null;
  }
});
</script>

<style scoped>
.leaflet-picking-cursor {
  cursor: crosshair !important;
}
</style>
