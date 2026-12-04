<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'audit_logs';

    protected $fillable = [
        'id',
        'company_id',
        'actor_name',
        'actor_role',
        'action',
        'resource',
        'details',
        'ip_address',
    ];

    protected $hidden = ['updated_at'];
}
