import { appEnv } from '@/config/env';
import { httpClient } from '@/services/api';
import { mockUsers } from '@/services/mockDatabase';

export const authService = {
  async login(payload) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post('/auth/login', payload);
      return data;
    }

    await new Promise((r) => setTimeout(r, 320));
    const normalizedId = payload.identifier.trim().toLowerCase();
    const user = mockUsers.find(
      (u) =>
        u.email.toLowerCase() === normalizedId ||
        u.phone.replace(/\s+/g, '') === payload.identifier.replace(/\s+/g, '')
    );

    if (!user || payload.password.trim().length < 4) {
      throw { status: 401, message: 'invalid_credentials' };
    }

    if (user.status === 'locked') {
      throw { status: 403, message: 'account_locked' };
    }

    return {
      token: `mock-sanctum-token-${user.id}-${Date.now()}`,
      user,
    };
  },

  async loginWithDemoRole(role) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post('/auth/demo-role', { role });
      return data;
    }
    if (appEnv.apiMode !== 'mock') {
      throw { status: 403, message: 'Demo role switching is disabled in production API mode.' };
    }
    const user = mockUsers.find((u) => u.role === role) || mockUsers[1];
    return {
      token: `mock-sanctum-token-${user.id}-${Date.now()}`,
      user,
    };
  },

  async me() {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get('/auth/me');
      return data;
    }
    return mockUsers[1];
  },

  async logout() {
    if (appEnv.apiMode === 'laravel') {
      await httpClient.post('/auth/logout');
    }
  },

  async requestPasswordReset(identifier) {
    if (appEnv.apiMode === 'laravel') {
      await httpClient.post('/auth/forgot-password', { identifier });
      return;
    }
    await new Promise((r) => setTimeout(r, 250));
  },

  async requestOtp(phone) {
    if (appEnv.apiMode === 'laravel') {
      await httpClient.post('/auth/otp/request', { phone });
      return;
    }
    await new Promise((r) => setTimeout(r, 250));
  },
};
