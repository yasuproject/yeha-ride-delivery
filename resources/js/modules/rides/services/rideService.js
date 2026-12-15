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
