import { httpClient } from '@/services/api';
import { calculateDistanceKm, calculateFareFromConfig, estimateDurationMin } from '@/utils/formatters';

/**
 * Normalizes Ethiopian mobile numbers to +2519XXXXXXXX / +2517XXXXXXXX.
 * Returns null if the input is incomplete or invalid.
 */
export function normalizeEthiopianPhone(raw) {
  const value = String(raw || '').trim();
  if (!value) return null;
  if (/[^0-9+\s().-]/.test(value)) return null;
  let digits = value.replace(/\D+/g, '');
  if (digits.startsWith('251')) {
    digits = digits.slice(3);
  } else if (digits.startsWith('0')) {
    digits = digits.replace(/^0+/, '');
  }
  if (!/^[79]\d{8}$/.test(digits)) return null;
  return `+251${digits}`;
}

export function splitFullName(fullName) {
  const cleaned = String(fullName || '').trim().replace(/\s+/g, ' ');
  if (!cleaned) return { firstName: '', lastName: '' };
  const idx = cleaned.indexOf(' ');
  if (idx === -1) return { firstName: cleaned, lastName: '' };
  return {
    firstName: cleaned.slice(0, idx),
    lastName: cleaned.slice(idx + 1),
  };
}

export const callCenterService = {
  async searchPlaces(query = '', options = {}) {
    const params = {
      per_page: options.perPage || 10,
      active: 1,
    };
    const q = String(query || '').trim();
    if (q) {
      params.q = q;
    } else {
      params.suggested = 1;
    }
    if (Number.isFinite(options.lat) && Number.isFinite(options.lng)) {
      params.lat = options.lat;
      params.lng = options.lng;
      params.near = 1;
    }
    const { data } = await httpClient.get('/public/places', { params });
    return data.data || [];
  },

  async lookupPassengers(query) {
    const cleaned = String(query || '').trim();
    if (!cleaned) return [];
    const { data } = await httpClient.get('/passengers', {
      params: { search: cleaned },
    });
    return (data.data || []).slice(0, 8);
  },

  async getFareCategories() {
    const { data } = await httpClient.get('/public/fares');
    return data.data || [];
  },

  async estimateRoute(pickup, destination) {
    const round = (n) => Math.round(Number(n) * 10000) / 10000;
    const key = [round(pickup?.lat), round(pickup?.lng), round(destination?.lat), round(destination?.lng)].join('|');
    this._routeCache = this._routeCache || new Map();
    const cached = this._routeCache.get(key);
    if (cached && (Date.now() - cached.ts) < 10 * 60 * 1000) {
      return { ...cached.value, source: `${cached.value?.source || 'cache'}_cached` };
    }
    try {
      const { data } = await httpClient.post('/public/routes/estimate', {
        pickup: { lat: Number(pickup.lat), lng: Number(pickup.lng) },
        destination: { lat: Number(destination.lat), lng: Number(destination.lng) },
      });
      this._routeCache.set(key, { ts: Date.now(), value: data.data });
      return data.data;
    } catch {
      const distanceKm = Math.max(0.1, calculateDistanceKm(pickup, destination));
      const value = {
        distanceKm,
        durationMin: estimateDurationMin(distanceKm),
        source: 'client_fallback',
        approximate: true,
        warning: 'Using straight-line road factor estimate.',
      };
      this._routeCache.set(key, { ts: Date.now(), value });
      return value;
    }
  },

  async estimateFare(distanceKm, durationMin, category, fallbackConfig = null) {
    try {
      const { data } = await httpClient.post('/public/fares/estimate', {
        distanceKm: Number(distanceKm),
        durationMin: Math.max(1, Math.round(Number(durationMin))),
        category: category || undefined,
      });
      return data.data;
    } catch (err) {
      if (fallbackConfig) {
        const calc = calculateFareFromConfig(distanceKm, durationMin, fallbackConfig);
        return {
          currency: fallbackConfig.currency || 'ETB',
          category: fallbackConfig.category || category || 'ride_standard',
          label: fallbackConfig.label || 'Standard',
          distanceKm: Number(distanceKm),
          durationMin: Math.max(1, Math.round(Number(durationMin))),
          baseFare: Number(fallbackConfig.baseFare || 0),
          perKm: Number(fallbackConfig.perKm || 0),
          perMinute: Number(fallbackConfig.perMinute || 0),
          distanceFare: Number((distanceKm * (fallbackConfig.perKm || 0)).toFixed(2)),
          timeFare: Number((durationMin * (fallbackConfig.perMinute || 0)).toFixed(2)),
          subtotal: Number(
            (
              Number(fallbackConfig.baseFare || 0) +
              distanceKm * Number(fallbackConfig.perKm || 0) +
              durationMin * Number(fallbackConfig.perMinute || 0)
            ).toFixed(2)
          ),
          minimumFare: Number(fallbackConfig.minimumFare || 0),
          fareAmount: calc.fareAmount,
          commissionPercent: Number(fallbackConfig.commissionPercent || 0),
          commissionAmount: calc.commissionAmount,
          driverEarnings: calc.driverEarnings,
        };
      }
      throw err;
    }
  },

  async reverseGeocodeFree(lat, lng) {
    try {
      const controller = new AbortController();
      const timer = setTimeout(() => controller.abort(), 3500);
      const url = `https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat=${encodeURIComponent(lat)}&lon=${encodeURIComponent(lng)}&zoom=17&addressdetails=0`;
      const res = await fetch(url, {
        signal: controller.signal,
        headers: { Accept: 'application/json' },
      });
      clearTimeout(timer);
      if (!res.ok) return null;
      const json = await res.json();
      const display = String(json?.name || '').trim() || String(json?.display_name || '').split(',').slice(0, 2).join(', ').trim();
      return display || null;
    } catch {
      return null;
    }
  },

  async listDrivers() {
    const { data } = await httpClient.get('/drivers');
    return data.data || [];
  },

  async listRecentRides(limit = 30) {
    const { data } = await httpClient.get('/rides', { params: { limit } });
    return data.data || [];
  },

  async createBooking(payload) {
    const { data } = await httpClient.post('/rides', payload);
    return data;
  },

  async updateRideStatus(rideId, status, note = '') {
    const { data } = await httpClient.patch(`/rides/${encodeURIComponent(rideId)}/status`, {
      status,
      note: note || undefined,
    });
    return data;
  },

  async nearbyDrivers(pickup, radiusKm = null) {
    const params = {
      pickup_lat: Number(pickup.lat),
      pickup_lng: Number(pickup.lng),
    };
    if (radiusKm !== null && radiusKm !== undefined && radiusKm !== 'all') params.radius_km = radiusKm;
    const { data } = await httpClient.get('/dispatch/nearby-drivers', { params });
    return data;
  },

  async dispatchRide(rideId, payload) {
    const { data } = await httpClient.post(`/rides/${encodeURIComponent(rideId)}/dispatch`, payload);
    return data;
  },

  async dispatchStatus(rideId) {
    const { data } = await httpClient.get(`/rides/${encodeURIComponent(rideId)}/dispatch-status`);
    return data;
  },

  async cancelDispatch(rideId, reason = '') {
    const { data } = await httpClient.post(`/rides/${encodeURIComponent(rideId)}/cancel-dispatch`, { reason: reason || undefined });
    return data;
  },
};
