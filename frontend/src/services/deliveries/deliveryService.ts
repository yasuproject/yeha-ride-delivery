import { appEnv } from '@/config/env';
import { httpClient } from '@/services/api/httpClient';
import { mockDeliveries } from '@/services/api/mockDatabase';
import type { Delivery, DeliveryStatus, FareConfig, GeoPoint } from '@/types';
import { calculateDistanceKm } from '@/utils/formatters';

const deliveriesState: Delivery[] = structuredClone(mockDeliveries);

export const deliveryService = {
  async list(companyId: string): Promise<Delivery[]> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get<{ data: Delivery[] }>('/deliveries');
      return data.data;
    }
    return structuredClone(deliveriesState.filter((d) => d.companyId === companyId));
  },

  async create(
    companyId: string,
    fareConfig: FareConfig,
    payload: {
      senderName: string;
      senderPhone: string;
      recipientName: string;
      recipientPhone: string;
      pickup: GeoPoint;
      dropoff: GeoPoint;
      packageDescription: string;
      weightKg: number;
      courierId?: string;
      courierName?: string;
    }
  ): Promise<Delivery> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post<Delivery>('/deliveries', payload);
      return data;
    }
    const distanceKm = calculateDistanceKm(payload.pickup, payload.dropoff);
    const feeAmount = Math.round(fareConfig.deliveryBaseFare + distanceKm * fareConfig.deliveryPerKm);
    const created: Delivery = {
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

  async updateStatus(id: string, status: DeliveryStatus, courier?: { id: string; name: string }): Promise<Delivery> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch<Delivery>(`/deliveries/${id}`, { status, courierId: courier?.id });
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
