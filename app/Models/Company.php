<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Company extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'companies';

    protected $fillable = [
        'id',
        'slug',
        'status',
        'subscription_plan',
        'subscription_expires_at',
        'branding',
        'modules',
        'fare_config',
        'stats',
    ];

    protected $casts = [
        'branding' => 'array',
        'modules' => 'array',
        'fare_config' => 'array',
        'stats' => 'array',
    ];

    protected $hidden = ['updated_at'];

    public function drivers(): HasMany
    {
        return $this->hasMany(Driver::class, 'company_id');
    }

    public function passengers(): HasMany
    {
        return $this->hasMany(Passenger::class, 'company_id');
    }

    public function rides(): HasMany
    {
        return $this->hasMany(Ride::class, 'company_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class, 'company_id');
    }
}
