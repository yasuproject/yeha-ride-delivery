<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DriverNotification extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'driver_notifications';

    protected $fillable = [
        'id',
        'driver_id',
        'company_id',
        'title',
        'body',
        'category',
        'type',
        'data',
        'read_at',
    ];

    protected $casts = [
        'data' => 'array',
        'read_at' => 'datetime',
    ];
}
