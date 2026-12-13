<?php
namespace App\Models;
use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WalletSetting extends Model {
    use ApiModel, HasFactory;
    protected $table='wallet_settings';
    protected $fillable=['id','company_id','minimum_recharge_amount','minimum_trip_wallet_balance','company_commission_percentage','wallet_enabled','automatic_commission_deduction','low_balance_warning','allow_receipt_upload'];
    protected $casts=['minimum_recharge_amount'=>'decimal:2','minimum_trip_wallet_balance'=>'decimal:2','company_commission_percentage'=>'decimal:2','wallet_enabled'=>'boolean','automatic_commission_deduction'=>'boolean','low_balance_warning'=>'decimal:2','allow_receipt_upload'=>'boolean'];
}
