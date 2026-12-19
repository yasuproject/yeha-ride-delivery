<template>
  <div class="relative w-full h-full min-h-[300px] rounded-lg overflow-hidden border border-slate-200 dark:border-slate-700 bg-slate-100 dark:bg-slate-900">
    <div ref="mapContainer" class="w-full h-full"></div>

    <!-- Loading overlay -->
    <div v-if="loading" class="absolute inset-0 bg-white/70 dark:bg-slate-900/70 backdrop-blur-sm flex items-center justify-center z-[1000]">
      <div class="flex items-center space-x-2 text-emerald-600 dark:text-emerald-400">
        <svg class="animate-spin h-5 w-5" viewBox="0 0 24 24" fill="none">
          <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
          <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
        </svg>
        <span class="text-xs font-medium">Loading OpenStreetMap (Mekelle)...</span>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted, watch, onUnmounted } from 'vue';

const props = defineProps({
  pickup: { type: Object, default: null }, // { lat, lng }
  destination: { type: Object, default: null }, // { lat, lng }
  drivers: { type: Array, default: () => [] }, // [{ id, name, lat, lng, onTrip, online }]
  center: { type: Array, default: () => [13.4967, 39.4792] }, // Mekelle by default
  zoom: { type: Number, default: 13 },
});

const emit = defineEmits(['select-location']);

const mapContainer = ref(null);
const loading = ref(true);
let map = null;
let pickupMarker = null;
let destinationMarker = null;
let routeLine = null;
let driverMarkers = new Map();

function loadLeaflet() {
  return new Promise((resolve) => {
    if (window.L) {
      resolve(window.L);
      return;
    }

    // Load CSS
    const link = document.createElement('link');
    link.rel = 'stylesheet';
    link.href = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';
    document.head.appendChild(link);

    // Load JS
    const script = document.createElement('script');
    script.src = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js';
    script.onload = () => resolve(window.L);
    document.head.appendChild(script);
  });
}

onMounted(async () => {
  const L = await loadLeaflet();
  loading.value = false;

  map = L.map(mapContainer.value).setView(props.center, props.zoom);

  // OpenStreetMap Tile Layer
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '&copy; OpenStreetMap contributors | Mekelle',
  }).addTo(map);

  map.on('click', (e) => {
    emit('select-location', { lat: e.latlng.lat, lng: e.latlng.lng });
  });

  updateMarkers();
  updateDriverMarkers();
});

function updateMarkers() {
  if (!map || !window.L) return;
  const L = window.L;

  // Pickup marker (Emerald)
  if (props.pickup && props.pickup.lat && props.pickup.lng) {
    if (!pickupMarker) {
      const icon = L.divIcon({
        className: 'custom-div-icon',
        html: `<div style="background-color: #10b981; width: 14px; height: 14px; border-radius: 50%; border: 2px solid white; box-shadow: 0 0 4px rgba(0,0,0,0.4);"></div>`,
        iconSize: [14, 14],
        iconAnchor: [7, 7]
      });
      pickupMarker = L.marker([props.pickup.lat, props.pickup.lng], { icon }).addTo(map);
    } else {
      pickupMarker.setLatLng([props.pickup.lat, props.pickup.lng]);
    }
  } else if (pickupMarker) {
    map.removeLayer(pickupMarker);
    pickupMarker = null;
  }

  // Destination marker (Red)
  if (props.destination && props.destination.lat && props.destination.lng) {
    if (!destinationMarker) {
      const icon = L.divIcon({
        className: 'custom-div-icon',
        html: `<div style="background-color: #ef4444; width: 14px; height: 14px; border-radius: 50%; border: 2px solid white; box-shadow: 0 0 4px rgba(0,0,0,0.4);"></div>`,
        iconSize: [14, 14],
        iconAnchor: [7, 7]
      });
      destinationMarker = L.marker([props.destination.lat, props.destination.lng], { icon }).addTo(map);
    } else {
      destinationMarker.setLatLng([props.destination.lat, props.destination.lng]);
    }
  } else if (destinationMarker) {
    map.removeLayer(destinationMarker);
    destinationMarker = null;
  }

  // Route line
  if (props.pickup?.lat && props.destination?.lat) {
    const latlngs = [
      [props.pickup.lat, props.pickup.lng],
      [props.destination.lat, props.destination.lng]
    ];

    if (!routeLine) {
      routeLine = L.polyline(latlngs, { color: '#059669', weight: 4, opacity: 0.8, dashArray: '8, 8' }).addTo(map);
    } else {
      routeLine.setLatLngs(latlngs);
    }

    map.fitBounds(L.latLngBounds(latlngs), { padding: [40, 40] });
  } else if (routeLine) {
    map.removeLayer(routeLine);
    routeLine = null;
  }
}

function updateDriverMarkers() {
  if (!map || !window.L) return;
  const L = window.L;
  const nextIds = new Set();

  for (const d of (props.drivers || [])) {
    const lat = Number(d?.lat);
    const lng = Number(d?.lng);
    if (!Number.isFinite(lat) || !Number.isFinite(lng)) continue;
    const id = String(d.id ?? `${lat},${lng}`);
    nextIds.add(id);
    const isOnTrip = !!d.onTrip;
    const color = isOnTrip ? '#f59e0b' : '#10b981';
    const label = (d.name || 'Driver').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    const html = `<div style="display:flex;align-items:center;gap:4px;transform:translate(-50%,-50%);">
      <div style="background:${color};width:12px;height:12px;border-radius:50%;border:2px solid white;box-shadow:0 0 4px rgba(0,0,0,.35);"></div>
    </div>`;
    const icon = L.divIcon({ className: 'driver-pin', html, iconSize: [12, 12], iconAnchor: [6, 6] });
    const existing = driverMarkers.get(id);
    if (!existing) {
      const marker = L.marker([lat, lng], { icon }).addTo(map);
      marker.bindTooltip(`${label}${isOnTrip ? ' (On trip)' : ' (Online)'}`, { direction: 'top', offset: [0, -6] });
      driverMarkers.set(id, marker);
    } else {
      existing.setLatLng([lat, lng]);
      existing.setIcon(icon);
      existing.setTooltipContent(`${label}${isOnTrip ? ' (On trip)' : ' (Online)'}`);
    }
  }

  for (const [id, marker] of driverMarkers.entries()) {
    if (!nextIds.has(id)) {
      map.removeLayer(marker);
      driverMarkers.delete(id);
    }
  }
}

watch(() => [props.pickup, props.destination], () => {
  updateMarkers();
}, { deep: true });

watch(() => props.drivers, () => {
  updateDriverMarkers();
}, { deep: true });

onUnmounted(() => {
  if (map) {
    map.remove();
  }
});
</script>
