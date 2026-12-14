<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DriverSetting extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'driver_settings';

    protected $primaryKey = 'driver_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'driver_id',
        'online',
        'notifications_enabled',
        'trip_alerts',
        'promo_alerts',
        'sound_enabled',
        'vibration_enabled',
        'preferred_language',
        'theme_mode',
        'preferences',
    ];

    protected $casts = [
        'online' => 'boolean',
        'notifications_enabled' => 'boolean',
        'trip_alerts' => 'boolean',
        'promo_alerts' => 'boolean',
        'sound_enabled' => 'boolean',
        'vibration_enabled' => 'boolean',
        'preferences' => 'array',
    ];
}
