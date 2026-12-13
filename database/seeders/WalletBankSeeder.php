<?php

namespace Database\Seeders;

use App\Models\WalletBank;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class WalletBankSeeder extends Seeder
{
    public function run(): void
    {
        $banks = json_decode('[
            "Commercial Bank of Ethiopia (\u1295\u130d\u12f5 \u1263\u1295\u12ad)",
            "Awash Bank (\u12a0\u12cb\u123d \u1263\u1295\u12ad)",
            "Bank of Abyssinia (\u12a0\u1262\u1232\u1292\u12eb \u1263\u1295\u12ad)",
            "Dashen Bank (\u12f3\u123d\u1295 \u1263\u1295\u12ad)",
            "Coopbank (\u12ae\u1355\u1263\u1295\u12ad)",
            "Hibret Bank (\u1215\u1265\u1228\u1275 \u1263\u1295\u12ad)",
            "Siinqee Bank (\u1232\u1295\u1244 \u1263\u1295\u12ad)",
            "Abay Bank (\u12a0\u1263\u12ed \u1263\u1295\u12ad)",
            "Zemen Bank (\u12d8\u1218\u1295 \u1263\u1295\u12ad)",
            "Wegagen Bank (\u12c8\u130b\u1308\u1295 \u1263\u1295\u12ad)",
            "Telebirr (\u1274\u120c\u1265\u122d)"
        ]', true);

        foreach ($banks as $i => $name) {
            $existing = WalletBank::whereNull('company_id')
                ->where('bank_name', $name)
                ->first();

            if ($existing) {
                $existing->update([
                    'is_active' => true,
                    'display_order' => $i + 1,
                    'account_holder_name' => $existing->account_holder_name ?: 'angesom test',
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
