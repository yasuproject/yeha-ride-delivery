<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Ride extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'rides';

    protected $fillable = [
        'id',
        'reference',
        'client_request_id',
        'client_trip_uuid',
        'company_id',
        'passenger_id',
        'passenger_name',
        'passenger_phone',
        'driver_id',
        'driver_name',
        'driver_phone',
        'driver_plate',
        'pickup',
        'destination',
        'distance_km',
        'duration_min',
        'fare_category',
        'fare_breakdown',
        'fare_amount',
        'commission_amount',
        'driver_earnings',
        'currency',
        'payment_method',
        'payment_status',
        'status',
        'dispatch_stage',
        'dispatch_radius_km',
        'dispatch_stage_expires_at',
        'dispatch_search_started_at',
        'dispatch_last_notified_at',
        'source',
        'drive_type',
        'scheduled_for',
        'started_at',
        'completed_at',
        'synced_offline_at',
        'actual_distance_km',
        'actual_duration_sec',
        'final_breakdown',
        'timeline',
        'notes',
    ];

    protected $casts = [
        'pickup' => 'array',
        'destination' => 'array',
        'fare_breakdown' => 'array',
        'final_breakdown' => 'array',
        'timeline' => 'array',
        'distance_km' => 'float',
        'duration_min' => 'integer',
        'fare_amount' => 'float',
        'commission_amount' => 'float',
        'driver_earnings' => 'float',
        'actual_distance_km' => 'float',
        'actual_duration_sec' => 'integer',
        'scheduled_for' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'synced_offline_at' => 'datetime',
        'dispatch_radius_km' => 'float',
        'dispatch_stage_expires_at' => 'datetime',
        'dispatch_search_started_at' => 'datetime',
        'dispatch_last_notified_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function passenger(): BelongsTo
    {
        return $this->belongsTo(Passenger::class, 'passenger_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'driver_id');
    }
}
