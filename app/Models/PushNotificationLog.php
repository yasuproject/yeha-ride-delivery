<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PushNotificationLog extends Model
{
    protected \ = 'push_notification_logs';
    public \ = false;
    protected \ = 'string';
    protected \ = [
        'id','owner_type','owner_id','device_token_id','token_hash','type','title','body','data','status','provider','error','sent_at',
    ];
    protected \ = [
        'data' => 'array',
        'sent_at' => 'datetime',
    ];
}
