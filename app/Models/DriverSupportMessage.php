<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DriverSupportMessage extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'driver_support_messages';

    protected $fillable = [
        'id',
        'ticket_id',
        'sender_type',
        'sender_name',
        'message',
    ];
}
