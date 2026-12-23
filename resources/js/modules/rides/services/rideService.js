import { appEnv } from '@/config/env';
import { httpClient } from '@/services/api';
import { mockRides } from '@/services/mockDatabase';
import { realtimeService } from '@/services/realtime';

const ridesState = structuredClone(mockRides);

export const rideService = {
  async list(companyId) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get('/rides');
      return data.data;
    }
    return structuredClone(ridesState.filter((r) => r.companyId === companyId));
  },

  async create(payload) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post('/rides', payload);
      return data;
    }
    const created = {
      id: `ride_${Date.now()}`,
      reference: `YH-MOCK-${Math.floor(10000 + Math.random() * 90000)}`,
      ...payload,
      status: payload.driverId ? 'driver_assigned' : 'pending',
      source: 'call_center',
      createdAt: new Date().toISOString(),
    };
    ridesState.unshift(created);
    return { data: structuredClone(created) };
  },

  async updateStatus(rideId, status, actorName, note) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch(`/rides/${rideId}/status`, { status, note });
      return data;
    }
    const idx = ridesState.findIndex((r) => r.id === rideId);
    if (idx === -1) throw { status: 404, message: 'Ride not found' };
    const now = new Date().toISOString();
    ridesState[idx].status = status;
    if (status === 'completed') {
      ridesState[idx].paymentStatus = 'paid';
    }
    ridesState[idx].timeline.push({
      status,
      timestamp: now,
      actor: actorName,
      note,
    });
    realtimeService.emit('ride:status', { rideId, status, timestamp: now });
    return structuredClone(ridesState[idx]);
  },
};
