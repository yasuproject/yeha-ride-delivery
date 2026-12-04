<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PayoutRequest extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'payout_requests';

    protected $fillable = [
        'id',
        'company_id',
        'driver_id',
        'driver_name',
        'amount',
        'currency',
        'method',
        'account_ref',
        'status',
        'requested_at',
    ];

    protected $casts = [
        'amount' => 'float',
        'requested_at' => 'datetime',
    ];

    protected $hidden = ['updated_at'];
}
