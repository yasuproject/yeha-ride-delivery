import type { LanguageCode } from '@/types';

/**
 * Public runtime configuration.
 *
 * No frontend .env file is needed: the API base defaults to the same-origin
 * path ("/api/v1") and the API mode defaults to "laravel", so a single domain
 * serves both the SPA and the API. Optional services can still be configured
 * at build time with real VITE_* environment variables (no file required).
 *
 * During local development Vite proxies /api and /sanctum to Laravel
 * (see the proxy target in vite.config.ts).
 */
export const appEnv = {
  apiBaseUrl: (import.meta.env.VITE_API_BASE_URL || '/api/v1').replace(/\/+$/, ''),
  apiMode: (import.meta.env.VITE_API_MODE || 'laravel') as 'mock' | 'laravel',
  defaultLanguage: (import.meta.env.VITE_DEFAULT_LANGUAGE || 'en') as LanguageCode,
  googleMapsApiKey: import.meta.env.VITE_GOOGLE_MAPS_API_KEY || '',
  googleMapsMapId: import.meta.env.VITE_GOOGLE_MAPS_MAP_ID || 'DEMO_MAP_ID',
  ablyPublicKey: import.meta.env.VITE_ABLY_PUBLIC_KEY || '',
};
