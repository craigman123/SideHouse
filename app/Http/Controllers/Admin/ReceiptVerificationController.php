<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CourtBlock;
use App\Models\PaymentReference;
use App\Models\Receipt;
use App\Services\UserAccessService;
use App\Support\GuardSessionState;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;

class ReceiptVerificationController extends Controller
{
    private const NOT_FOUND_LIMIT = 5;

    public function verify(Request $request, UserAccessService $access): JsonResponse
    {
        $actor = $request->user();
        if (! $actor) {
            return response()->json(['message' => 'Sign in with an authorized staff account to check receipts.'], 401);
        }

        $realRole = $access->realRole($actor);
        $effectiveRole = $access->effectiveRole($actor, $request);

        $viewAs = $request->hasSession()
            ? $request->session()->get(GuardSessionState::key('view_as'))
            : null;
        if ($realRole === 'admin' && ($effectiveRole !== 'admin' || $viewAs !== null)) {
            return response()->json([
                'message' => 'Receipt checks are unavailable while Switch access is active. Switch back to your admin view.',
            ], 403);
        }

        if (! in_array($effectiveRole, ['admin', 'owner', 'staff'], true)) {
            return response()->json(['message' => 'Only admin, owner, and staff accounts can check receipts.'], 403);
        }

        if (! $access->allows($actor, 'bookings.view', $request)) {
            return response()->json(['message' => 'You do not have permission to view booking receipts.'], 403);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:128'],
        ]);
        $code = trim($validated['code']);
        if ($code === '') {
            return response()->json(['message' => 'Enter a receipt number or scan a receipt QR.'], 422);
        }

        $receipt = Receipt::query()
            ->where('receipt_number', $code)
            ->orWhere('receipt_token', $code)
            ->with(['paymentReference.bookings.court', 'paymentReference.bookings.slots'])
            ->first();

        if (! $receipt) {
            $key = 'receipt-check:not-found:'.$actor->user_id;
            if (RateLimiter::tooManyAttempts($key, self::NOT_FOUND_LIMIT)) {
                return response()->json([
                    'message' => 'Too many unrecognized receipt checks. Please try again in a minute.',
                ], 429);
            }

            RateLimiter::hit($key, 60);

            return response()->json([
                'state' => 'not_found',
                'label' => 'Not found',
                'message' => 'No receipt was found, or no receipt was issued for this payment.',
            ])->header('Cache-Control', 'no-store');
        }

        $paymentReference = $receipt->paymentReference;
        $bookings = $paymentReference?->bookings ?? collect();
        $now = CarbonImmutable::now('Asia/Manila');
        $invalidReason = $paymentReference
            ? $this->invalidReason($paymentReference, $bookings, $now)
            : 'unpaid';

        if ($invalidReason !== null) {
            return response()->json([
                'state' => 'not_valid',
                'label' => 'Not valid',
                'message' => 'This receipt is for a cancelled, expired, or unpaid booking.',
            ])->header('Cache-Control', 'no-store');
        }

        $schedules = $this->schedulesFor($bookings);
        $openPlayBlocks = $this->openPlayBlocksFor($schedules);
        $bookingDetails = $bookings->map(function ($booking) use ($openPlayBlocks, $now): array {
            $slotDetails = $this->schedulesFor(collect([$booking]))
                ->map(function (array $schedule) use ($booking, $openPlayBlocks, $now): array {
                    $openPlay = $this->matchingOpenPlay($schedule, $openPlayBlocks);
                    $start = $this->dateTime($schedule['date'], $schedule['start_time']);
                    $end = $this->dateTime($schedule['date'], $schedule['end_time']);
                    if ($end->lessThanOrEqualTo($start)) {
                        $end = $end->addDay();
                    }

                    return [
                        'type' => $openPlay ? 'open_play_join' : 'court_booking',
                        'type_label' => $openPlay ? 'Open play join' : 'Court booking',
                        'date' => $start->format('F j, Y'),
                        'time' => $start->format('g:i A').' - '.(
                            $start->toDateString() === $end->toDateString()
                                ? $end->format('g:i A')
                                : $end->format('F j, g:i A')
                        ),
                        'open_play_title' => $openPlay?->title,
                        'is_past' => $end->lessThanOrEqualTo($now),
                    ];
                })->values();

            $isOpenPlayJoin = $slotDetails->contains(
                static fn (array $schedule): bool => $schedule['type'] === 'open_play_join',
            );

            return [
                'type' => $isOpenPlayJoin ? 'open_play_join' : 'court_booking',
                'type_label' => $isOpenPlayJoin ? 'Open play join' : 'Court booking',
                'court' => (string) ($booking->court?->name ?? 'Court'),
                'schedules' => $slotDetails->all(),
            ];
        })->values();

        $allSchedulesPast = $bookingDetails
            ->flatMap(static fn (array $booking): array => $booking['schedules'])
            ->isNotEmpty()
            && $bookingDetails
                ->flatMap(static fn (array $booking): array => $booking['schedules'])
                ->every(static fn (array $schedule): bool => $schedule['is_past']);
        $state = $allSchedulesPast ? 'already_past' : 'valid';
        $paidAt = $paymentReference->confirmed_at
            ->timezone('Asia/Manila')
            ->format('F j, Y g:i A');

        return response()->json([
            'state' => $state,
            'label' => $allSchedulesPast ? 'Already past' : 'Valid',
            'message' => $allSchedulesPast
                ? 'This receipt is valid; the booking date has passed.'
                : 'Receipt verified.',
            'receipt_number' => (string) $receipt->receipt_number,
            'amount_paid' => number_format((float) ($paymentReference->cash_paid ?: $paymentReference->amount), 2),
            'credits_applied' => number_format(
                (float) $paymentReference->given_used + (float) $paymentReference->reserved_used,
                2,
            ),
            'given_credits' => number_format((float) $paymentReference->given_used, 2),
            'reserved_credits' => number_format((float) $paymentReference->reserved_used, 2),
            'payment_method' => (float) $paymentReference->amount <= 0
                ? 'Credits'
                : ((string) $paymentReference->payment_method === 'qrph'
                    ? 'QR Ph'
                    : strtoupper((string) $paymentReference->payment_method)),
            'paid_at' => $paidAt,
            'customer_name' => (string) ($bookings->first()->customer_name ?? 'Customer'),
            'customer_email' => $this->maskEmail($bookings->first()->email ?? null),
            'customer_phone' => $this->maskPhone($bookings->first()->contact_number ?? null),
            'bookings' => $bookingDetails->all(),
        ])->header('Cache-Control', 'no-store');
    }

    private function invalidReason(PaymentReference $paymentReference, Collection $bookings, CarbonImmutable $now): ?string
    {
        if ($bookings->isEmpty()) {
            return 'unpaid';
        }

        if ($bookings->contains(static fn ($booking): bool => $booking->status === 'cancelled')) {
            return 'cancelled';
        }

        if (
            $bookings->contains(static fn ($booking): bool => $booking->status === 'expired')
            || (
                $paymentReference->confirmed_at === null
                && $paymentReference->qr_code_expires_at !== null
                && $paymentReference->qr_code_expires_at->lessThanOrEqualTo($now)
            )
            || (
                $paymentReference->confirmed_at === null
                && $bookings->contains(
                    static fn ($booking): bool => $booking->expires_at !== null
                        && $booking->expires_at->lessThanOrEqualTo($now),
                )
            )
        ) {
            return 'expired';
        }

        if (
            $paymentReference->confirmed_at === null
            || $bookings->contains(static fn ($booking): bool => $booking->status !== 'paid')
        ) {
            return 'unpaid';
        }

        return null;
    }

    private function schedulesFor(Collection $bookings): Collection
    {
        return $bookings->flatMap(static function ($booking): Collection {
            $activeSlots = $booking->slots->where('is_active', true);
            if ($activeSlots->isNotEmpty()) {
                return $activeSlots->map(static fn ($slot): array => [
                    'court_id' => (int) $booking->court_id,
                    'date' => $slot->date->toDateString(),
                    'start_time' => substr((string) $slot->start_time, 0, 8),
                    'end_time' => substr((string) $slot->end_time, 0, 8),
                ]);
            }

            return collect([[
                'court_id' => (int) $booking->court_id,
                'date' => $booking->date->toDateString(),
                'start_time' => substr((string) $booking->start_time, 0, 8),
                'end_time' => substr((string) $booking->end_time, 0, 8),
            ]]);
        })->values();
    }

    private function openPlayBlocksFor(Collection $schedules): Collection
    {
        if ($schedules->isEmpty()) {
            return collect();
        }

        $dates = $schedules->pluck('date')->sort()->values();
        $courtIds = $schedules->pluck('court_id')->filter()->unique()->values();

        return CourtBlock::query()
            ->where('type', 'open_play')
            ->whereDate('block_date', '>=', CarbonImmutable::parse($dates->first())->subDay()->toDateString())
            ->whereDate('block_date', '<=', $dates->last())
            ->where(static function ($query) use ($courtIds): void {
                $query->whereNull('court_id');
                if ($courtIds->isNotEmpty()) {
                    $query->orWhereIn('court_id', $courtIds);
                }
            })
            ->orderBy('start_time')
            ->get(['court_id', 'title', 'block_date', 'start_time', 'end_time']);
    }

    private function matchingOpenPlay(array $schedule, Collection $blocks): ?CourtBlock
    {
        $slotStart = $this->dateTime($schedule['date'], $schedule['start_time']);
        $slotEnd = $this->dateTime($schedule['date'], $schedule['end_time']);
        if ($slotEnd->lessThanOrEqualTo($slotStart)) {
            $slotEnd = $slotEnd->addDay();
        }

        foreach ($blocks as $block) {
            if ($block->court_id !== null && (int) $block->court_id !== $schedule['court_id']) {
                continue;
            }

            $blockDate = $block->block_date->toDateString();
            $eventStart = $this->dateTime($blockDate, (string) $block->start_time);
            $eventEnd = $this->dateTime($blockDate, (string) $block->end_time);
            if ($eventEnd->lessThanOrEqualTo($eventStart)) {
                $eventEnd = $eventEnd->addDay();
            }

            if ($slotStart->lessThan($eventEnd) && $slotEnd->greaterThan($eventStart)) {
                return $block;
            }
        }

        return null;
    }

    private function dateTime(string $date, string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($date.' '.substr($time, 0, 8), 'Asia/Manila');
    }

    private function maskEmail(?string $email): string
    {
        $email = trim((string) $email);
        if ($email === '' || ! str_contains($email, '@')) {
            return 'Not provided';
        }

        [$local, $domain] = explode('@', $email, 2);

        return $local !== '' && $domain !== ''
            ? substr($local, 0, 1).'***@'.$domain
            : 'Not provided';
    }

    private function maskPhone(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
        if (strlen($digits) < 5) {
            return $digits === '' ? 'Not provided' : '***';
        }

        return '***-***-'.substr($digits, -4);
    }
}
