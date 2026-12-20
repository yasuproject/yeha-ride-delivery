<template>
  <div class="p-4 md:p-6 space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h1 class="text-2xl font-black text-neutral-900 dark:text-white">SOS Alerts</h1>
        <p class="text-sm text-neutral-500">Realtime emergency alerts from drivers. Stored in database.</p>
      </div>
      <div class="flex items-center gap-2">
        <select v-model="status" @change="loadAlerts" class="px-3 py-2 rounded-xl border border-neutral-200 dark:border-neutral-700 bg-white dark:bg-neutral-900 text-sm font-semibold">
          <option value="all">All</option>
          <option value="open">Open</option>
          <option value="acknowledged">Acknowledged</option>
          <option value="resolved">Resolved</option>
        </select>
        <button @click="loadAlerts" class="px-3 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-bold">Refresh</button>
      </div>
    </div>

    <div v-if="error" class="rounded-xl border border-red-200 bg-red-50 text-red-700 px-4 py-3 text-sm">{{ error }}</div>

    <div class="grid gap-3">
      <div v-for="alert in alerts" :key="alert.id" class="rounded-2xl border p-4 shadow-sm"
           :class="alert.status === 'open' ? 'border-red-300 bg-red-50/60 dark:bg-red-950/10 dark:border-red-900' : alert.status === 'acknowledged' ? 'border-amber-300 bg-amber-50/60 dark:bg-amber-950/10 dark:border-amber-900' : 'border-emerald-200 bg-white dark:bg-neutral-900 dark:border-neutral-800'">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div class="min-w-0">
            <div class="flex items-center gap-2 flex-wrap">
              <span class="text-xs font-black uppercase tracking-wider px-2 py-1 rounded-full"
                    :class="alert.status === 'open' ? 'bg-red-600 text-white' : alert.status === 'acknowledged' ? 'bg-amber-500 text-white' : 'bg-emerald-600 text-white'">
                {{ alert.status }}
              </span>
              <span class="font-black text-neutral-900 dark:text-white">{{ alert.driverName || 'Driver' }}</span>
              <span v-if="alert.driverPhone" class="text-sm text-neutral-500 font-mono">{{ alert.driverPhone }}</span>
              <span v-if="alert.plate" class="text-xs font-mono px-1.5 py-0.5 rounded bg-neutral-100 dark:bg-neutral-800 text-neutral-600 dark:text-neutral-300">{{ alert.plate }}</span>
            </div>
            <div class="text-sm text-neutral-600 dark:text-neutral-300 mt-2">{{ alert.message || 'SOS alert from driver' }}</div>
            <div class="text-xs text-neutral-500 mt-2 flex flex-wrap gap-x-3 gap-y-1">
              <span>Time: {{ formatTime(alert.createdAt) }}</span>
              <span v-if="alert.rideId">Ride: <span class="font-mono">{{ alert.rideId }}</span></span>
              <span v-if="alert.lat != null && alert.lng != null">Location: <span class="font-mono">{{ Number(alert.lat).toFixed(5) }}, {{ Number(alert.lng).toFixed(5) }}</span></span>
            </div>
          </div>
          <div class="flex items-center gap-2 flex-wrap">
            <a v-if="alert.lat != null && alert.lng != null" :href="`https://www.google.com/maps?q=${alert.lat},${alert.lng}`" target="_blank" rel="noopener"
               class="px-3 py-2 rounded-xl border border-neutral-300 dark:border-neutral-700 text-sm font-bold hover:border-emerald-400">Open map</a>
            <button v-if="alert.status === 'open'" @click="setStatus(alert, 'acknowledged')" class="px-3 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-sm font-bold">Acknowledge</button>
            <button v-if="alert.status !== 'resolved'" @click="setStatus(alert, 'resolved')" class="px-3 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-bold">Resolve</button>
          </div>
        </div>
      </div>

      <div v-if="!loading && !alerts.length" class="rounded-2xl border border-dashed border-neutral-300 dark:border-neutral-700 p-10 text-center text-neutral-500">
        No SOS alerts found.
      </div>
    </div>
  </div>
</template>

<script setup>
import { onMounted, onUnmounted, ref } from 'vue';
import { httpClient } from '@/services/api';
import { realtimeService } from '@/services/realtime';

const alerts = ref([]);
const loading = ref(false);
const error = ref('');
const status = ref('all');
let timer = null;
let off = null;

const formatTime = (v) => {
  if (!v) return '-';
  try { return new Date(v).toLocaleString(); } catch { return v; }
};

const loadAlerts = async () => {
  loading.value = true;
  error.value = '';
  try {
    const res = await httpClient.get('/sos-alerts', { params: { status: status.value } });
    alerts.value = res.data?.data || [];
  } catch (e) {
    error.value = e.response?.data?.message || 'Could not load SOS alerts.';
  } finally {
    loading.value = false;
  }
};

const setStatus = async (alert, next) => {
  try {
    await httpClient.patch(`/sos-alerts/${alert.id}`, { status: next });
    await loadAlerts();
  } catch (e) {
    error.value = e.response?.data?.message || 'Could not update SOS alert.';
  }
};

onMounted(async () => {
  await loadAlerts();
  timer = setInterval(loadAlerts, 10000); // fallback polling
  off = realtimeService.on('dispatch:update', (evt) => {
    if (String(evt?.name || '').startsWith('sos.')) loadAlerts();
  });
});

onUnmounted(() => {
  if (timer) clearInterval(timer);
  if (typeof off === 'function') off();
});
</script>
