import { appEnv } from '@/config/env';
import { httpClient } from '@/services/api';
import { mockDrivers } from '@/services/mockDatabase';

const driversState = structuredClone(mockDrivers);

export const driverService = {
  async list(companyId) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get('/drivers');
      return data.data;
    }
    return structuredClone(driversState.filter((d) => d.companyId === companyId));
  },

  async listAllPlatform() {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get('/drivers?scope=platform');
      return data.data;
    }
    return structuredClone(driversState);
  },

  async create(companyId, payload) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post('/drivers', payload);
      return data;
    }
    const created = {
      ...payload,
      id: `drv_${Date.now()}`,
      companyId,
      rating: 5.0,
      totalRides: 0,
      earningsToday: 0,
      walletBalance: 0,
      complaintsCount: 0,
      joinedAt: new Date().toISOString().slice(0, 10),
    };
    driversState.unshift(created);
    return structuredClone(created);
  },

  async updateVerification(id, verificationStatus) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch(`/drivers/${id}/verification`, { verificationStatus });
      return data;
    }
    const idx = driversState.findIndex((d) => d.id === id);
    if (idx === -1) throw { status: 404, message: 'Driver not found' };
    driversState[idx].verificationStatus = verificationStatus;
    if (verificationStatus === 'suspended' || verificationStatus === 'rejected') {
      driversState[idx].availability = 'offline';
    }
    return structuredClone(driversState[idx]);
  },

  async updateAvailability(id, availability) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch(`/drivers/${id}/availability`, { availability });
      return data;
    }
    const idx = driversState.findIndex((d) => d.id === id);
    if (idx === -1) throw { status: 404, message: 'Driver not found' };
    driversState[idx].availability = availability;
    driversState[idx].lastLocationAt = new Date().toISOString();
    return structuredClone(driversState[idx]);
  },
};
