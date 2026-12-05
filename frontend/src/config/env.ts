import type { LanguageCode } from '@/types';

/**
 * Public runtime configuration.
 *
 * Vite only exposes variables prefixed with VITE_. The API base defaults to
 * the same-origin path so production bundles never contain a loopback URL.
 * During local development Vite proxies /api and /sanctum to Laravel
 * (see VITE_DEV_API_TARGET in vite.config.ts).
 */
export const appEnv = {
  apiBaseUrl: (import.meta.env.VITE_API_BASE_URL || '/api/v1').replace(/\/+$/, ''),
  apiMode: (import.meta.env.VITE_API_MODE || 'laravel') as 'mock' | 'laravel',
  defaultLanguage: (import.meta.env.VITE_DEFAULT_LANGUAGE || 'en') as LanguageCode,
  googleMapsApiKey: import.meta.env.VITE_GOOGLE_MAPS_API_KEY || '',
  googleMapsMapId: import.meta.env.VITE_GOOGLE_MAPS_MAP_ID || 'DEMO_MAP_ID',
  ablyPublicKey: import.meta.env.VITE_ABLY_PUBLIC_KEY || '',
};
