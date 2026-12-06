import { defineStore } from 'pinia';
import { ref } from 'vue';

export const useToastStore = defineStore('toast', () => {
  const items = ref([]);

  function push(toast, durationMs = 3800) {
    const id = `toast_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`;
    items.value.push({ ...toast, id });
    if (durationMs > 0) {
      setTimeout(() => remove(id), durationMs);
    }
  }

  function remove(id) {
    items.value = items.value.filter((t) => t.id !== id);
  }

  return { items, push, remove };
});

