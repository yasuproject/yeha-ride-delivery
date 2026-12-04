import { appEnv } from '@/config/env';
import { httpClient } from '@/services/api/httpClient';
import { mockRides } from '@/services/api/mockDatabase';
import { realtimeService } from '@/services/notifications/realtimeService';
import type { FareConfig, GeoPoint, Ride, RideStatus } from '@/types';
import { calculateDistanceKm, calculateFareFromConfig, estimateDurationMin } from '@/utils/formatters';

const ridesState: Ride[] = structuredClone(mockRides);

export const rideService = {
  async list(companyId: string): Promise<Ride[]> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get<{ data: Ride[] }>('/rides');
      return data.data;
    }
    return structuredClone(ridesState.filter((r) => r.companyId === companyId));
  },

  async createDispatchBooking(
    companyId: string,
    fareConfig: FareConfig,
    payload: {
      passengerId: string;
      passengerName: string;
      passengerPhone: string;
      pickup: GeoPoint;
      destination: GeoPoint;
      paymentMethod: Ride['paymentMethod'];
      source: Ride['source'];
      actorName: string;
      driverId?: string;
      driverName?: string;
      driverPhone?: string;
      driverPlate?: string;
    }
  ): Promise<Ride> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post<Ride>('/dispatch/bookings', payload);
      return data;
    }

    const distanceKm = calculateDistanceKm(payload.pickup, payload.destination);
    const durationMin = estimateDurationMin(distanceKm);
    const { fareAmount, commissionAmount, driverEarnings } = calculateFareFromConfig(
      distanceKm,
      durationMin,
      fareConfig
    );

    const status: RideStatus = payload.driverId ? 'driver_assigned' : 'searching';
    const now = new Date().toISOString();

    const created: Ride = {
      id: `ride_${Date.now()}`,
      reference: `YH-2026-${Math.floor(1000 + Math.random() * 8999)}`,
      companyId,
      passengerId: payload.passengerId,
      passengerName: payload.passengerName,
      passengerPhone: payload.passengerPhone,
      driverId: payload.driverId,
      driverName: payload.driverName,
      driverPhone: payload.driverPhone,
      driverPlate: payload.driverPlate,
      pickup: payload.pickup,
      destination: payload.destination,
      distanceKm,
      durationMin,
      fareAmount,
      commissionAmount,
      driverEarnings,
      currency: fareConfig.currency,
      paymentMethod: payload.paymentMethod,
      paymentStatus: 'pending',
      status,
      source: payload.source,
      createdAt: now,
      timeline: [
        { status: 'pending', timestamp: now, actor: payload.actorName },
        { status, timestamp: now, actor: payload.actorName },
      ],
    };

    ridesState.unshift(created);
    if (payload.driverId && payload.driverName) {
      realtimeService.emit('ride:assigned', {
        rideId: created.id,
        driverId: payload.driverId,
        driverName: payload.driverName,
      });
    }
    return structuredClone(created);
  },

  async assignDriver(
    rideId: string,
    driver: { id: string; name: string; phone: string; plateNumber: string },
    actorName: string
  ): Promise<Ride> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post<Ride>(`/dispatch/${rideId}/assign`, { driverId: driver.id });
      return data;
    }
    const idx = ridesState.findIndex((r) => r.id === rideId);
    if (idx === -1) throw { status: 404, message: 'Ride not found' };
    const now = new Date().toISOString();
    ridesState[idx].driverId = driver.id;
    ridesState[idx].driverName = driver.name;
    ridesState[idx].driverPhone = driver.phone;
    ridesState[idx].driverPlate = driver.plateNumber;
    ridesState[idx].status = 'driver_assigned';
    ridesState[idx].timeline.push({
      status: 'driver_assigned',
      timestamp: now,
      actor: actorName,
      note: `Assigned to ${driver.name}`,
    });
    realtimeService.emit('ride:assigned', {
      rideId,
      driverId: driver.id,
      driverName: driver.name,
    });
    return structuredClone(ridesState[idx]);
  },

  async updateStatus(rideId: string, status: RideStatus, actorName: string, note?: string): Promise<Ride> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch<Ride>(`/rides/${rideId}/status`, { status, note });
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
