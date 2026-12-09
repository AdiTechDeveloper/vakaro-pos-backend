<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyReportRecipient extends Model
{
    protected $fillable = [
        'store_id',
        'branch_id',
        'name',
        'whatsapp_number',
        'is_active',
        'can_see_profit',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'can_see_profit' => 'boolean',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}