import { httpClient } from '@/services/api';

const BASE = '/places';

export const placeService = {
  async list(params = {}) {
    const { data } = await httpClient.get(BASE, { params });
    return {
      items: data.data ?? [],
      meta: data.meta ?? { total: 0, page: 1, lastPage: 1, perPage: 30 },
    };
  },

  async categories() {
    const { data } = await httpClient.get(`${BASE}/categories`);
    return data.data ?? [];
  },

  async create(payload) {
    const { data } = await httpClient.post(BASE, payload);
    return data.data;
  },

  async update(id, payload) {
    const { data } = await httpClient.patch(`${BASE}/${id}`, payload);
    return data.data;
  },

  async remove(id) {
    await httpClient.delete(`${BASE}/${id}`);
  },
};
