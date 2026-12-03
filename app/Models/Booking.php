<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Booking extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'customer_name',
        'contact_number',
        'email',
        'court_id',
        'court_block_id',
        'payment_reference_id',
        'payment_intent_id',
        'date',
        'start_time',
        'end_time',
        'amount',
        'given_used',
        'reserved_used',
        'cash_due',
        'cash_paid',
        'payment_method',
        'gcash_reference_number',
        'poll_token',
        'expires_at',
        'confirmed_at',
        'reminder_sent_at',
        'status',
        'source',
        'notes',
    ];

    protected $casts = [
        'date'         => 'date:Y-m-d',
        'amount'       => 'decimal:2',
        'given_used'   => 'integer',
        'reserved_used' => 'integer',
        'cash_due'     => 'integer',
        'cash_paid'    => 'integer',
        'expires_at'   => 'datetime',
        'confirmed_at' => 'datetime',
        'reminder_sent_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    public function court()
    {
        return $this->belongsTo(Court::class);
    }

    public function courtBlock()
    {
        return $this->belongsTo(CourtBlock::class);
    }

    public function equipment()
    {
        return $this->hasMany(BookingEquipment::class);
    }

    // Every booking created by store()/storeBooking() now has exactly one
    // shared payment (possibly shared with sibling bookings from the same
    // checkout, if the guest picked several different dates at once). See
    // App\Models\PaymentReference.
    public function paymentReference()
    {
        return $this->belongsTo(PaymentReference::class, 'payment_reference_id');
    }

    // Only present for bookings made through the multi-slot picker.
    // Older/duration-based bookings (e.g. the signed-in user flow) have
    // no rows here — code that reads this must fall back to the
    // booking's own date/start_time/end_time in that case.
    public function slots()
    {
        return $this->hasMany(BookingSlot::class);
    }

    // A booking with no linked payment was never legitimately created by
    // the normal checkout flow (store()/storeBooking() always create the
    // payment_reference row in the same DB transaction as the booking
    // itself, so a committed booking without one shouldn't happen). Used
    // by the bookings:cancel-orphaned-unpaid safeguard command as the
    // definition of "this has no payment attached".
    public function hasPayment(): bool
    {
        return $this->payment_reference_id !== null;
    }

    public function paymentSummaryForCalendar(): ?array
    {
        $given = (int) $this->given_used;
        $reserved = (int) $this->reserved_used;
        $cashDue = (int) $this->cash_due;
        $cashPaid = (int) $this->cash_paid;
        $isQrPayment = $this->payment_method === 'qrph'
            || $this->payment_intent_id !== null
            || $this->payment_reference_id !== null;
        $qrAmount = $isQrPayment ? ($cashPaid > 0 ? $cashPaid : $cashDue) : 0;
        $cashAmount = $this->payment_method === 'cash'
            ? max(0, (float) $this->amount - $given - $reserved)
            : 0;

        if ($qrAmount + $given + $reserved + $cashAmount <= 0) {
            return null;
        }

        return [
            'qr_amount' => $qrAmount,
            'given_credit' => $given,
            'reserved_credit' => $reserved,
            'cash_amount' => $cashAmount,
        ];
    }

    public function scopeStatus($query, $status)
    {
        if ($status && $status !== 'all') {
            return $query->where('status', $status);
        }

        return $query;
    }

    public function scopeSearch($query, $term)
    {
        if ($term) {
            return $query->where('customer_name', 'like', '%' . $term . '%');
        }

        return $query;
    }

    public function scopeOnDate($query, $date)
    {
        if ($date) {
            return $query->whereDate('date', $date);
        }

        return $query;
    }
}
