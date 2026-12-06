<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Transaction extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'transactions';

    protected $fillable = [
        'id',
        'reference',
        'company_id',
        'type',
        'direction',
        'amount',
        'currency',
        'payment_method',
        'party_name',
        'party_role',
        'status',
    ];

    protected $casts = [
        'amount' => 'float',
    ];

    protected $hidden = ['updated_at'];
}
