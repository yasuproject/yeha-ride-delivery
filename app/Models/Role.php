<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Role extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'roles';

    protected $primaryKey = 'key';

    protected $fillable = [
        'key',
        'name',
        'description',
        'is_system',
        'default_route',
        'permissions',
    ];

    protected $casts = [
        'is_system' => 'boolean',
        'permissions' => 'array',
    ];

    protected $hidden = ['created_at', 'updated_at'];
}
