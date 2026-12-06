import { appEnv } from '@/config/env';
import { httpClient } from '@/services/api';
import { mockDeliveries } from '@/services/mockDatabase';
import { calculateDistanceKm } from '@/utils/formatters';

const deliveriesState = structuredClone(mockDeliveries);

export const deliveryService = {
  async list(companyId) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get('/deliveries');
      return data.data;
    }
    return structuredClone(deliveriesState.filter((d) => d.companyId === companyId));
  },

  async create(
    companyId,
    fareConfig,
    payload
  ) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post('/deliveries', payload);
      return data;
    }
    const distanceKm = calculateDistanceKm(payload.pickup, payload.dropoff);
    const feeAmount = Math.round(fareConfig.deliveryBaseFare + distanceKm * fareConfig.deliveryPerKm);
    const created = {
      id: `del_${Date.now()}`,
      trackingCode: `YHD-${Math.floor(1000 + Math.random() * 8999)}`,
      companyId,
      senderName: payload.senderName,
      senderPhone: payload.senderPhone,
      recipientName: payload.recipientName,
      recipientPhone: payload.recipientPhone,
      pickup: payload.pickup,
      dropoff: payload.dropoff,
      packageDescription: payload.packageDescription,
      weightKg: payload.weightKg,
      distanceKm,
      feeAmount,
      currency: fareConfig.currency,
      courierId: payload.courierId,
      courierName: payload.courierName,
      status: payload.courierId ? 'assigned' : 'pending',
      createdAt: new Date().toISOString(),
    };
    deliveriesState.unshift(created);
    return structuredClone(created);
  },

  async updateStatus(id, status, courier) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch(`/deliveries/${id}`, { status, courierId: courier?.id });
      return data;
    }
    const idx = deliveriesState.findIndex((d) => d.id === id);
    if (idx === -1) throw { status: 404, message: 'Delivery not found' };
    deliveriesState[idx].status = status;
    if (courier) {
      deliveriesState[idx].courierId = courier.id;
      deliveriesState[idx].courierName = courier.name;
    }
    return structuredClone(deliveriesState[idx]);
  },
};
