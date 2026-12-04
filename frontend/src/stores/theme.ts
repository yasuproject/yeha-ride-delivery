import { defineStore } from 'pinia';
import { ref } from 'vue';

export const useThemeStore = defineStore('theme', () => {
  const saved = typeof window !== 'undefined' ? window.sessionStorage.getItem('yeha_theme') : null;
  const isDark = ref<boolean>(saved === 'dark');

  function applyTheme(): void {
    if (typeof document !== 'undefined') {
      document.documentElement.classList.toggle('dark', isDark.value);
    }
  }

  function toggleTheme(): void {
    isDark.value = !isDark.value;
    if (typeof window !== 'undefined') {
      window.sessionStorage.setItem('yeha_theme', isDark.value ? 'dark' : 'light');
    }
    applyTheme();
  }

  function setDark(dark: boolean): void {
    isDark.value = dark;
    if (typeof window !== 'undefined') {
      window.sessionStorage.setItem('yeha_theme', dark ? 'dark' : 'light');
    }
    applyTheme();
  }

  applyTheme();

  return { isDark, toggleTheme, setDark, applyTheme };
});
