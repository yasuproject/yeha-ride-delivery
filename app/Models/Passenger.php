<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Passenger extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'passengers';

    protected $fillable = [
        'id',
        'company_id',
        'name',
        'phone',
        'email',
        'avatar_url',
        'status',
        'total_rides',
        'wallet_balance',
        'rating',
        'complaints_count',
        'notes',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'total_rides' => 'integer',
        'wallet_balance' => 'float',
        'rating' => 'float',
        'complaints_count' => 'integer',
    ];

    protected $hidden = ['updated_at'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}
