<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DispatchOffer extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'dispatch_offers';

    protected $fillable = [
        'id',
        'ride_id',
        'driver_id',
        'company_id',
        'status',
        'attempt',
        'distance_km',
        'expires_at',
        'responded_at',
        'meta',
    ];

    protected $casts = [
        'attempt' => 'integer',
        'distance_km' => 'float',
        'expires_at' => 'datetime',
        'responded_at' => 'datetime',
        'meta' => 'array',
    ];

    public function ride(): BelongsTo
    {
        return $this->belongsTo(Ride::class, 'ride_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'driver_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}
