<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DriverDocument extends Model
{
    use ApiModel, HasFactory;
    protected  = 'driver_documents';
    protected  = ['id','driver_id','company_id','doc_type','status','file_url','file_name','expiry_date','notes','verified_at'];
    protected  = ['expiry_date' => 'date', 'verified_at' => 'datetime'];
}
