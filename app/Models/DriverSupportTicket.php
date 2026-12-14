<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DriverSupportTicket extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'driver_support_tickets';

    protected $fillable = [
        'id',
        'ticket_number',
        'driver_id',
        'company_id',
        'subject',
        'category',
        'priority',
        'status',
    ];

    public function messages()
    {
        return $this->hasMany(DriverSupportMessage::class, 'ticket_id')
            ->orderBy('created_at');
    }
}
