<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DriverVehicle extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'driver_vehicles';

    protected $fillable = [
        'id',
        'driver_id',
        'company_id',
        'type',
        'make',
        'model',
        'year',
        'color',
        'plate_number',
        'seats',
        'category',
        'status',
        'is_active',
        'insurance_expiry',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'insurance_expiry' => 'date',
        'seats' => 'integer',
    ];
}
