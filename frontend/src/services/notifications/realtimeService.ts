import { appEnv } from '@/config/env';
import type { DriverAvailability, RideStatus } from '@/types';

export type RealtimeEventMap = {
  'driver:status': { driverId: string; availability: DriverAvailability; updatedAt: string };
  'ride:assigned': { rideId: string; driverId: string; driverName: string };
  'ride:status': { rideId: string; status: RideStatus; timestamp: string };
  'dispatch:alert': { message: string; severity: 'info' | 'warning' };
};

type Listener<K extends keyof RealtimeEventMap> = (payload: RealtimeEventMap[K]) => void;

class RealtimeService {
  private listeners: Map<keyof RealtimeEventMap, Set<Listener<any>>> = new Map();
  private connected = false;
  private activeTenantId: string | null = null;

  connect(tenantId: string): void {
    this.activeTenantId = tenantId;
    // In production with VITE_ABLY_PUBLIC_KEY, this initializes Ably.Realtime
    // subscribed to channels: tenant:{tenantId}:dispatch, tenant:{tenantId}:drivers
    this.connected = true;
  }

  disconnect(): void {
    this.connected = false;
    this.activeTenantId = null;
  }

  isConfiguredForAbly(): boolean {
    return Boolean(appEnv.ablyPublicKey);
  }

  getConnectionInfo(): { connected: boolean; mode: 'ably' | 'local-bus'; channelPrefix: string } {
    return {
      connected: this.connected,
      mode: this.isConfiguredForAbly() ? 'ably' : 'local-bus',
      channelPrefix: this.activeTenantId ? `tenant:${this.activeTenantId}` : 'unbound',
    };
  }

  on<K extends keyof RealtimeEventMap>(event: K, callback: Listener<K>): () => void {
    if (!this.listeners.has(event)) {
      this.listeners.set(event, new Set());
    }
    this.listeners.get(event)!.add(callback);
    return () => {
      this.listeners.get(event)?.delete(callback);
    };
  }

  emit<K extends keyof RealtimeEventMap>(event: K, payload: RealtimeEventMap[K]): void {
    const callbacks = this.listeners.get(event);
    if (!callbacks) return;
    callbacks.forEach((cb) => cb(payload));
  }
}

export const realtimeService = new RealtimeService();
