<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class FinanceSeeder extends Seeder
{
    public function run(): void
    {
        // Remove the old demo withdrawal/payout example so the driver wallet
        // never shows it as a real transaction.
        DB::table('transactions')->whereIn('id', ['txn_04'])->delete();

        foreach (MockData::get('mockTransactions') as $transaction) {
            DB::table('transactions')->updateOrInsert(
                ['id' => $transaction['id']],
                [
                    'reference' => $transaction['reference'],
                    'company_id' => $transaction['companyId'],
                    'type' => $transaction['type'],
                    'direction' => $transaction['direction'],
                    'amount' => $transaction['amount'],
                    'currency' => $transaction['currency'],
                    'payment_method' => $transaction['paymentMethod'],
                    'party_name' => $transaction['partyName'],
                    'party_role' => $transaction['partyRole'],
                    'status' => $transaction['status'],
                    'created_at' => MockData::ts($transaction['createdAt'] ?? null) ?? now(),
                    'updated_at' => now(),
                ]
            );
        }

        foreach (MockData::get('mockPayouts') as $payout) {
            DB::table('payout_requests')->updateOrInsert(
                ['id' => $payout['id']],
                [
                    'company_id' => $payout['companyId'],
                    'driver_id' => $payout['driverId'],
                    'driver_name' => $payout['driverName'],
                    'amount' => $payout['amount'],
                    'currency' => $payout['currency'],
                    'method' => $payout['method'],
                    'account_ref' => $payout['accountRef'],
                    'status' => $payout['status'],
                    'requested_at' => MockData::ts($payout['requestedAt'] ?? null),
                    'created_at' => MockData::ts($payout['requestedAt'] ?? null) ?? now(),
                    'updated_at' => now(),
                ]
            );
        }
    }
}
