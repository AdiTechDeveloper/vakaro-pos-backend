<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Supplier extends Model
{
    protected $fillable = [
        'store_id',
        'name',
        'gstin',
        'contact',
        'address',
        'state',
        'credit_days',
        'credit_limit',
        'payment_terms',
        'created_by',
        'updated_by'
    ];

    protected $casts = [
        'credit_days' => 'integer',
        'credit_limit' => 'float',
    ];

    public function store()
    {
        return $this->belongsTo(Store::class);
    }
}