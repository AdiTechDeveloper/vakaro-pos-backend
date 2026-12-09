<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailyReportLog extends Model
{
    protected $fillable = [
        'store_id',
        'branch_id',
        'recipient_id',
        'recipient_name',
        'whatsapp_number',
        'report_date',
        'trigger',
        'status',
        'provider',
        'provider_message_id',
        'message',
        'error',
        'attempts',
        'dedupe_key',
        'sent_at',
    ];

    protected $casts = [
        'report_date' => 'date:Y-m-d',
        'sent_at' => 'datetime',
        'attempts' => 'integer',
    ];
}