<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class NotificationCampaign extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'notification_campaigns';

    protected $fillable = [
        'id',
        'company_id',
        'title',
        'message',
        'audience',
        'channel',
        'recipient_count',
        'status',
        'sent_at',
    ];

    protected $casts = [
        'recipient_count' => 'integer',
        'sent_at' => 'datetime',
    ];

    protected $hidden = ['updated_at'];
}
