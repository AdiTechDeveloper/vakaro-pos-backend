<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyReportSetting extends Model
{
    protected $fillable = [
        'store_id',
        'is_enabled',
        'closing_time',
        'send_delay_minutes',
        'timezone',
        'send_days',
        'language',
        'skip_if_no_sales',
        'show_profit',
        'show_payments',
        'show_returns',
        'show_expenses',
        'show_dues',
        'show_top_products',
        'top_products_count',
        'show_branch_breakdown',
        'updated_by',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'send_delay_minutes' => 'integer',
        'send_days' => 'array',
        'skip_if_no_sales' => 'boolean',
        'show_profit' => 'boolean',
        'show_payments' => 'boolean',
        'show_returns' => 'boolean',
        'show_expenses' => 'boolean',
        'show_dues' => 'boolean',
        'show_top_products' => 'boolean',
        'top_products_count' => 'integer',
        'show_branch_breakdown' => 'boolean',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** Default row for a store that has not saved anything yet (not stored in the DB). */
    public static function defaultsFor(int $storeId): self
    {
        return new self([
            'store_id' => $storeId,
            'is_enabled' => false,
            'closing_time' => '22:00:00',
            'send_delay_minutes' => 0,
            'timezone' => 'Asia/Kolkata',
            'send_days' => null,
            'language' => 'en',
            'skip_if_no_sales' => false,
            'show_profit' => true,
            'show_payments' => true,
            'show_returns' => true,
            'show_expenses' => true,
            'show_dues' => true,
            'show_top_products' => true,
            'top_products_count' => 5,
            'show_branch_breakdown' => true,
        ]);
    }
}