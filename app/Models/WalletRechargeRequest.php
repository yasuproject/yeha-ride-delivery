<?php
namespace App\Models;
use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WalletRechargeRequest extends Model {
    use ApiModel, HasFactory;
    protected $table='wallet_recharge_requests';
    protected $fillable=['id','driver_id','company_id','bank_id','amount','currency','transaction_reference','receipt_url','status','rejection_reason','submitted_by','reviewed_by','reviewed_at','submitted_at','meta'];
    protected $casts=['amount'=>'decimal:2','reviewed_at'=>'datetime','submitted_at'=>'datetime','meta'=>'array'];
}
