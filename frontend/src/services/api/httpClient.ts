import axios, { AxiosError, type InternalAxiosRequestConfig } from 'axios';
import { appEnv } from '@/config/env';
import type { ApiErrorPayload } from '@/types';

let authTokenProvider: () => string | null = () => null;
let tenantIdProvider: () => string | null = () => null;
let onUnauthorizedHandler: () => void = () => {};

export function registerHttpContext(options: {
  getToken: () => string | null;
  getTenantId: () => string | null;
  onUnauthorized: () => void;
}): void {
  authTokenProvider = options.getToken;
  tenantIdProvider = options.getTenantId;
  onUnauthorizedHandler = options.onUnauthorized;
}

export const httpClient = axios.create({
  baseURL: appEnv.apiBaseUrl,
  timeout: 15000,
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
  },
});

httpClient.interceptors.request.use((config: InternalAxiosRequestConfig) => {
  const token = authTokenProvider();
  const tenantId = tenantIdProvider();
  if (token) {
    config.headers.Authorization = `Bearer ${token}`;
  }
  if (tenantId) {
    config.headers['X-Tenant-ID'] = tenantId;
  }
  return config;
});

httpClient.interceptors.response.use(
  (response) => response,
  (error: AxiosError<{ message?: string; errors?: Record<string, string[]> }>) => {
    const status = error.response?.status || 500;
    const url = error.config?.url ?? '';
    // A failed login also returns 401. Only treat a 401 on an authenticated
    // request as an expired session, otherwise the login screen shows both
    // "session expired" and "invalid credentials" at once.
    const isAuthRequest = url.includes('/auth/');
    if (status === 401 && !isAuthRequest && authTokenProvider()) {
      onUnauthorizedHandler();
    }
    const normalized: ApiErrorPayload = {
      status,
      message: error.response?.data?.message || error.message || 'Network request failed',
      errors: error.response?.data?.errors,
    };
    return Promise.reject(normalized);
  }
);
