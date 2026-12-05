<?php

namespace App\Services;

use App\Enums\CreditDirection;
use App\Enums\CreditReason;
use App\Enums\CreditType;
use App\Models\CreditTransaction;
use App\Models\CreditWallet;
use App\Models\CreditPaymentHold;
use App\Models\PaymentReference;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CreditService
{
    public function debitForCheckout(
        User $user,
        int $givenUsed,
        int $reservedUsed,
        PaymentReference $paymentReference,
        ?int $bookingId = null,
        CreditReason $reason = CreditReason::BookingPayment
    ): CreditPaymentHold {
        if ($givenUsed < 0 || $reservedUsed < 0) {
            throw new InvalidArgumentException('Credit usage cannot be negative.');
        }
        if ($givenUsed === 0 && $reservedUsed === 0) {
            return CreditPaymentHold::query()->firstOrCreate(
                ['payment_reference_id' => $paymentReference->id],
                [
                    'user_id' => $user->user_id,
                    'given_held' => 0,
                    'reserved_held' => 0,
                    'status' => $paymentReference->confirmed_at ? 'paid' : 'held',
                    'held_at' => now(),
                ]
            );
        }

        $wallet = CreditWallet::query()
            ->where('user_id', $user->user_id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($givenUsed > (int) $wallet->given_balance || $reservedUsed > (int) $wallet->reserved_balance) {
            throw new InvalidArgumentException('Available credit changed. Please review the payment again.');
        }

        if ($givenUsed > 0) {
            $wallet->given_balance -= $givenUsed;
            CreditTransaction::create([
                'user_id' => $user->user_id,
                'type' => CreditType::Given->value,
                'direction' => CreditDirection::Debit->value,
                'amount' => $givenUsed,
                'reason' => $reason->value,
                'note' => null,
                'booking_id' => $bookingId,
                'created_by' => $user->user_id,
                'balance_after' => (int) $wallet->given_balance,
                'created_at' => now(),
            ]);
        }

        if ($reservedUsed > 0) {
            $wallet->reserved_balance -= $reservedUsed;
            CreditTransaction::create([
                'user_id' => $user->user_id,
                'type' => CreditType::Reserved->value,
                'direction' => CreditDirection::Debit->value,
                'amount' => $reservedUsed,
                'reason' => $reason->value,
                'note' => null,
                'booking_id' => $bookingId,
                'created_by' => $user->user_id,
                'balance_after' => (int) $wallet->reserved_balance,
                'created_at' => now(),
            ]);
        }

        $wallet->save();

        $hold = CreditPaymentHold::query()->firstOrCreate(
            ['payment_reference_id' => $paymentReference->id],
            [
                'user_id' => $user->user_id,
                'given_held' => 0,
                'reserved_held' => 0,
                'status' => $paymentReference->confirmed_at ? 'paid' : 'held',
                'held_at' => now(),
            ]
        );
        $hold->given_held = (int) $hold->given_held + $givenUsed;
        $hold->reserved_held = (int) $hold->reserved_held + $reservedUsed;
        $hold->save();

        if ($givenUsed + $reservedUsed > 0 && $paymentReference->credit_held_at === null) {
            $paymentReference->update(['credit_held_at' => now()]);
        }

        return $hold;
    }

    public function releasePaymentHold(
        PaymentReference $paymentReference,
        CreditReason $reason = CreditReason::BookingCancellation
    ): bool
    {
        $hold = CreditPaymentHold::query()
            ->where('payment_reference_id', $paymentReference->id)
            ->lockForUpdate()
            ->first();

        if (! $hold || $hold->status !== 'held') return false;

        $wallet = CreditWallet::query()
            ->where('user_id', $hold->user_id)
            ->lockForUpdate()
            ->firstOrFail();

        if ((int) $hold->given_held > 0) {
            $wallet->given_balance += (int) $hold->given_held;
            CreditTransaction::create([
                'user_id' => $hold->user_id,
                'type' => CreditType::Given->value,
                'direction' => CreditDirection::Credit->value,
                'amount' => (int) $hold->given_held,
                'reason' => $reason->value,
                'note' => null,
                'booking_id' => null,
                'created_by' => $hold->user_id,
                'balance_after' => (int) $wallet->given_balance,
                'created_at' => now(),
            ]);
        }

        if ((int) $hold->reserved_held > 0) {
            $wallet->reserved_balance += (int) $hold->reserved_held;
            CreditTransaction::create([
                'user_id' => $hold->user_id,
                'type' => CreditType::Reserved->value,
                'direction' => CreditDirection::Credit->value,
                'amount' => (int) $hold->reserved_held,
                'reason' => $reason->value,
                'note' => null,
                'booking_id' => null,
                'created_by' => $hold->user_id,
                'balance_after' => (int) $wallet->reserved_balance,
                'created_at' => now(),
            ]);
        }

        $wallet->save();
        $hold->update(['status' => 'released', 'released_at' => now()]);
        $paymentReference->update([
            'credit_status' => 'released',
            'credit_released_at' => now(),
        ]);

        return true;
    }

    public function quoteAndSpendForGuestCheckout(User $user, int $amountPhp, ?string $checkoutKey = null): array
    {
        if ($amountPhp < 0) {
            throw new InvalidArgumentException('Checkout amount cannot be negative.');
        }
        $minimumCash = max(1, (int) config('credit.qr_minimum_php', 1));

        $wallet = CreditWallet::query()->where('user_id', $user->user_id)->lockForUpdate()->first();
        $given = $wallet ? (int) $wallet->given_balance : 0;
        $reserved = $wallet ? (int) $wallet->reserved_balance : 0;
        $total = $given + $reserved;

        $cashDue = $amountPhp;
        $givenUsed = 0;
        $reservedUsed = 0;

        if ($amountPhp > 0) {
            $givenUsed = min($given, $amountPhp);
            $cashDue -= $givenUsed;
            $reservedUsed = min($reserved, $cashDue);
            $cashDue -= $reservedUsed;

            // Keep the QR usable: never leave a partial QR below the documented minimum.
            if ($cashDue > 0 && $cashDue < $minimumCash) {
                $neededFromCredit = $minimumCash - $cashDue;
                $availableCredit = $given - $givenUsed + $reserved - $reservedUsed;
                if ($availableCredit >= $neededFromCredit) {
                    $fromReserved = min($reserved - $reservedUsed, $neededFromCredit);
                    $reservedUsed += $fromReserved;
                    $neededFromCredit -= $fromReserved;
                    $fromGiven = min($given - $givenUsed, $neededFromCredit);
                    $givenUsed += $fromGiven;
                    $cashDue = max(0, $amountPhp - $givenUsed - $reservedUsed);
                }
            }
        }

        return [
            'given_used' => $givenUsed,
            'reserved_used' => $reservedUsed,
            'cash_due' => $cashDue,
            'cash_paid' => 0,
            'credit_total_available' => $total,
        ];
    }

    /**
     * Apply a booking reschedule's credit delta inside the caller's transaction.
     * Positive deltas refund credit; negative deltas debit it.
     */
    public function adjustForReschedule(
        User $user,
        \App\Models\Booking $booking,
        int $givenDelta,
        int $reservedDelta,
        string $note,
    ): ?array {
        if ($givenDelta === 0 && $reservedDelta === 0) {
            $wallet = CreditWallet::query()
                ->where('user_id', $user->user_id)
                ->lockForUpdate()
                ->first();

            return [
                'given' => (int) ($wallet?->given_balance ?? 0),
                'reserved' => (int) ($wallet?->reserved_balance ?? 0),
            ];
        }

        User::query()
            ->whereKey($user->user_id)
            ->lockForUpdate()
            ->firstOrFail();

        $wallet = CreditWallet::query()
            ->where('user_id', $user->user_id)
            ->lockForUpdate()
            ->first();

        if (! $wallet && ($givenDelta < 0 || $reservedDelta < 0)) {
            return null;
        }

        if (! $wallet) {
            $wallet = CreditWallet::create([
                'user_id' => $user->user_id,
                'given_balance' => 0,
                'reserved_balance' => 0,
            ]);
            $wallet = CreditWallet::query()
                ->whereKey($wallet->getKey())
                ->lockForUpdate()
                ->firstOrFail();
        }

        $givenBalance = (int) $wallet->given_balance + $givenDelta;
        $reservedBalance = (int) $wallet->reserved_balance + $reservedDelta;
        if ($givenBalance < 0 || $reservedBalance < 0) {
            return null;
        }

        $wallet->given_balance = $givenBalance;
        $wallet->reserved_balance = $reservedBalance;
        $wallet->save();

        foreach ([
            [
                'delta' => $givenDelta,
                'type' => CreditType::Given,
                'balance' => $givenBalance,
            ],
            [
                'delta' => $reservedDelta,
                'type' => CreditType::Reserved,
                'balance' => $reservedBalance,
            ],
        ] as $change) {
            if ($change['delta'] === 0) {
                continue;
            }

            CreditTransaction::create([
                'user_id' => $user->user_id,
                'type' => $change['type']->value,
                'direction' => $change['delta'] > 0
                    ? CreditDirection::Credit->value
                    : CreditDirection::Debit->value,
                'amount' => abs($change['delta']),
                'reason' => 'booking_reschedule',
                'note' => $note,
                'booking_id' => $booking->id,
                'created_by' => $user->user_id,
                'balance_after' => $change['balance'],
                'created_at' => now(),
            ]);
        }

        return [
            'given' => $givenBalance,
            'reserved' => $reservedBalance,
        ];
    }

    /**
     * Refund a paid booking to the credit type from which it was paid.
     *
     * This method locks the booking and is safe to call more than once.
     * It must be called inside the caller's DB transaction.
     */
    public function refundForCancellation(
        \App\Models\Booking $booking,
        ?User $user = null,
        ?User $actor = null,
    ): array
    {
        $locked = \App\Models\Booking::query()
            ->whereKey($booking->id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($locked->status === 'cancelled') {
            return [
                'refunded' => false,
                'given' => 0,
                'reserved' => 0,
                'qrph' => 0,
                'has_stored_split' => false,
            ];
        }

        $refund = $this->calculateCancellationRefund($locked, $user);
        $user = $refund['beneficiary'];
        unset($refund['beneficiary']);

        if (! $refund['refunded']) {
            return $refund;
        }

        $givenRefund = $refund['given'];
        $reservedRefund = $refund['reserved'];

        $wallet = CreditWallet::query()
            ->where('user_id', $user->user_id)
            ->lockForUpdate()
            ->first();

        if (! $wallet) {
            $wallet = CreditWallet::create([
                'user_id' => $user->user_id,
                'given_balance' => 0,
                'reserved_balance' => 0,
            ]);
            $wallet = CreditWallet::query()
                ->whereKey($wallet->getKey())
                ->lockForUpdate()
                ->firstOrFail();
        }

        if ($givenRefund > 0) {
            $wallet->given_balance = (int) $wallet->given_balance + $givenRefund;
            $wallet->save();
            CreditTransaction::create([
                'user_id' => $user->user_id,
                'type' => CreditType::Given->value,
                'direction' => CreditDirection::Credit->value,
                'amount' => $givenRefund,
                'reason' => CreditReason::BookingCancellation->value,
                'note' => null,
                'booking_id' => $locked->id,
                'created_by' => ($actor ?? $user)->user_id,
                'balance_after' => (int) $wallet->given_balance,
                'created_at' => now(),
            ]);
        }

        if ($reservedRefund > 0) {
            $wallet->reserved_balance = (int) $wallet->reserved_balance + $reservedRefund;
            $wallet->save();
            CreditTransaction::create([
                'user_id' => $user->user_id,
                'type' => CreditType::Reserved->value,
                'direction' => CreditDirection::Credit->value,
                'amount' => $reservedRefund,
                'reason' => CreditReason::BookingCancellation->value,
                'note' => null,
                'booking_id' => $locked->id,
                'created_by' => ($actor ?? $user)->user_id,
                'balance_after' => (int) $wallet->reserved_balance,
                'created_at' => now(),
            ]);
        }

        ActivityLogger::log(
            'booking.credit_refunded',
            "Refunded credits for cancelled booking #{$locked->id}: given ₱{$givenRefund}, reserved ₱{$reservedRefund}.",
            actor: $actor ?? $user,
            subject: $locked,
            properties: [
                'given_refunded' => $givenRefund,
                'reserved_refunded' => $reservedRefund,
                'qrph_refunded_as_reserved' => $refund['qrph'],
            ],
        );

        return $refund;
    }

    public function calculateCancellationRefund(
        \App\Models\Booking $booking,
        ?User $user = null,
    ): array {
        $locked = $booking;

        if ($locked->status === 'cancelled') {
            return [
                'refunded' => false,
                'given' => 0,
                'reserved' => 0,
                'qrph' => 0,
                'has_stored_split' => false,
                'beneficiary' => $user,
            ];
        }

        $givenUsed = (int) $locked->given_used;
        $reservedUsed = (int) $locked->reserved_used;
        $cashPaid = (int) $locked->cash_paid;
        $cashDue = (int) $locked->cash_due;
        $qrphUsed = $cashPaid > 0 ? $cashPaid : ($locked->status === 'paid' ? $cashDue : 0);

        $hasStoredSplit = $givenUsed > 0 || $reservedUsed > 0 || $cashPaid > 0 || $cashDue > 0;
        if (! $hasStoredSplit) {
            // Old bookings had no usable split. Preserve the old behavior:
            // the former total formula found no refundable amount.
            return [
                'refunded' => false,
                'given' => 0,
                'reserved' => 0,
                'qrph' => 0,
                'has_stored_split' => false,
                'beneficiary' => $user,
            ];
        }

        if (! $user) {
            $userId = $locked->user_id;
            if (! $userId && $locked->payment_reference_id) {
                $userId = \App\Models\PaymentReference::query()
                    ->whereKey($locked->payment_reference_id)
                    ->value('matched_credit_user_id');
            }
            $user = $userId ? User::query()->whereKey($userId)->first() : null;
        }

        if (! $user) {
            return [
                'refunded' => false,
                'given' => 0,
                'reserved' => 0,
                'qrph' => $qrphUsed,
                'has_stored_split' => true,
                'beneficiary' => null,
            ];
        }

        $givenRefund = $givenUsed;
        $reservedRefund = $reservedUsed + $qrphUsed;

        return [
            'refunded' => $givenRefund + $reservedRefund > 0,
            'given' => $givenRefund,
            'reserved' => $reservedRefund,
            'qrph' => $qrphUsed,
            'has_stored_split' => true,
            'beneficiary' => $user,
        ];
    }

    public function giveGivenCredit(
        User $recipient,
        int $amount,
        User $actor,
        ?string $note = null
    ): CreditTransaction {
        if ($amount < 1 || $amount > (int) config('credit.max_amount')) {
            throw new InvalidArgumentException(
                'Credit amount must be between 1 and ' . (int) config('credit.max_amount') . ' pesos.'
            );
        }

        if ((int) $recipient->user_id === (int) $actor->user_id) {
            throw new InvalidArgumentException('You cannot give credit to your own account.');
        }

        return DB::transaction(function () use ($recipient, $amount, $actor, $note) {
            User::query()
                ->whereKey($recipient->user_id)
                ->lockForUpdate()
                ->firstOrFail();

            $wallet = CreditWallet::query()
                ->where('user_id', $recipient->user_id)
                ->lockForUpdate()
                ->first();

            if (! $wallet) {
                $wallet = CreditWallet::create([
                    'user_id' => $recipient->user_id,
                    'given_balance' => 0,
                    'reserved_balance' => 0,
                ]);
                $wallet = CreditWallet::query()
                    ->whereKey($wallet->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $wallet->increment('given_balance', $amount);
            $wallet->refresh();

            return CreditTransaction::create([
                'user_id' => $recipient->user_id,
                'type' => CreditType::Given->value,
                'direction' => CreditDirection::Credit->value,
                'amount' => $amount,
                'reason' => CreditReason::AdminGrant->value,
                'note' => $note,
                'booking_id' => null,
                'created_by' => $actor->user_id,
                'balance_after' => $wallet->given_balance,
                'created_at' => now(),
            ]);
        });
    }
}
