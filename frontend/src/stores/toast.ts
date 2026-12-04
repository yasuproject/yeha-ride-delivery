import { defineStore } from 'pinia';
import { ref } from 'vue';

export interface ToastItem {
  id: string;
  title: string;
  description?: string;
  variant: 'success' | 'error' | 'warning' | 'info';
}

export const useToastStore = defineStore('toast', () => {
  const items = ref<ToastItem[]>([]);

  function push(toast: Omit<ToastItem, 'id'>, durationMs = 3800): void {
    const id = `toast_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`;
    items.value.push({ ...toast, id });
    if (durationMs > 0) {
      setTimeout(() => remove(id), durationMs);
    }
  }

  function remove(id: string): void {
    items.value = items.value.filter((t) => t.id !== id);
  }

  return { items, push, remove };
});
