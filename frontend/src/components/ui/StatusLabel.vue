<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{
  status: string;
}>();

const { t } = useI18n();

const toneClass = computed(() => {
  switch (props.status) {
    case 'active':
    case 'online':
    case 'approved':
    case 'completed':
    case 'delivered':
    case 'resolved':
    case 'paid':
    case 'verified':
      return 'text-emerald-800 dark:text-emerald-300';
    case 'busy':
    case 'in_progress':
    case 'in_transit':
    case 'driver_assigned':
    case 'accepted':
    case 'driver_arriving':
    case 'arrived':
    case 'assigned':
    case 'picked_up':
      return 'text-amber-800 dark:text-amber-300';
    case 'pending':
    case 'searching':
    case 'open':
      return 'text-neutral-900 dark:text-neutral-100';
    case 'suspended':
    case 'rejected':
    case 'cancelled':
    case 'failed':
    case 'expired':
      return 'text-red-800 dark:text-red-300';
    default:
      return 'text-neutral-800 dark:text-neutral-200';
  }
});

const dotClass = computed(() => {
  switch (props.status) {
    case 'active':
    case 'online':
    case 'approved':
    case 'completed':
    case 'delivered':
    case 'resolved':
    case 'paid':
    case 'verified':
      return 'bg-emerald-600 dark:bg-emerald-400';
    case 'busy':
    case 'in_progress':
    case 'in_transit':
    case 'driver_assigned':
    case 'accepted':
    case 'driver_arriving':
    case 'arrived':
    case 'assigned':
    case 'picked_up':
      return 'bg-amber-600 dark:bg-amber-400';
    case 'suspended':
    case 'rejected':
    case 'cancelled':
    case 'failed':
    case 'expired':
      return 'bg-red-600 dark:bg-red-400';
    default:
      return 'bg-neutral-400 dark:bg-neutral-500';
  }
});

const label = computed(() => {
  const key = `statuses.${props.status}`;
  const translated = t(key);
  return translated === key ? props.status.replace(/_/g, ' ') : translated;
});
</script>

<template>
  <span class="inline-flex items-center gap-1.5 text-xs font-medium whitespace-nowrap" :class="toneClass">
    <span class="h-1.5 w-1.5 rounded-full shrink-0" :class="dotClass" aria-hidden="true" />
    <span>{{ label }}</span>
  </span>
</template>
