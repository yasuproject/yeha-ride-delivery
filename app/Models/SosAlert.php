<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SosAlert extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'sos_alerts';

    protected $fillable = [
        'id',
        'driver_id',
        'company_id',
        'ride_id',
        'status',
        'message',
        'lat',
        'lng',
        'source',
        'resolved_at',
        'resolved_by',
        'meta',
    ];

    protected $casts = [
        'lat' => 'float',
        'lng' => 'float',
        'resolved_at' => 'datetime',
        'meta' => 'array',
    ];

    public function driver()
    {
        return $this->belongsTo(Driver::class, 'driver_id');
    }

    public function ride()
    {
        return $this->belongsTo(Ride::class, 'ride_id');
    }
}
