<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Place extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'places';

    protected $fillable = [
        'id',
        'name',
        'name_tig',
        'category',
        'subcategory',
        'latitude',
        'longitude',
        'is_suggested',
        'is_active',
    ];

    protected $casts = [
        'latitude' => 'float',
        'longitude' => 'float',
        'is_suggested' => 'boolean',
        'is_active' => 'boolean',
    ];

    protected $hidden = ['created_at', 'updated_at', 'distance_score'];
}
