<script setup>
import { Construction } from 'lucide-vue-next';
</script>

<template>
  <div class="flex min-h-[70vh] items-center justify-center p-6">
    <div class="max-w-lg rounded-2xl border border-neutral-200 bg-white p-10 text-center shadow-sm dark:border-neutral-800 dark:bg-neutral-900">
      <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-amber-100 text-amber-700 dark:bg-amber-950 dark:text-amber-300">
        <Construction class="h-7 w-7" />
      </div>
      <p class="mt-6 text-xs font-bold uppercase tracking-[0.2em] text-amber-700 dark:text-amber-300">Dispatch center</p>
      <h1 class="mt-2 font-display text-2xl font-bold text-neutral-950 dark:text-white">Coming soon</h1>
      <p class="mt-3 text-sm leading-6 text-neutral-600 dark:text-neutral-300">
        The telephone dispatch center is temporarily unavailable while we prepare the next version.
      </p>
    </div>
  </div>
</template>
