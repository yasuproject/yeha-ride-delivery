<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FareSetting extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'fare_settings';

    protected $fillable = [
        'id',
        'category',
        'label',
        'base_fare',
        'per_km',
        'per_minute',
        'minimum_fare',
        'commission_percent',
        'currency',
        'is_active',
    ];

    protected $casts = [
        'base_fare' => 'float',
        'per_km' => 'float',
        'per_minute' => 'float',
        'minimum_fare' => 'float',
        'commission_percent' => 'float',
        'is_active' => 'boolean',
    ];

    protected $hidden = ['created_at', 'updated_at'];

    /**
     * Camel-cased pricing array consumed by [\App\Services\FareCalculator].
     *
     * @return array<string, mixed>
     */
    public function toFareConfig(): array
    {
        return [
            'category' => $this->category,
            'label' => $this->label,
            'baseFare' => $this->base_fare,
            'perKm' => $this->per_km,
            'perMinute' => $this->per_minute,
            'minimumFare' => $this->minimum_fare,
            'commissionPercent' => $this->commission_percent,
            'currency' => $this->currency,
        ];
    }
}
