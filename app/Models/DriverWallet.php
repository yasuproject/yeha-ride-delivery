<?php
namespace App\Models;
use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DriverWallet extends Model {
    use ApiModel, HasFactory;
    protected $table='driver_wallets';
    protected $fillable=['id','driver_id','company_id','available_balance','total_deposited','total_commission_deducted','currency','status'];
    protected $casts=['available_balance'=>'decimal:2','total_deposited'=>'decimal:2','total_commission_deducted'=>'decimal:2'];
}
