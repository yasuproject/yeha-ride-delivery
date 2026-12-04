import { appEnv } from '@/config/env';
import { httpClient } from '@/services/api/httpClient';
import { mockDrivers } from '@/services/api/mockDatabase';
import type { Driver, DriverAvailability, VerificationStatus } from '@/types';

const driversState: Driver[] = structuredClone(mockDrivers);

export const driverService = {
  async list(companyId: string): Promise<Driver[]> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get<{ data: Driver[] }>('/drivers');
      return data.data;
    }
    return structuredClone(driversState.filter((d) => d.companyId === companyId));
  },

  async listAllPlatform(): Promise<Driver[]> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get<{ data: Driver[] }>('/drivers?scope=platform');
      return data.data;
    }
    return structuredClone(driversState);
  },

  async create(companyId: string, payload: Omit<Driver, 'id' | 'companyId' | 'joinedAt' | 'rating' | 'totalRides' | 'earningsToday' | 'walletBalance' | 'complaintsCount'>): Promise<Driver> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post<Driver>('/drivers', payload);
      return data;
    }
    const created: Driver = {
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

  async updateVerification(id: string, verificationStatus: VerificationStatus): Promise<Driver> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch<Driver>(`/drivers/${id}/verification`, { verificationStatus });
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

  async updateAvailability(id: string, availability: DriverAvailability): Promise<Driver> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch<Driver>(`/drivers/${id}/availability`, { availability });
      return data;
    }
    const idx = driversState.findIndex((d) => d.id === id);
    if (idx === -1) throw { status: 404, message: 'Driver not found' };
    driversState[idx].availability = availability;
    driversState[idx].lastLocationAt = new Date().toISOString();
    return structuredClone(driversState[idx]);
  },
};
