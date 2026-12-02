<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Receipt extends Model
{
    protected $fillable = [
        'payment_reference_id',
        'receipt_number',
        'receipt_token',
        'email_queued_at',
        'email_sent_at',
    ];

    protected $hidden = [
        'receipt_token',
    ];

    protected $casts = [
        'email_queued_at' => 'datetime',
        'email_sent_at' => 'datetime',
    ];

    public function paymentReference()
    {
        return $this->belongsTo(PaymentReference::class);
    }
}
