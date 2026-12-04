import { createI18n } from 'vue-i18n';
import en from '@/locales/en.json';
import am from '@/locales/am.json';
import ti from '@/locales/ti.json';
import { appEnv } from '@/config/env';
import type { LanguageCode } from '@/types';

const savedLocale = (typeof window !== 'undefined'
  ? (window.sessionStorage.getItem('yeha_locale') as LanguageCode | null)
  : null) || appEnv.defaultLanguage;

export const i18n = createI18n({
  legacy: false,
  locale: savedLocale,
  fallbackLocale: 'en',
  messages: {
    en,
    am,
    ti,
  },
});

export function setAppLocale(locale: LanguageCode): void {
  i18n.global.locale.value = locale;
  if (typeof document !== 'undefined') {
    document.documentElement.lang = locale;
    // Prepared for future RTL languages while keeping Ethiopic/Latin LTR
    document.documentElement.dir = 'ltr';
  }
  if (typeof window !== 'undefined') {
    window.sessionStorage.setItem('yeha_locale', locale);
  }
}
