<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApprovalOtp extends Model
{
    protected $fillable = [
        'store_id', 'user_id', 'action', 'subject_id', 'otp_hash', 'sent_to',
        'attempts', 'locked_until', 'expires_at', 'sent_at', 'used_at',
    ];

    protected $hidden = ['otp_hash'];

    protected $casts = [
        'locked_until' => 'datetime',
        'expires_at' => 'datetime',
        'sent_at' => 'datetime',
        'used_at' => 'datetime',
    ];
}