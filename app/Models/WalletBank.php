<?php
namespace App\Models;
use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WalletBank extends Model {
    use ApiModel, HasFactory;
    protected $table='wallet_banks';
    protected $fillable=['id','company_id','bank_name','account_holder_name','account_number','payment_instructions','logo_url','is_active','display_order'];
    protected $casts=['is_active'=>'boolean','display_order'=>'integer'];
}
