<script setup>
defineProps({
  label: String,
  value: [String, Number],
  detail: { type: String, default: undefined },
  accent: { type: Boolean, default: false },
});
</script>

<template>
  <div
    class="rounded-xl border border-neutral-200 bg-white p-5 transition-colors dark:border-neutral-800 dark:bg-neutral-900"
  >
    <div class="flex items-start justify-between gap-3">
      <div class="text-xs font-semibold text-neutral-700 dark:text-neutral-200">
        {{ label }}
      </div>
      <slot name="icon" />
    </div>
    <div
      class="mt-2.5 font-display text-2xl font-bold tracking-tight tabular-nums"
      :class="accent ? 'text-amber-800 dark:text-amber-300' : 'text-neutral-950 dark:text-white'"
    >
      {{ value }}
    </div>
    <div v-if="detail" class="mt-1.5 text-xs font-medium text-neutral-700 dark:text-neutral-300 tabular-nums">
      {{ detail }}
    </div>
  </div>
</template>
