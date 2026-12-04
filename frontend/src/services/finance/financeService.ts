import { appEnv } from '@/config/env';
import { httpClient } from '@/services/api/httpClient';
import { mockPayouts, mockTransactions } from '@/services/api/mockDatabase';
import type { PayoutRequest, Transaction } from '@/types';

const transactionsState: Transaction[] = structuredClone(mockTransactions);
const payoutsState: PayoutRequest[] = structuredClone(mockPayouts);

export const financeService = {
  async listTransactions(companyId: string): Promise<Transaction[]> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get<{ data: Transaction[] }>('/finance/transactions');
      return data.data;
    }
    return structuredClone(transactionsState.filter((t) => t.companyId === companyId));
  },

  async listPayouts(companyId: string): Promise<PayoutRequest[]> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get<{ data: PayoutRequest[] }>('/wallet/payouts');
      return data.data;
    }
    return structuredClone(payoutsState.filter((p) => p.companyId === companyId));
  },

  async processPayout(id: string, action: 'approved' | 'rejected'): Promise<PayoutRequest> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post<PayoutRequest>(`/wallet/payouts/${id}`, { action });
      return data;
    }
    const idx = payoutsState.findIndex((p) => p.id === id);
    if (idx === -1) throw { status: 404, message: 'Payout request not found' };
    payoutsState[idx].status = action;
    if (action === 'approved') {
      transactionsState.unshift({
        id: `txn_${Date.now()}`,
        reference: `TXN-PAY-${Math.floor(100 + Math.random() * 899)}`,
        companyId: payoutsState[idx].companyId,
        type: 'driver_payout',
        direction: 'debit',
        amount: payoutsState[idx].amount,
        currency: payoutsState[idx].currency,
        paymentMethod: payoutsState[idx].method,
        partyName: payoutsState[idx].driverName,
        partyRole: 'driver',
        status: 'completed',
        createdAt: new Date().toISOString(),
      });
    }
    return structuredClone(payoutsState[idx]);
  },

  async recordManualEntry(
    companyId: string,
    payload: {
      type: 'wallet_deposit' | 'refund' | 'withdrawal';
      amount: number;
      currency: string;
      paymentMethod: Transaction['paymentMethod'];
      partyName: string;
      partyRole: Transaction['partyRole'];
    }
  ): Promise<Transaction> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post<Transaction>('/wallet/entries', payload);
      return data;
    }
    const created: Transaction = {
      id: `txn_${Date.now()}`,
      reference: `TXN-${Math.floor(1000 + Math.random() * 8999)}`,
      companyId,
      type: payload.type,
      direction: payload.type === 'wallet_deposit' ? 'credit' : 'debit',
      amount: payload.amount,
      currency: payload.currency,
      paymentMethod: payload.paymentMethod,
      partyName: payload.partyName,
      partyRole: payload.partyRole,
      status: 'completed',
      createdAt: new Date().toISOString(),
    };
    transactionsState.unshift(created);
    return structuredClone(created);
  },
};
