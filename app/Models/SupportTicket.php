<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupportTicket extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'support_tickets';

    protected $fillable = [
        'id',
        'ticket_number',
        'company_id',
        'subject',
        'category',
        'reporter_type',
        'reporter_name',
        'reporter_phone',
        'assigned_to',
        'priority',
        'status',
        'ride_reference',
    ];

    protected $hidden = ['updated_at'];

    public function notes(): HasMany
    {
        return $this->hasMany(TicketNote::class, 'support_ticket_id')->orderBy('created_at');
    }
}
