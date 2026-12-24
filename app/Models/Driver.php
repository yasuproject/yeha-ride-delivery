<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Driver extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'drivers';

    protected $fillable = [
        'id',
        'public_driver_id',
        'company_id',
        'first_name',
        'last_name',
        'name',
        'phone',
        'email',
        'password',
        'api_token_hash',
        'first_login_verified_at',
        'avatar_url',
        'emergency_contact_name',
        'emergency_contact_phone',
        'emergency_contact_relation',
        'car_image',
        'driver_license_image',
        'libre_image',
        'national_id_front_image',
        'national_id_back_image',
        'vehicle_model',
        'vehicle_color',
        'plate_number',
        'driving_license_number',
        'vehicle_type',
        'service_types',
        'availability',
        'online_intent',
        'connection_status',
        'verification_status',
        'location',
        'last_location_at',
        'last_heartbeat_at',
        'last_seen_at',
        'active_trip_id',
        'offline_reason',
        'rating',
        'total_rides',
        'earnings_today',
        'wallet_balance',
        'complaints_count',
        'joined_at',
        'documents',
    ];

    protected $casts = [
        'first_login_verified_at' => 'datetime',
        'location' => 'array',
        'documents' => 'array',
        'service_types' => 'array',
        'online_intent' => 'boolean',
        'last_location_at' => 'datetime',
        'last_heartbeat_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'rating' => 'float',
        'total_rides' => 'integer',
        'earnings_today' => 'float',
        'wallet_balance' => 'float',
        'complaints_count' => 'integer',
    ];

    protected $hidden = ['created_at', 'updated_at', 'password', 'api_token_hash'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function rides()
    {
        return $this->hasMany(Ride::class, 'driver_id');
    }
}
