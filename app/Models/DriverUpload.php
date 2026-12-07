<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DriverUpload extends Model
{
    protected $fillable = [
        'upload_uuid',
        'upload_token_hash',
        'category',
        'original_name',
        'mime_type',
        'file_size',
        'disk',
        'path',
        'expires_at',
        'used_at',
        'used_by_driver_id',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
        'file_size' => 'integer',
    ];
}
