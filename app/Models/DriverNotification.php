<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DriverNotification extends Model
{
    use ApiModel, HasFactory;
    protected  = 'driver_notifications';
    protected  = ['id','driver_id','company_id','title','body','category','type','data','read_at'];
    protected  = ['data' => 'array', 'read_at' => 'datetime'];
}
