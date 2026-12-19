import { httpClient } from '@/services/api';

export const dispatchService = {
  async searchPassengers(q) {
    const response = await httpClient.get('/dispatch/passengers/search', { params: { q } });
    return response.data?.data || [];
  },

  async estimateQuote(pickup, destination, category = null) {
    const response = await httpClient.post('/dispatch/quotes', {
      pickup,
      destination,
      category,
    });
    return response.data?.data || null;
  },

  async storeRide(payload) {
    const response = await httpClient.post('/dispatch/rides', payload);
    return response.data || null;
  },

  async getStats() {
    const response = await httpClient.get('/dispatch/stats');
    return response.data?.data || null;
  },

  async getRideStatus(rideId) {
    const response = await httpClient.get(`/dispatch/rides/${rideId}/status`);
    return response.data?.data || null;
  },

  async getNearbyDrivers(rideId, params = {}) {
    const response = await httpClient.get(`/dispatch/rides/${rideId}/drivers`, { params });
    // Controller returns ['data' => ['rideId' => ..., 'drivers' => ...]],
    // so response.data already holds the drivers list — do not double-wrap.
    return response.data || null;
  },

  async sendOffer(rideId, payload) {
    const response = await httpClient.post(`/dispatch/rides/${rideId}/offer`, payload);
    return response.data?.data || null;
  },

  async offerNext(rideId) {
    const response = await httpClient.post(`/dispatch/rides/${rideId}/offer-next`);
    return response.data?.data || null;
  },

  async cancelRide(rideId, reason = 'Cancelled by dispatcher') {
    const response = await httpClient.post(`/dispatch/rides/${rideId}/cancel`, { reason });
    return response.data?.data || null;
  },
};
