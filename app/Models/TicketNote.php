<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TicketNote extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'ticket_notes';

    protected $fillable = [
        'id',
        'support_ticket_id',
        'author_name',
        'author_role',
        'content',
        'is_internal',
    ];

    protected $casts = [
        'is_internal' => 'boolean',
    ];

    protected $hidden = ['support_ticket_id', 'updated_at'];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'support_ticket_id');
    }
}
