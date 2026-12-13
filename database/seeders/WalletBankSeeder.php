<?php

namespace Database\Seeders;

use App\Models\WalletBank;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class WalletBankSeeder extends Seeder
{
    public function run(): void
    {
        $banks = [
            'Commercial Bank of Ethiopia (??? ???)',
            'Awash Bank (??? ???)',
            'Bank of Abyssinia (????? ???)',
            'Dashen Bank (??? ???)',
            'Coopbank (?????)',
            'Hibret Bank (???? ???)',
            'Siinqee Bank (??? ???)',
            'Abay Bank (??? ???)',
            'Zemen Bank (??? ???)',
            'Wegagen Bank (???? ???)',
            'Telebirr (????)',
        ];

        foreach ($banks as $i => $name) {
            $exists = WalletBank::whereNull('company_id')->where('bank_name', $name)->first();
            if ($exists) {
                $exists->update([
                    'is_active' => true,
                    'display_order' => $i + 1,
                    'account_holder_name' => $exists->account_holder_name ?: 'angesom test',
                ]);
                continue;
            }
            WalletBank::create([
                'id' => 'wbank_' . Str::lower(Str::random(10)),
                'company_id' => null,
                'bank_name' => $name,
                'account_holder_name' => 'angesom test',
                'account_number' => '0000000000',
                'payment_instructions' => null,
                'logo_url' => null,
                'is_active' => true,
                'display_order' => $i + 1,
            ]);
        }
    }
}
