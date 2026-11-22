<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProcessedEvent extends Model
{
    protected $fillable = [
        'consumer_name',
        'event_id',
        'processed_at',
        'status',
        'attempts',
        'lease_expires_at',
        'last_error',
    ];

    protected $casts = [
        'processed_at' => 'datetime',
        'attempts' => 'integer',
        'lease_expires_at' => 'datetime',
    ];
}
