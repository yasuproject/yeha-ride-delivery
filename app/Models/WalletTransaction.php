<?php
namespace App\Models;
use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WalletTransaction extends Model {
    use ApiModel, HasFactory;
    protected $table='wallet_transactions';
    protected $fillable=['id','driver_id','company_id','wallet_id','type','amount','previous_balance','new_balance','reference_type','reference_id','status','description','meta'];
    protected $casts=['amount'=>'decimal:2','previous_balance'=>'decimal:2','new_balance'=>'decimal:2','meta'=>'array'];
}
