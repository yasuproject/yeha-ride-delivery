<?php
namespace App\Models;
use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WalletAuditLog extends Model {
    use ApiModel, HasFactory;
    protected $table='wallet_audit_logs';
    protected $fillable=['id','company_id','driver_id','actor_id','actor_role','action','reference_type','reference_id','before','after','reason'];
    protected $casts=['before'=>'array','after'=>'array'];
}
