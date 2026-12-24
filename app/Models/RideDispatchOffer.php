<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RideDispatchOffer extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'ride_dispatch_offers';

    protected $fillable = [
        'id',
        'ride_id',
        'driver_id',
        'company_id',
        'status',
        'accepted_lock',
        'sent_at',
        'responded_at',
        'expires_at',
        'meta',
    ];

    protected $casts = [
        'meta' => 'array',
        'sent_at' => 'datetime',
        'responded_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function ride()
    {
        return $this->belongsTo(Ride::class, 'ride_id');
    }

    public function driver()
    {
        return $this->belongsTo(Driver::class, 'driver_id');
    }
}
