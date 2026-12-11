<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\CourtBlock;
use App\Models\CreditWallet;
use App\Models\PaymentReference;
use App\Models\User;
use App\Support\ActivityLogger;
use App\Support\NotificationService;
use App\Services\CouponRedemptionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class BookingCancellationService
{
    public function cancelOne(
        Booking $booking,
        ?User $actor,
        string $actorRole,
        ?string $reason = null,
    ): array {
        $reason = $reason === null ? null : trim($reason);
        $reason = $reason === '' ? null : $reason;

        $result = DB::transaction(function () use ($booking, $actor, $actorRole, $reason): array {
            $paymentReference = $booking->payment_reference_id
                ? PaymentReference::query()->whereKey($booking->payment_reference_id)->lockForUpdate()->first()
                : null;
            $locked = Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();

            $role = $this->normalizeRole($actorRole);
            $rejection = $this->cancellationRejection($locked, $role);
            if ($rejection !== null) {
                return $rejection;
            }

            $wasPaid = $locked->status === 'paid';
            $refund = ['given' => 0, 'reserved' => 0, 'qrph' => 0, 'has_stored_split' => false];
            $beneficiary = $locked->user;
            if (! $beneficiary && $paymentReference?->matched_credit_user_id) {
                $beneficiary = User::query()->whereKey($paymentReference->matched_credit_user_id)->first();
            }

            if ($wasPaid) {
                $refund = app(CreditService::class)->refundForCancellation($locked, $beneficiary, $actor);
            } elseif ($paymentReference) {
                app(CreditService::class)->releasePaymentHold($paymentReference);
                app(CouponRedemptionService::class)->releaseForUnpaidPayment($paymentReference);
            }

            $wallet = $beneficiary
                ? CreditWallet::query()->where('user_id', $beneficiary->user_id)->lockForUpdate()->first()
                : null;

            $locked->update(['status' => 'cancelled']);
            $locked->slots()->update(['is_active' => false]);

            $details = $this->bookingDetails($locked, $wasPaid, $refund, $reason);
            $this->logCancellation($locked, $actor, $role, $reason, $refund);

            return [
                'status' => 'cancelled',
                'bookings' => [$details],
                'given_balance' => (int) ($wallet?->given_balance ?? 0),
                'reserved_balance' => (int) ($wallet?->reserved_balance ?? 0),
            ];
        });

        if ($result['status'] === 'cancelled') {
            $this->notifyAfterCommit($result['bookings'], $this->normalizeRole($actorRole));
        }

        return $result;
    }

    public function previewOne(Booking $booking, string $actorRole): array
    {
        return DB::transaction(function () use ($booking, $actorRole): array {
            $paymentReference = $booking->payment_reference_id
                ? PaymentReference::query()->whereKey($booking->payment_reference_id)->lockForUpdate()->first()
                : null;
            $locked = Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            $role = $this->normalizeRole($actorRole);
            $rejection = $this->cancellationRejection($locked, $role);

            if ($rejection !== null) {
                return $rejection;
            }

            $refund = ['given' => 0, 'reserved' => 0];
            if ($locked->status === 'paid') {
                $beneficiary = $locked->user;
                if (! $beneficiary && $paymentReference?->matched_credit_user_id) {
                    $beneficiary = User::query()->whereKey($paymentReference->matched_credit_user_id)->first();
                }

                $refund = app(CreditService::class)->calculateCancellationRefund($locked, $beneficiary);
            }

            return [
                'status' => 'preview',
                'refund_given' => (int) ($refund['given'] ?? 0),
                'refund_reserved' => (int) ($refund['reserved'] ?? 0),
            ];
        });
    }

    public function cancelGuestCheckout(Booking $booking): array
    {
        $result = DB::transaction(function () use ($booking): array {
            $paymentReference = $booking->payment_reference_id
                ? PaymentReference::query()->whereKey($booking->payment_reference_id)->lockForUpdate()->first()
                : null;

            $siblings = Booking::query()
                ->where('status', 'pending')
                ->when(
                    $paymentReference,
                    fn ($query) => $query->where('payment_reference_id', $paymentReference->id),
                    fn ($query) => $query->whereKey($booking->id),
                )
                ->lockForUpdate()
                ->get();

            if ($siblings->isNotEmpty() && $paymentReference) {
                app(CreditService::class)->releasePaymentHold($paymentReference);
                app(CouponRedemptionService::class)->releaseForUnpaidPayment($paymentReference);
            }

            $details = [];
            foreach ($siblings as $sibling) {
                $sibling->update(['status' => 'cancelled']);
                $sibling->slots()->update(['is_active' => false]);

                $details[] = $this->bookingDetails(
                    $sibling,
                    false,
                    ['given' => 0, 'reserved' => 0, 'qrph' => 0, 'has_stored_split' => false],
                    null,
                );
                $this->logCancellation($sibling, null, 'guest', null, []);
            }

            return ['bookings' => $details];
        });

        if ($result['bookings'] !== []) {
            $this->notifyAfterCommit($result['bookings'], 'guest');
        }

        return ['status' => 'cancelled', 'cancelled' => count($result['bookings'])];
    }

    private function bookingHasNotEnded(Booking $booking): bool
    {
        $date = $booking->date->toDateString();
        $start = substr((string) $booking->start_time, 0, 8);
        $end = substr((string) $booking->end_time, 0, 8);
        $endAt = CarbonImmutable::parse($date.' '.$end, 'Asia/Manila');
        if ($end <= $start) {
            $endAt = $endAt->addDay();
        }

        return $endAt->isAfter(now('Asia/Manila'));
    }

    private function cancellationRejection(Booking $booking, string $role): ?array
    {
        if ($booking->status === 'cancelled') {
            return ['status' => 'already_cancelled'];
        }

        if (! in_array($booking->status, ['pending', 'paid'], true)) {
            return ['status' => 'not_cancellable'];
        }

        $activePaymentHolds = app(ActivePaymentHoldService::class);
        if (in_array($role, ['staff', 'admin', 'owner'], true)
            && $activePaymentHolds->isActive($booking)) {
            return [
                'status' => 'active_payment_hold',
                'message' => $activePaymentHolds->message($booking),
            ];
        }

        if ($role === 'customer') {
            $timezone = (string) config('app.timezone', 'Asia/Manila');
            $now = now($timezone);
            $startAt = $booking->startAt($timezone);

            if ($startAt->lte($now)) {
                return ['status' => 'past'];
            }

            if (! $booking->canBeCancelledByCustomer($now)) {
                return [
                    'status' => 'too_late_to_cancel',
                    'message' => 'Bookings can only be cancelled at least 1 hour before the start time.',
                ];
            }
        }

        if ($role === 'staff') {
            if (! $this->bookingHasNotEnded($booking)) {
                return ['status' => 'past'];
            }

            if ($this->isOpenPlayBooking($booking)) {
                return ['status' => 'open_play'];
            }
        }

        return null;
    }

    private function isOpenPlayBooking(Booking $booking): bool
    {
        if ($booking->court_block_id) {
            $linkedBlock = CourtBlock::query()->whereKey($booking->court_block_id)->lockForUpdate()->first();
            if ($linkedBlock?->type === 'open_play') {
                return true;
            }
        }

        $slots = $booking->slots()->where('is_active', true)->get();
        $dates = $slots->isNotEmpty()
            ? $slots->map(fn ($slot): string => $slot->date->toDateString())->all()
            : [$booking->date->toDateString()];
        $firstDate = min($dates);
        $lastDate = max($dates);

        $events = CourtBlock::query()
            ->where('type', 'open_play')
            ->where(fn ($query) => $query->whereNull('court_id')->orWhere('court_id', $booking->court_id))
            ->whereDate('block_date', '>=', CarbonImmutable::parse($firstDate, 'Asia/Manila')->subDay()->toDateString())
            ->whereDate('block_date', '<=', CarbonImmutable::parse($lastDate, 'Asia/Manila')->addDay()->toDateString())
            ->lockForUpdate()
            ->get();

        foreach ($events as $event) {
            if (app(OpenPlayAvailability::class)
                ->participantBookings($event, (int) $booking->court_id)
                ->contains(fn (Booking $participant): bool => (int) $participant->id === (int) $booking->id)) {
                return true;
            }
        }

        return false;
    }

    private function bookingDetails(Booking $booking, bool $wasPaid, array $refund, ?string $reason): array
    {
        $booking->loadMissing(['court', 'user']);
        $user = $booking->user;

        return [
            'booking_id' => (int) $booking->id,
            'customer_name' => (string) ($booking->customer_name ?: $user?->name ?: ''),
            'recipient_email' => $booking->email ?: $user?->email,
            'recipient_name' => (string) ($booking->customer_name ?: $user?->name ?: ''),
            'user_id' => $booking->user_id ? (int) $booking->user_id : null,
            'court' => (string) ($booking->court?->name ?: 'Court'),
            'date' => $booking->date->toDateString(),
            'start_time' => substr((string) $booking->start_time, 0, 5),
            'end_time' => substr((string) $booking->end_time, 0, 5),
            'was_paid' => $wasPaid,
            'refund_given' => (int) ($refund['given'] ?? 0),
            'refund_reserved' => (int) ($refund['reserved'] ?? 0),
            'reason' => $reason,
        ];
    }

    private function logCancellation(
        Booking $booking,
        ?User $actor,
        string $role,
        ?string $reason,
        array $refund,
    ): void {
        $given = (int) ($refund['given'] ?? 0);
        $reserved = (int) ($refund['reserved'] ?? 0);
        $court = $booking->court?->name ?? 'Court';
        $description = sprintf(
            'Booking #%d for %s on %s %s-%s cancelled by %s%s. Given refund: %d; reserved refund: %d.',
            $booking->id,
            $court,
            $booking->date->toDateString(),
            substr((string) $booking->start_time, 0, 5),
            substr((string) $booking->end_time, 0, 5),
            $actor?->name ?? 'Guest',
            $reason ? '; reason: '.$reason : '',
            $given,
            $reserved,
        );
        $properties = [
            'actor_role' => $role,
            'reason' => $reason,
            'booking_id' => (int) $booking->id,
            'court_id' => (int) $booking->court_id,
            'court' => $court,
            'date' => $booking->date->toDateString(),
            'start_time' => substr((string) $booking->start_time, 0, 5),
            'end_time' => substr((string) $booking->end_time, 0, 5),
            'given_refunded' => $given,
            'reserved_refunded' => $reserved,
            'qrph_refunded_as_reserved' => (int) ($refund['qrph'] ?? 0),
        ];

        if (in_array($role, ['staff', 'admin', 'owner'], true)) {
            ActivityLogger::logStrict('booking.cancelled', $description, actor: $actor, subject: $booking, properties: $properties);
            return;
        }

        ActivityLogger::log('booking.cancelled', $description, actor: $actor, subject: $booking, properties: $properties);
    }

    private function notifyAfterCommit(array $bookings, string $actorRole): void
    {
        DB::afterCommit(function () use ($bookings, $actorRole): void {
            $cancelledBy = in_array($actorRole, ['staff', 'admin', 'owner'], true) ? 'the venue' : 'you';

            foreach ($bookings as $booking) {
                if (! $booking['user_id']) {
                    continue;
                }

                $summary = $this->refundSummary($booking);
                $body = sprintf(
                    'Your booking at %s on %s from %s to %s was cancelled by %s.%s',
                    $booking['court'],
                    $booking['date'],
                    $booking['start_time'],
                    $booking['end_time'],
                    $cancelledBy,
                    $summary ? ' '.$summary : '',
                );

                try {
                    NotificationService::bookingStatus(
                        $booking['user_id'],
                        $booking['booking_id'],
                        'Booking cancelled',
                        $body,
                    );
                } catch (Throwable $exception) {
                    Log::error('Booking cancellation in-app notification failed.', [
                        'booking_id' => $booking['booking_id'],
                        'exception' => get_class($exception),
                    ]);
                }
            }

            $first = collect($bookings)->first(fn (array $booking): bool => (bool) $booking['recipient_email']);
            if (! $first) {
                Log::warning('Booking cancellation email skipped because no recipient email is available.', [
                    'booking_ids' => array_column($bookings, 'booking_id'),
                ]);
                return;
            }

            try {
                \App\Jobs\SendBookingCancellationEmail::dispatch(
                    $first['recipient_email'],
                    $first['recipient_name'],
                    $bookings,
                    $cancelledBy,
                    $first['reason'],
                );
            } catch (Throwable $exception) {
                Log::error('Booking cancellation email dispatch failed.', [
                    'booking_ids' => array_column($bookings, 'booking_id'),
                    'exception' => get_class($exception),
                ]);
            }
        });
    }

    private function refundSummary(array $booking): string
    {
        if (! $booking['was_paid']) {
            return '';
        }

        if ($booking['refund_given'] + $booking['refund_reserved'] === 0) {
            return 'No credit refund was recorded.';
        }

        return sprintf(
            'Credit refund: %d given credit and %d reserved credit.',
            $booking['refund_given'],
            $booking['refund_reserved'],
        );
    }

    private function normalizeRole(string $role): string
    {
        return $role === 'user' ? 'customer' : $role;
    }
}
