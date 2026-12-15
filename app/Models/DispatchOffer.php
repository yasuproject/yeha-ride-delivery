<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DispatchOffer extends Model
{
    protected $table = 'dispatch_offers';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id','ride_id','driver_id','company_id','status','attempt','distance_km','expires_at','responded_at','meta',
    ];

    protected $casts = [
        'meta' => 'array',
        'expires_at' => 'datetime',
        'responded_at' => 'datetime',
        'distance_km' => 'float',
        'attempt' => 'integer',
    ];
}
