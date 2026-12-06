import { appEnv } from '@/config/env';
import { httpClient } from '@/services/api';
import { mockPassengers } from '@/services/mockDatabase';

const passengersState = structuredClone(mockPassengers);

export const passengerService = {
  async list(companyId) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get('/passengers');
      return data.data;
    }
    return structuredClone(passengersState.filter((p) => p.companyId === companyId));
  },

  async findByPhone(companyId, phoneQuery) {
    const clean = phoneQuery.replace(/\s+/g, '').toLowerCase();
    const list = await this.list(companyId);
    if (!clean) return list;
    return list.filter(
      (p) =>
        p.phone.replace(/\s+/g, '').toLowerCase().includes(clean) ||
        p.name.toLowerCase().includes(clean)
    );
  },

  async create(companyId, payload) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post('/passengers', payload);
      return data;
    }
    const created = {
      id: `pas_${Date.now()}`,
      companyId,
      name: payload.name,
      phone: payload.phone,
      email: payload.email,
      status: 'active',
      totalRides: 0,
      walletBalance: 0,
      rating: 5.0,
      complaintsCount: 0,
      notes: payload.notes || '',
      createdAt: new Date().toISOString().slice(0, 10),
    };
    passengersState.unshift(created);
    return structuredClone(created);
  },

  async update(id, patch) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch(`/passengers/${id}`, patch);
      return data;
    }
    const idx = passengersState.findIndex((p) => p.id === id);
    if (idx === -1) throw { status: 404, message: 'Passenger not found' };
    passengersState[idx] = { ...passengersState[idx], ...patch };
    return structuredClone(passengersState[idx]);
  },
};
