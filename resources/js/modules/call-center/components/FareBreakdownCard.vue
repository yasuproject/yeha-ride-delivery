<script setup>
import { computed, ref } from 'vue';
import { Calculator, ChevronDown, ChevronUp, Clock, Route, Sparkles } from 'lucide-vue-next';
import { formatCurrency } from '@/utils/formatters';

const props = defineProps({
  route: { type: Object, default: null }, // { distanceKm, durationMin, source, approximate, warning? }
  fare: { type: Object, default: null }, // FareCalculator::breakdown shape
  loading: { type: Boolean, default: false },
  currency: { type: String, default: 'ETB' },
});

const showFormula = ref(true);

const minimumApplied = computed(() => {
  if (!props.fare) return false;
  return Number(props.fare.minimumFare || 0) > Number(props.fare.subtotal || 0);
});

const isRoadRoute = computed(() => props.route?.source === 'osrm');
</script>

<template>
  <div
    class="rounded-xl border transition-colors"
    :class="fare && !loading
      ? 'border-amber-400/70 bg-amber-50/40 dark:border-amber-500/40 dark:bg-amber-500/5'
      : 'border-neutral-200 bg-neutral-50/70 dark:border-neutral-800 dark:bg-neutral-950/60'"
  >
    <!-- Loading skeleton -->
    <div v-if="loading" class="space-y-3 p-4" role="status" aria-busy="true" aria-label="Calculating distance and fare">
      <div class="grid grid-cols-3 gap-2">
        <div class="h-12 animate-pulse rounded-lg bg-neutral-200 dark:bg-neutral-800" />
        <div class="h-12 animate-pulse rounded-lg bg-neutral-200 dark:bg-neutral-800" />
        <div class="h-12 animate-pulse rounded-lg bg-neutral-200 dark:bg-neutral-800" />
      </div>
      <div class="h-3 w-2/3 animate-pulse rounded bg-neutral-200 dark:bg-neutral-800" />
    </div>

    <!-- Empty state -->
    <div v-else-if="!route || !fare" class="flex items-center gap-3 p-4 text-xs text-neutral-600 dark:text-neutral-400">
      <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-neutral-200 bg-white dark:border-neutral-800 dark:bg-neutral-900">
        <Calculator class="h-4 w-4 text-neutral-500" />
      </div>
      <div>
        <p class="font-semibold text-neutral-800 dark:text-neutral-200">Distance &amp; Fare Calculator</p>
        <p class="mt-0.5">Select both pickup and drop-off locations to calculate route distance, ETA, and price breakdown.</p>
      </div>
    </div>

    <!-- Active calculation -->
    <div v-else class="p-4">
      <div class="grid grid-cols-3 gap-2">
        <div class="rounded-lg border border-neutral-200/80 bg-white px-2.5 py-2 dark:border-neutral-800 dark:bg-neutral-900">
          <div class="flex items-center gap-1 text-[10px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">
            <Route class="h-3 w-3" />
            <span>Distance</span>
          </div>
          <div class="mt-0.5 font-mono text-sm font-bold text-neutral-950 dark:text-white tabular-nums">
            {{ Number(route.distanceKm).toFixed(2) }} <span class="text-[11px] font-medium text-neutral-500">km</span>
          </div>
        </div>

        <div class="rounded-lg border border-neutral-200/80 bg-white px-2.5 py-2 dark:border-neutral-800 dark:bg-neutral-900">
          <div class="flex items-center gap-1 text-[10px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">
            <Clock class="h-3 w-3" />
            <span>ETA</span>
          </div>
          <div class="mt-0.5 font-mono text-sm font-bold text-neutral-950 dark:text-white tabular-nums">
            {{ Math.round(Number(route.durationMin)) }} <span class="text-[11px] font-medium text-neutral-500">min</span>
          </div>
        </div>

        <div class="rounded-lg border border-amber-400/80 bg-neutral-950 px-2.5 py-2 text-white dark:border-amber-400 dark:bg-amber-400 dark:text-neutral-950">
          <div class="flex items-center gap-1 text-[10px] font-semibold uppercase tracking-wide text-amber-300 dark:text-neutral-900">
            <Sparkles class="h-3 w-3" />
            <span>Price</span>
          </div>
          <div class="mt-0.5 font-mono text-sm font-bold tabular-nums">
            {{ formatCurrency(fare.fareAmount, fare.currency || currency) }}
          </div>
        </div>
      </div>

      <!-- Source & expand toggle -->
      <div class="mt-3 flex items-center justify-between gap-2 text-[11px]">
        <span
          class="inline-flex items-center gap-1 font-medium"
          :class="isRoadRoute ? 'text-emerald-700 dark:text-emerald-400' : 'text-amber-700 dark:text-amber-300'"
        >
          <span
            class="h-1.5 w-1.5 rounded-full"
            :class="isRoadRoute ? 'bg-emerald-600' : 'bg-amber-500'"
            aria-hidden="true"
          />
          {{ isRoadRoute ? 'OSRM road route' : 'Estimated road distance' }}
        </span>

        <button
          type="button"
          class="inline-flex items-center gap-1 font-semibold text-neutral-700 hover:text-neutral-950 dark:text-neutral-300 dark:hover:text-white"
          @click="showFormula = !showFormula"
        >
          <span>{{ showFormula ? 'Hide calculation' : 'Show calculation' }}</span>
          <ChevronUp v-if="showFormula" class="h-3.5 w-3.5" />
          <ChevronDown v-else class="h-3.5 w-3.5" />
        </button>
      </div>

      <!-- Detailed breakdown -->
      <dl
        v-if="showFormula"
        class="mt-2.5 space-y-1.5 border-t border-neutral-200/80 pt-2.5 text-xs dark:border-neutral-800"
      >
        <div class="flex items-center justify-between">
          <dt class="text-neutral-600 dark:text-neutral-400">Base fare</dt>
          <dd class="font-mono font-medium text-neutral-900 dark:text-neutral-100 tabular-nums">
            {{ formatCurrency(fare.baseFare, fare.currency || currency) }}
          </dd>
        </div>

        <div class="flex items-center justify-between">
          <dt class="text-neutral-600 dark:text-neutral-400">
            Distance ({{ Number(fare.distanceKm).toFixed(2) }} km × {{ Number(fare.perKm).toFixed(0) }})
          </dt>
          <dd class="font-mono font-medium text-neutral-900 dark:text-neutral-100 tabular-nums">
            {{ formatCurrency(fare.distanceFare, fare.currency || currency) }}
          </dd>
        </div>

        <div class="flex items-center justify-between">
          <dt class="text-neutral-600 dark:text-neutral-400">
            Time ({{ Math.round(Number(fare.durationMin)) }} min × {{ Number(fare.perMinute).toFixed(0) }})
          </dt>
          <dd class="font-mono font-medium text-neutral-900 dark:text-neutral-100 tabular-nums">
            {{ formatCurrency(fare.timeFare, fare.currency || currency) }}
          </dd>
        </div>

        <div v-if="minimumApplied" class="flex items-center justify-between text-amber-800 dark:text-amber-300">
          <dt class="font-medium">Minimum fare applied</dt>
          <dd class="font-mono font-semibold tabular-nums">
            {{ formatCurrency(fare.minimumFare, fare.currency || currency) }}
          </dd>
        </div>

        <div class="flex items-center justify-between border-t border-dashed border-neutral-300 pt-1.5 font-bold text-neutral-950 dark:border-neutral-700 dark:text-white">
          <dt>Total Estimated Fare</dt>
          <dd class="font-mono tabular-nums">
            {{ formatCurrency(fare.fareAmount, fare.currency || currency) }}
          </dd>
        </div>

        <div class="flex items-center justify-between pt-0.5 text-[11px] text-neutral-500 dark:text-neutral-400">
          <dt>Driver earns ({{ (100 - Number(fare.commissionPercent || 0)).toFixed(0) }}%)</dt>
          <dd class="font-mono tabular-nums">
            {{ formatCurrency(fare.driverEarnings, fare.currency || currency) }}
          </dd>
        </div>

        <div class="flex items-center justify-between text-[11px] text-neutral-500 dark:text-neutral-400">
          <dt>Company commission ({{ Number(fare.commissionPercent || 0).toFixed(0) }}%)</dt>
          <dd class="font-mono tabular-nums">
            {{ formatCurrency(fare.commissionAmount, fare.currency || currency) }}
          </dd>
        </div>
      </dl>
    </div>
  </div>
</template>
