<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Delivery extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'deliveries';

    protected $fillable = [
        'id',
        'tracking_code',
        'company_id',
        'sender_name',
        'sender_phone',
        'recipient_name',
        'recipient_phone',
        'pickup',
        'dropoff',
        'package_description',
        'weight_kg',
        'distance_km',
        'fee_amount',
        'currency',
        'courier_id',
        'courier_name',
        'status',
    ];

    protected $casts = [
        'pickup' => 'array',
        'dropoff' => 'array',
        'weight_kg' => 'float',
        'distance_km' => 'float',
        'fee_amount' => 'float',
    ];

    protected $hidden = ['updated_at'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}
