<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class NotificationTemplate extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'notification_templates';

    protected $fillable = [
        'id',
        'name',
        'channel',
        'subject',
        'body',
    ];

    protected $hidden = ['created_at', 'updated_at'];
}
