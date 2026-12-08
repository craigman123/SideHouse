<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Booking;
use App\Services\UserAccessService;
use App\Support\QrCodeGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class CustomerController extends Controller
{
    public function index(): View
    {
        return view('admin.customers.index');
    }

    /**
     * Ranked customer list, most bookings first. A "customer" here is
     * an identity, not a booking row:
     *  - Registered users are grouped by their account (user_id).
     *  - Guests (no account — the guest-booking flow doesn't require
     *    login) have nothing to group by except what they typed in, so
     *    their bookings are clustered by shared email OR phone number,
     *    transitively: if booking A and B share an email, and B and C
     *    share a phone, A/B/C all count as the same guest.
     */
    public function data(): JsonResponse
    {
        $bookings = Booking::select([
                'id', 'user_id', 'customer_name', 'contact_number', 'email',
                'court_id', 'date', 'start_time', 'end_time', 'amount',
                'status', 'payment_method',
            ])
            ->with('court:id,name')
            ->get();

        $registered = $bookings->whereNotNull('user_id');
        $guests = $bookings->whereNull('user_id');

        $customers = collect();

        foreach ($registered->groupBy('user_id') as $userId => $rows) {
            $customers->push($this->buildCustomer('user-' . $userId, 'registered', $rows));
        }

        foreach ($this->clusterGuestBookings($guests) as $rows) {
            $customers->push($this->buildCustomer('guest-' . $rows->first()->id, 'guest', $rows));
        }

        $sorted = $customers
            ->sort(fn ($a, $b) => [$b['bookings_count'], $b['last_booking_date']] <=> [$a['bookings_count'], $a['last_booking_date']])
            ->values()
            ->map(function ($c, $i) {
                $c['rank'] = $i + 1;
                return $c;
            });

        return response()->json(['customers' => $sorted]);
    }

    public function bookingDetails(Request $request, Booking $booking, UserAccessService $access): JsonResponse
    {
        $booking->load(['court', 'slots', 'equipment.equipment', 'paymentReference.receipt']);

        $slots = $booking->slots
            ->sortBy([['date', 'asc'], ['start_time', 'asc']])
            ->values()
            ->map(fn ($slot) => [
                'date' => $slot->date?->toDateString(),
                'start_time' => substr((string) $slot->start_time, 0, 8),
                'end_time' => substr((string) $slot->end_time, 0, 8),
            ]);

        if ($slots->isEmpty()) {
            $slots = collect([[
                'date' => $booking->date?->toDateString(),
                'start_time' => substr((string) $booking->start_time, 0, 8),
                'end_time' => substr((string) $booking->end_time, 0, 8),
            ]]);
        }

        $durationMinutes = $slots->sum(function (array $slot): int {
            $start = Carbon::parse($slot['date'].' '.$slot['start_time'], 'Asia/Manila');
            $end = Carbon::parse($slot['date'].' '.$slot['end_time'], 'Asia/Manila');
            if ($end->lessThanOrEqualTo($start)) {
                $end->addDay();
            }

            return (int) $start->diffInMinutes($end);
        });

        $user = $request->user();
        $canViewPaymentDetails = in_array($access->effectiveRole($user, $request), ['admin', 'owner'], true)
            || $access->allows($user, 'customers.view_spending', $request);
        $canViewBookingDetails = $access->allows($user, 'bookings.view', $request);
        $canViewActivityActors = in_array($access->effectiveRole($user, $request), ['admin', 'owner'], true)
            || $access->allows($user, 'activity_logs.view', $request);

        $historyLogs = ActivityLog::query()
            ->where('subject_type', 'Booking')
            ->where('subject_id', (string) $booking->getKey())
            ->whereIn('action', ['booking.rescheduled', 'calendar.admin_override'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get(['action', 'user_name', 'created_at', 'properties']);

        $scheduleHistory = $historyLogs->map(function (ActivityLog $log) use ($canViewActivityActors): array {
            $properties = $log->properties ?? [];
            $isCreation = $log->action === 'calendar.admin_override'
                && empty($properties['old_time']);

            if ($log->action === 'booking.rescheduled') {
                $old = [
                    'date' => $properties['old_date'] ?? null,
                    'start_time' => $properties['old_start_time'] ?? null,
                    'end_time' => $properties['old_end_time'] ?? null,
                ];
                $new = [
                    'date' => $properties['new_date'] ?? null,
                    'start_time' => $properties['new_start_time'] ?? null,
                    'end_time' => $properties['new_end_time'] ?? null,
                ];
                $event = 'rescheduled';
            } else {
                $old = $this->scheduleFromOverride($properties['old_time'] ?? null);
                $new = $this->scheduleFromOverride($properties['new_time'] ?? null);
                $event = $isCreation ? 'created' : 'admin_override';
            }

            return [
                'event' => $event,
                'occurred_at' => $log->created_at?->toIso8601String(),
                ...($canViewActivityActors ? ['actor' => $log->user_name] : []),
                'old' => $old,
                'new' => $new,
            ];
        })->all();

        $paymentReference = $booking->paymentReference;
        $responseBooking = [
            'id' => $booking->getKey(),
            'court' => $booking->court?->name,
            'slots' => $slots->all(),
            'duration_minutes' => $durationMinutes,
            'status' => $booking->status,
            'hold_expires_at' => $booking->status === 'pending'
                ? $booking->expires_at?->toIso8601String()
                : null,
            'payment_status' => $paymentReference?->confirmed_at !== null
                ? 'paid'
                : ($booking->status === 'pending' ? 'pending' : $booking->status),
            'payment_method' => $paymentReference?->payment_method ?? $booking->payment_method,
            'amount' => (float) $booking->amount,
            'equipment' => $booking->equipment->map(fn ($line) => [
                'name' => $line->equipment?->name,
                'quantity' => $line->quantity,
            ])->values(),
            'notes' => $booking->notes,
            'source' => $booking->source,
            'created_at' => $booking->created_at?->toIso8601String(),
            'schedule_history' => $scheduleHistory,
        ];

        if ($canViewPaymentDetails) {
            $responseBooking['payment_reference'] = $paymentReference?->payment_reference ?? $paymentReference?->id;
        }

        $qr = null;
        if (
            $canViewPaymentDetails
            && $booking->status === 'pending'
            && $paymentReference?->qr_image_url
            && $paymentReference->qr_code_expires_at?->isFuture()
            && $this->isHttpsUrl($paymentReference->qr_image_url)
        ) {
            $qr = [
                'label' => 'Payment QR',
                'image_url' => $paymentReference->qr_image_url,
                'expires_at' => $paymentReference->qr_code_expires_at->toIso8601String(),
            ];
        } elseif (
            $canViewPaymentDetails
            && $canViewBookingDetails
            && $booking->status === 'paid'
            && $paymentReference?->receipt?->receipt_token
        ) {
            $svg = QrCodeGenerator::svg($paymentReference->receipt->receipt_token);
            $qr = [
                'label' => 'Receipt verification QR',
                'image_data' => 'data:image/svg+xml;base64,'.base64_encode($svg),
            ];
        }

        if ($qr !== null) {
            $responseBooking['qr'] = $qr;
        }

        return response()->json(['booking' => $responseBooking]);
    }

    private function scheduleFromOverride(mixed $schedule): array
    {
        if (! is_array($schedule)) {
            return ['date' => null, 'start_time' => null, 'end_time' => null];
        }

        return [
            'date' => $schedule['date'] ?? null,
            'start_time' => $schedule['start'] ?? null,
            'end_time' => $schedule['end'] ?? null,
        ];
    }

    private function isHttpsUrl(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_URL) !== false
            && strtolower((string) parse_url($value, PHP_URL_SCHEME)) === 'https';
    }

    private function normalizeEmail(?string $value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : mb_strtolower($value);
    }

    private function normalizePhone(?string $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value);
        return $digits === '' ? null : $digits;
    }

    /**
     * Union-find clustering of guest bookings by shared (normalized)
     * email or phone. Returns a list of booking collections, one per
     * distinct guest identity.
     */
    private function clusterGuestBookings(Collection $guests): array
    {
        $ids = $guests->pluck('id')->all();
        if (empty($ids)) {
            return [];
        }

        $parent = array_combine($ids, $ids);

        $find = function ($x) use (&$parent, &$find) {
            if ($parent[$x] !== $x) {
                $parent[$x] = $find($parent[$x]);
            }
            return $parent[$x];
        };
        $union = function ($a, $b) use (&$parent, $find) {
            $ra = $find($a);
            $rb = $find($b);
            if ($ra !== $rb) {
                $parent[$ra] = $rb;
            }
        };

        $seenByEmail = [];
        $seenByPhone = [];

        foreach ($guests as $booking) {
            $email = $this->normalizeEmail($booking->email);
            $phone = $this->normalizePhone($booking->contact_number);

            if ($email !== null) {
                if (isset($seenByEmail[$email])) {
                    $union($booking->id, $seenByEmail[$email]);
                } else {
                    $seenByEmail[$email] = $booking->id;
                }
            }

            if ($phone !== null) {
                if (isset($seenByPhone[$phone])) {
                    $union($booking->id, $seenByPhone[$phone]);
                } else {
                    $seenByPhone[$phone] = $booking->id;
                }
            }
        }

        $groups = [];
        foreach ($guests as $booking) {
            $groups[$find($booking->id)][] = $booking;
        }

        return array_map(fn ($rows) => collect($rows), array_values($groups));
    }

    private function buildCustomer(string $key, string $type, Collection $rows): array
    {
        $rows = $rows->sortByDesc(fn ($b) => $b->date->toDateString() . ' ' . $b->start_time)->values();
        $latest = $rows->first();
        $paidRows = $rows->where('status', 'paid');

        return [
            'key' => $key,
            'type' => $type,
            'name' => $latest->customer_name ?: ($type === 'registered' ? 'Registered User' : 'Guest'),
            'email' => $latest->email,
            'phone' => $latest->contact_number,
            'bookings_count' => $rows->count(),
            'total_spent' => round((float) $paidRows->sum('amount'), 2),
            'last_booking_date' => optional($latest->date)->toDateString(),
            'bookings' => $rows->map(fn ($b) => [
                'id' => $b->id,
                'court' => optional($b->court)->name ?? 'Court',
                'date' => optional($b->date)->format('M d, Y'),
                'time' => Carbon::parse($b->start_time)->format('g:i A') . ' – ' . Carbon::parse($b->end_time)->format('g:i A'),
                'amount' => (float) $b->amount,
                'status' => $b->status,
                'payment_method' => $b->payment_method,
            ])->all(),
        ];
    }
}
