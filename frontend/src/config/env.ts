import type { LanguageCode } from '@/types';

export const appEnv = {
  apiBaseUrl: import.meta.env.VITE_API_BASE_URL || 'http://localhost:8000/api/v1',
  apiMode: (import.meta.env.VITE_API_MODE || 'mock') as 'mock' | 'laravel',
  defaultLanguage: (import.meta.env.VITE_DEFAULT_LANGUAGE || 'en') as LanguageCode,
  googleMapsApiKey: import.meta.env.VITE_GOOGLE_MAPS_API_KEY || '',
  googleMapsMapId: import.meta.env.VITE_GOOGLE_MAPS_MAP_ID || 'DEMO_MAP_ID',
  ablyPublicKey: import.meta.env.VITE_ABLY_PUBLIC_KEY || '',
};
