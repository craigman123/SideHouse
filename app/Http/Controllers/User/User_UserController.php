<?php

namespace App\Http\Controllers\User;

use App\Exceptions\DuplicateOpenPlayBookingException;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingSlot;
use App\Models\BusinessSetting;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\CourtClosure;
use App\Models\CustomerCoupon;
use App\Models\CreditWallet;
use App\Models\Equipment;
use App\Models\Membership;
use App\Models\OpenPlayResultPlayer;
use App\Models\PaymentReference as PaymentReferenceModel;
use App\Models\SpecificDateTimeClosure;
use App\Services\CreditService;
use App\Services\BookingAvailabilityService;
use App\Services\CourtBlockClosureAvailability;
use App\Services\CourtConflictService;
use App\Services\BookingRescheduleService;
use App\Services\BookingAvailabilityVersion;
use App\Services\CouponRedemptionService;
use App\Services\LumiSuggestionService;
use App\Services\OpenPlayAvailability;
use App\Support\ActivityLogger;
use App\Support\BookingHours;
use App\Support\GuardSessionState;
use App\Support\PaymentWindows;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class User_UserController extends Controller
{
    // Operating hours, step length, and min/max duration now come from
    // BookingHours (backed by the business_settings table) everywhere in
    // this controller, matching GuestBookingController — this used to
    // keep its own hardcoded copy of these values, which meant an admin
    // changing the schedule silently desynced the two booking flows.

    public function dashboard()
    {
        $bookings = auth()->user()->bookings()
            ->orderBy('date', 'desc')
            ->orderBy('start_time', 'desc')
            ->get();

        return view('user.dashboard', [
            'bookings' => $bookings,
            'userName' => auth()->user()->name,
        ]);
    }

    public function createBooking(Request $request)
    {
        $courts = Court::where('status', 'active')
            ->orderBy('name')
            ->get();

        // book_blade.php / book.js already read data-closed-weekdays and
        // data-closure-dates to grey out closed dates on the calendar —
        // this controller just wasn't supplying them, so the calendar
        // silently fell back to "nothing is ever closed" via the blade's
        // ?? [] / ?? collect() defaults. Mirrors
        // GuestBookingController::landing()'s scoping: closures that are
        // either store-wide (court_id null) or specific to whichever
        // court ends up selected. The user picker lets them switch
        // between courts (unlike the guest widget's single-court flow),
        // so closures for every active court are included rather than
        // just the first one.
        $courtIds = $courts->pluck('id');

        $closureDates = CourtClosure::upcoming()
            ->where(function ($query) use ($courtIds) {
                $query->whereNull('court_id');
                if ($courtIds->isNotEmpty()) {
                    $query->orWhereIn('court_id', $courtIds);
                }
            })
            ->pluck('date')
            ->map(fn ($date) => $date->toDateString())
            ->unique()
            ->values();

        // See GuestBookingController::landing() for why this is
        // display-only: storeBooking() below is the actual source of
        // truth for what a slot costs.
        $settings = BusinessSetting::current();

        // Load the user's credit wallet so the booking page can show
        // the "Use my credits" section without an extra round-trip.
        $creditWallet = CreditWallet::where('user_id', auth()->id())->first();
        $creditBalance = $creditWallet ? [
            'given'    => (int) $creditWallet->given_balance,
            'reserved' => (int) $creditWallet->reserved_balance,
            'total'    => (int) $creditWallet->given_balance + (int) $creditWallet->reserved_balance,
        ] : null;

        $couponsEnabled = (bool) config('coupons.enabled');
        $availableCoupons = collect();
        if ($couponsEnabled) {
            $today = Carbon::now('Asia/Manila')->toDateString();
            $availableCoupons = CustomerCoupon::query()
                ->with('plan')
                ->where('user_id', auth()->id())
                ->where('status', CustomerCoupon::STATUS_AVAILABLE)
                ->where(function ($query) use ($today) {
                    $query->whereNull('expires_at')
                        ->orWhereDate('expires_at', '>=', $today);
                })
                ->orderBy('expires_at')
                ->orderBy('id')
                ->get();
        }

        $deepLink = $this->bookingDeepLink($request, $courts);
        if ($request->query('source') === 'lumi') {
            $request->session()->put(GuardSessionState::key('lumi_suggestions_seen'), true);
        }

        return view('user.bookings.book', [
            'userName'            => auth()->user()->name,
            'userPhone'           => auth()->user()->phone_number ?? '',
            'courts'              => $courts,
            'openHour'            => BookingHours::openHour(),
            'closeHour'           => BookingHours::closeHour(),
            'minDuration'         => BookingHours::minDurationHours(),
            'maxDuration'         => BookingHours::maxDurationHours(),
            'stepMinutes'         => BookingHours::stepMinutes(),
            'closedWeekdays'      => BookingHours::closedWeekdays(),
            'closureDates'        => $closureDates,
            'peakStartHour'       => $settings->hasPeakPricing() ? $settings->peak_start_hour : null,
            'peakEndHour'         => $settings->hasPeakPricing() ? $settings->peak_end_hour : null,
            'peakAdjustmentType'  => $settings->hasPeakPricing() ? $settings->peak_adjustment_type : null,
            'peakAdjustmentValue' => $settings->hasPeakPricing() ? $settings->peak_adjustment_value : null,
            'creditBalance'       => $creditBalance,
            'couponsEnabled'      => $couponsEnabled,
            'availableCoupons'    => $availableCoupons,
            'deepLink'            => $deepLink,
        ]);
    }

    private function bookingDeepLink(Request $request, $courts): array
    {
        $timezone = (string) config('lumi.timezone', 'Asia/Manila');
        $rawDate = $request->query('date');
        $date = null;
        if (is_string($rawDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate)) {
            $parsedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $rawDate, new \DateTimeZone($timezone));
            $parseErrors = \DateTimeImmutable::getLastErrors();
            if ($parsedDate
                && ($parseErrors === false || ($parseErrors['warning_count'] === 0 && $parseErrors['error_count'] === 0))
                && $parsedDate->format('Y-m-d') === $rawDate
                && $rawDate >= Carbon::now($timezone)->toDateString()) {
                $date = $rawDate;
            }
        }

        $rawTime = $request->query('time');
        $time = is_string($rawTime)
            && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $rawTime)
            && ((int) substr($rawTime, 3, 2) % max(1, BookingHours::stepMinutes())) === 0
                ? $rawTime
                : null;
        if ($date === Carbon::now($timezone)->toDateString() && $time !== null) {
            $requestedStart = Carbon::createFromFormat('Y-m-d H:i', $date.' '.$time, $timezone);
            if ($requestedStart->lessThanOrEqualTo(Carbon::now($timezone)->addHour())) {
                $time = null;
            }
        }

        $courtId = null;
        if ($request->query->has('court')) {
            $rawCourt = $request->query('court');
            if (! is_string($rawCourt) || ! ctype_digit($rawCourt)) {
                return ['date' => null, 'time' => null, 'court_id' => null, 'court_block_id' => null];
            }
            $courtId = $courts->first(fn (Court $court) => (int) $court->id === (int) $rawCourt)?->id;
            if ($courtId === null) {
                return ['date' => null, 'time' => null, 'court_id' => null, 'court_block_id' => null];
            }
        } elseif ($date !== null && $time !== null) {
            $courtId = $courts->first()?->id;
        }

        if ($date === null) {
            $time = null;
        }

        $courtBlockId = null;
        $rawCourtBlockId = $request->query('court_block_id');
        if ($date !== null && $time !== null && $courtId !== null
            && is_string($rawCourtBlockId) && ctype_digit($rawCourtBlockId)) {
            $openPlay = CourtBlock::query()
                ->whereKey((int) $rawCourtBlockId)
                ->where('type', 'open_play')
                ->whereDate('block_date', $date)
                ->where(fn ($query) => $query->whereNull('court_id')->orWhere('court_id', $courtId))
                ->first();
            if ($openPlay && substr((string) $openPlay->start_time, 0, 5) === $time) {
                $courtBlockId = (int) $openPlay->id;
            }
        }

        return [
            'date' => $date,
            'time' => $time,
            'court_id' => $courtId === null ? null : (int) $courtId,
            'court_block_id' => $courtBlockId,
        ];
    }

    /**
     * Full booking history for the signed-in user: paginated, filterable
     * by status (all/pending/paid/cancelled) via ?status=.
     */
    public function myBookings(Request $request)
    {
        $status = $request->query('status', 'all');

        $bookings = Booking::where('user_id', auth()->id())
            ->with(['court', 'slots'])
            ->status($status)
            ->orderByDesc('date')
            ->orderByDesc('start_time')
            ->paginate(10)
            ->withQueryString();

        return view('user.bookings.index', [
            'bookings' => $bookings,
            'status'   => $status,
            'userName' => auth()->user()->name,
        ]);
    }

    public function bookingsCalendarFeed(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'start' => ['nullable', 'required_with:end', 'date_format:Y-m-d'],
            'end' => ['nullable', 'required_with:start', 'date_format:Y-m-d', 'after_or_equal:start'],
        ]);

        $rangeStart = isset($validated['start'])
            ? Carbon::createFromFormat('Y-m-d', $validated['start'], 'Asia/Manila')->startOfDay()
            : Carbon::now('Asia/Manila')->startOfMonth();
        $rangeEnd = isset($validated['end'])
            ? Carbon::createFromFormat('Y-m-d', $validated['end'], 'Asia/Manila')->endOfDay()
            : $rangeStart->copy()->endOfMonth();

        $rangeDays = $rangeStart->copy()->startOfDay()->diffInDays($rangeEnd->copy()->startOfDay()) + 1;
        if ($rangeDays > 62) {
            return response()->json([
                'code' => 'range_too_large',
                'message' => 'The calendar range may not exceed 62 days.',
            ], 422);
        }

        $bookings = Booking::query()
            ->where('user_id', auth()->id())
            ->where('status', '!=', 'cancelled')
            ->whereBetween('date', [$rangeStart->toDateString(), $rangeEnd->toDateString()])
            ->with(['court', 'paymentReference.receipt'])
            ->orderBy('date')
            ->orderBy('start_time')
            ->get()
            ->map(function (Booking $booking): array {
                $date = $booking->date->toDateString();
                $start = Carbon::parse($date . ' ' . $booking->start_time, 'Asia/Manila');
                $end = Carbon::parse($date . ' ' . $booking->end_time, 'Asia/Manila');
                if ($end->lessThanOrEqualTo($start)) {
                    $end->addDay();
                }

                return [
                    'id' => $booking->id,
                    'booking_code' => $booking->paymentReference?->receipt?->receipt_number ?? 'Booking #' . $booking->id,
                    'court' => $booking->court?->name ?? 'Court ' . $booking->court_id,
                    'date' => $date,
                    'start' => $start->format('H:i'),
                    'end' => $end->format('H:i'),
                    'start_at' => $start->toIso8601String(),
                    'end_at' => $end->toIso8601String(),
                    'amount' => (float) $booking->amount,
                    'given_used' => (int) $booking->given_used,
                    'reserved_used' => (int) $booking->reserved_used,
                    'cash_paid' => (int) $booking->cash_paid,
                    'status' => $booking->status,
                ];
            })
            ->values();

        return response()->json([
            'start' => $rangeStart->toDateString(),
            'end' => $rangeEnd->toDateString(),
            'bookings' => $bookings,
        ]);
    }

    public function bookingsBusyFeed(Request $request): JsonResponse
    {
        $range = $this->validatedMyBookingsRange($request);
        if ($range instanceof JsonResponse) {
            return $range;
        }

        $rangeStart = $range['start'];
        $rangeEnd = $range['end'];
        $timezone = 'Asia/Manila';
        $userId = (int) auth()->id();
        $slotDateStart = $rangeStart->copy()->subDay()->toDateString();
        $slotDateEnd = $rangeEnd->toDateString();
        $ignoreBookingId = $request->filled('ignore_booking_id')
            ? (int) $request->input('ignore_booking_id')
            : null;
        $courts = Court::query()->orderBy('id')->get(['id', 'name']);
        $busyRanges = [];
        $openPlayAvailability = app(OpenPlayAvailability::class);
        $openPlayRegistrations = Booking::query()
            ->where('user_id', $userId)
            ->whereNotIn('status', ['cancelled', 'expired'])
            ->whereHas('courtBlock', fn ($query) => $query
                ->where('type', 'open_play')
                ->whereDate('block_date', '>=', $slotDateStart)
                ->whereDate('block_date', '<=', $slotDateEnd))
            ->get(['id', 'court_id', 'court_block_id']);
        $removedRegistrationIds = OpenPlayResultPlayer::query()
            ->whereIn('booking_id', $openPlayRegistrations->pluck('id'))
            ->where('is_active', false)
            ->pluck('booking_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $openPlayRegistrationsByBlockAndCourt = $openPlayRegistrations
            ->reject(fn (Booking $registration) => in_array(
                (int) $registration->id,
                $removedRegistrationIds,
                true
            ))
            ->keyBy(fn (Booking $registration) => $registration->court_block_id . '|' . $registration->court_id);

        $appendRange = function (
            ?int $courtId,
            Carbon $start,
            Carbon $end,
            string $type,
            ?CourtBlock $openPlayBlock = null
        ) use (
            &$busyRanges,
            $courts,
            $rangeStart,
            $rangeEnd,
            $openPlayAvailability,
            $openPlayRegistrationsByBlockAndCourt
        ): void {
            if (! ($start->lessThan($rangeEnd) && $end->greaterThan($rangeStart))) {
                return;
            }

            $affectedCourts = $courtId === null
                ? $courts
                : $courts->filter(fn (Court $court) => (int) $court->id === $courtId);

            foreach ($affectedCourts as $court) {
                $entry = [
                    'court' => $court->name,
                    'start' => $start->toIso8601String(),
                    'end' => $end->toIso8601String(),
                    'type' => $type,
                ];
                if ($type === 'open_play' && $openPlayBlock !== null) {
                    $capacity = max(0, (int) $openPlayBlock->max_players);
                    $entry += [
                        'open_play_id' => (int) $openPlayBlock->getKey(),
                        'slots_left' => max(
                            0,
                            $capacity - $openPlayAvailability->participantCount(
                                $openPlayBlock,
                                (int) $court->id
                            )
                        ),
                        'capacity' => $capacity,
                        'join_url' => route('book.index', [
                            'date' => $start->toDateString(),
                            'time' => $start->format('H:i'),
                            'court' => (int) $court->id,
                            'court_block_id' => (int) $openPlayBlock->getKey(),
                        ]),
                        'joined' => $openPlayRegistrationsByBlockAndCourt->has(
                            $openPlayBlock->getKey() . '|' . $court->id
                        ),
                        'registration_id' => $openPlayRegistrationsByBlockAndCourt->get(
                            $openPlayBlock->getKey() . '|' . $court->id
                        )?->id,
                    ];
                }
                $key = implode('|', [$entry['court'], $entry['start'], $entry['end'], $entry['type']]);
                $busyRanges[$key] = $entry;
            }
        };

        $slotBookings = Booking::query()
            ->whereNotIn('status', ['cancelled', 'expired'])
            ->whereNull('court_block_id')
            ->when($ignoreBookingId !== null, fn ($query) => $query->where('id', '!=', $ignoreBookingId))
            ->whereHas('slots', fn ($query) => $query
                ->where('is_active', true)
                ->whereDate('date', '>=', $slotDateStart)
                ->whereDate('date', '<=', $slotDateEnd))
            ->with(['slots' => fn ($query) => $query
                ->where('is_active', true)
                ->whereDate('date', '>=', $slotDateStart)
                ->whereDate('date', '<=', $slotDateEnd)])
            ->get(['id', 'court_id', 'source']);

        foreach ($slotBookings as $booking) {
            $type = $booking->source === 'walk_in' ? 'walk_in' : 'booked';
            foreach ($booking->slots as $slot) {
                $date = substr((string) $slot->getRawOriginal('date'), 0, 10);
                $start = Carbon::parse($date . ' ' . $slot->start_time, $timezone);
                $end = Carbon::parse($date . ' ' . $slot->end_time, $timezone);
                if ($end->lessThanOrEqualTo($start)) {
                    $end->addDay();
                }
                $courtId = $slot->court_id === null ? (int) $booking->court_id : (int) $slot->court_id;
                $appendRange($courtId, $start, $end, $type);
            }
        }

        $legacyBookings = Booking::query()
            ->whereNotIn('status', ['cancelled', 'expired'])
            ->whereNull('court_block_id')
            ->when($ignoreBookingId !== null, fn ($query) => $query->where('id', '!=', $ignoreBookingId))
            ->whereDoesntHave('slots')
            ->whereDate('date', '>=', $slotDateStart)
            ->whereDate('date', '<=', $slotDateEnd)
            ->get(['court_id', 'source', 'date', 'start_time', 'end_time']);

        foreach ($legacyBookings as $booking) {
            $date = $booking->date?->toDateString() ?? substr((string) $booking->getRawOriginal('date'), 0, 10);
            $start = Carbon::parse($date . ' ' . $booking->start_time, $timezone);
            $end = Carbon::parse($date . ' ' . $booking->end_time, $timezone);
            if ($end->lessThanOrEqualTo($start)) {
                $end->addDay();
            }
            $type = $booking->source === 'walk_in' ? 'walk_in' : 'booked';
            $appendRange((int) $booking->court_id, $start, $end, $type);
        }

        $availability = app(CourtBlockClosureAvailability::class);
        $blocks = CourtBlock::query()
            ->whereNotIn('type', ['closed', 'maintenance'])
            ->whereDate('block_date', '>=', $slotDateStart)
            ->whereDate('block_date', '<=', $slotDateEnd)
            ->get();

        foreach ($blocks as $block) {
            [$start, $end] = $availability->blockInterval($block);
            $type = $block->type === 'open_play' ? 'open_play' : 'blocked';
            $appendRange(
                $block->court_id === null ? null : (int) $block->court_id,
                Carbon::instance($start),
                Carbon::instance($end),
                $type,
                $type === 'open_play' ? $block : null,
            );
        }

        foreach ($courts as $court) {
            for ($day = $rangeStart->copy()->startOfDay(); $day->lessThanOrEqualTo($rangeEnd); $day->addDay()) {
                if (in_array($day->dayOfWeek, BookingHours::closedWeekdays(), true)) {
                    $appendRange(
                        (int) $court->id,
                        $day->copy()->startOfDay(),
                        $day->copy()->addDay()->startOfDay(),
                        'closed',
                    );
                }
                foreach ($availability->closedRangesForDate((int) $court->id, $day->toDateString()) as $closedRange) {
                    $start = Carbon::parse($day->toDateString() . ' ' . $closedRange['start'], $timezone);
                    $end = Carbon::parse($day->toDateString() . ' ' . $closedRange['end'], $timezone);
                    if ($end->lessThanOrEqualTo($start)) {
                        $end->addDay();
                    }
                    $type = $closedRange['type'] === 'maintenance' ? 'maintenance' : 'closed';
                    $appendRange((int) $court->id, $start, $end, $type);
                }
            }
        }

        $courtClosures = CourtClosure::query()
            ->whereDate('date', '>=', $rangeStart->toDateString())
            ->whereDate('date', '<=', $rangeEnd->toDateString())
            ->get(['court_id', 'date']);
        foreach ($courtClosures as $closure) {
            $start = Carbon::parse($closure->date->toDateString(), $timezone)->startOfDay();
            $appendRange(
                $closure->court_id === null ? null : (int) $closure->court_id,
                $start,
                $start->copy()->addDay(),
                'closed',
            );
        }

        $specificClosures = SpecificDateTimeClosure::query()
            ->whereDate('date', '>=', $rangeStart->toDateString())
            ->whereDate('date', '<=', $rangeEnd->toDateString())
            ->get(['date', 'time_closing']);
        foreach ($specificClosures as $closure) {
            $date = $closure->date->toDateString();
            $start = Carbon::parse($date . ' ' . substr((string) $closure->time_closing, 0, 5), $timezone);
            $appendRange(null, $start, $start->copy()->addDay()->startOfDay(), 'closed');
        }

        $items = array_values($busyRanges);
        usort($items, fn (array $left, array $right) => strcmp($left['start'], $right['start']));

        return response()->json([
            'start' => $rangeStart->toDateString(),
            'end' => $rangeEnd->toDateString(),
            'busy_ranges' => $items,
        ]);
    }

    public function batchMoveOptions(Request $request): JsonResponse
    {
        $range = $this->validatedMyBookingsRange($request);
        if ($range instanceof JsonResponse) {
            return $range;
        }

        $userId = (int) auth()->id();
        $version = app(BookingAvailabilityVersion::class)->current();
        $cacheKey = 'booking-move-options-batch:' . $userId . ':' . $range['start']->toDateString()
            . ':' . $range['end']->toDateString() . ':v' . $version;

        $optionsByBooking = Cache::remember($cacheKey, now()->addSeconds(45), function () use ($range, $userId): array {
            $bookings = Booking::query()
                ->where('user_id', $userId)
                ->where('status', 'paid')
                ->whereNull('court_block_id')
                ->whereDate('date', '>=', now('Asia/Manila')->toDateString())
                ->whereDate('date', '<=', $range['end']->toDateString())
                ->with(['slots' => fn ($query) => $query
                    ->where('is_active', true)
                    ->orderBy('date')
                    ->orderBy('start_time')])
                ->orderBy('date')
                ->orderBy('start_time')
                ->limit(50)
                ->get();

            $result = [];
            $reschedule = app(BookingRescheduleService::class);
            foreach ($bookings as $booking) {
                $oldDate = $booking->date->toDateString();
                $oldStart = Carbon::parse($oldDate.' '.$booking->start_time, 'Asia/Manila');
                if ($oldStart->lessThanOrEqualTo(Carbon::now('Asia/Manila'))) {
                    continue;
                }

                $allowed = $reschedule->allowedSlots(
                    $booking,
                    $range['start']->copy()->startOfDay(),
                    $range['end']->copy()->endOfDay(),
                );
                if ($allowed !== []) {
                    $result[(string) $booking->id] = array_map(
                        fn (array $slot): array => [
                            'date' => $slot['date'],
                            'start_time' => $slot['start_time'],
                            'needs_extra' => false,
                        ],
                        $allowed,
                    );
                }
            }
            return $result;
        });

        return response()->json([
            'availability_version' => $version,
            'options' => $optionsByBooking,
        ]);
    }

    public function bookingMoveOptions(Request $request, Booking $booking): JsonResponse
    {
        abort_unless((int) $booking->user_id === (int) auth()->id(), 403);

        $range = $this->validatedMyBookingsRange($request);
        if ($range instanceof JsonResponse) {
            return $range;
        }

        $probe = $this->buildRescheduleQuote($booking, [
            'date' => $booking->date->copy()->addDay()->toDateString(),
            'start_time' => '12:00',
        ], false);
        $ineligibleCodes = [
            'booking_not_fully_paid',
            'booking_not_upcoming',
            'booking_not_reschedulable',
            'invalid_booking_duration',
            'invalid_booking_slots',
        ];
        if (in_array($probe['code'] ?? null, $ineligibleCodes, true)) {
            return response()->json(['code' => $probe['code']], 422);
        }

        $options = [];
        $allowed = app(BookingRescheduleService::class)->allowedSlots(
            $booking,
            $range['start']->copy()->startOfDay(),
            $range['end']->copy()->endOfDay(),
        );
        foreach ($allowed as $allowedSlot) {
            $quote = $this->buildRescheduleQuote($booking, $allowedSlot, false);
            if (isset($quote['code'])) {
                if (in_array($quote['code'], $ineligibleCodes, true)) {
                    return response()->json(['code' => $quote['code']], 422);
                }
                continue;
            }

            $options[] = [
                'date' => $allowedSlot['date'],
                'start_time' => $allowedSlot['start_time'],
                'needs_extra' => (int) $quote['extra'] > 0,
            ];
        }

        return response()->json(['options' => $options]);
    }

    /**
     * @return array{start: Carbon, end: Carbon}|JsonResponse
     */
    private function validatedMyBookingsRange(Request $request): array|JsonResponse
    {
        $validated = $request->validate([
            'start' => ['required', 'date_format:Y-m-d'],
            'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start'],
        ]);
        $start = Carbon::createFromFormat('Y-m-d', $validated['start'], 'Asia/Manila')->startOfDay();
        $end = Carbon::createFromFormat('Y-m-d', $validated['end'], 'Asia/Manila')->endOfDay();

        if ($start->diffInDays($end->copy()->startOfDay()) + 1 > 62) {
            return response()->json([
                'code' => 'range_too_large',
                'message' => 'The requested range may not exceed 62 days.',
            ], 422);
        }

        return ['start' => $start, 'end' => $end];
    }

    /**
     * Generate only plausible operating-hour starts; buildRescheduleQuote()
     * remains the authority for whether each candidate is actually valid.
     *
     * @return list<string>
     */
    private function rescheduleStartTimesForDate(Carbon $date): array
    {
        $openMinute = BookingHours::openHour() * 60;
        $closeMinute = BookingHours::closeHourForDate($date->toDateString()) * 60;
        $previousCloseMinute = BookingHours::closeHourForDate($date->copy()->subDay()->toDateString()) * 60;
        $ranges = $closeMinute > $openMinute
            ? [[$openMinute, min($closeMinute, 1440)]]
            : [[$openMinute, 1440]];
        if ($previousCloseMinute <= $openMinute) {
            $ranges[] = [0, min($previousCloseMinute, 1440)];
        }

        $step = max(1, BookingHours::stepMinutes());
        $times = [];
        foreach ($ranges as [$rangeStart, $rangeEnd]) {
            for ($minuteOfDay = $rangeStart; $minuteOfDay < $rangeEnd; $minuteOfDay++) {
                $minute = $minuteOfDay % 60;
                if ($minute % $step !== 0) {
                    continue;
                }
                $time = sprintf('%02d:%02d', intdiv($minuteOfDay, 60), $minute);
                $times[$time] = $time;
            }
        }

        return array_values($times);
    }

    public function bookingDetails(Booking $booking): JsonResponse
    {
        abort_unless((int) $booking->user_id === (int) auth()->id(), 404);

        $booking->loadMissing(['court', 'slots', 'paymentReference.receipt']);
        $paymentReference = $booking->paymentReference;
        $receipt = $paymentReference?->receipt;

        $date = $booking->date->toDateString();
        $start = Carbon::parse($date . ' ' . $booking->start_time, 'Asia/Manila');
        $end = Carbon::parse($date . ' ' . $booking->end_time, 'Asia/Manila');
        if ($end->lessThanOrEqualTo($start)) {
            $end->addDay();
        }

        $givenUsed = (int) $booking->given_used;
        $reservedUsed = (int) $booking->reserved_used;
        $cashPaid = (int) $booking->cash_paid;
        $qrImageData = $receipt?->receipt_token
            ? 'data:image/svg+xml;base64,' . base64_encode(\App\Support\QrCodeGenerator::svg($receipt->receipt_token))
            : $paymentReference?->qr_image_url;

        return response()->json([
            'booking_code' => $receipt?->receipt_number ?? 'Booking #' . $booking->id,
            'court' => $booking->court?->name ?? 'Court ' . $booking->court_id,
            'date' => $date,
            'start_time' => $start->format('H:i:s'),
            'end_time' => $end->format('H:i:s'),
            'duration_minutes' => $start->diffInMinutes($end),
            'status' => $booking->status,
            'amount' => (float) $booking->amount,
            'given_used' => $givenUsed,
            'reserved_used' => $reservedUsed,
            'cash_paid' => $cashPaid,
            'total_paid' => $givenUsed + $reservedUsed + $cashPaid,
            'payment_method' => $paymentReference?->payment_method ?? $booking->payment_method,
            'payment_reference' => $paymentReference?->payment_reference ?? $paymentReference?->id,
            'created_at' => $booking->created_at?->toIso8601String(),
            'qr_image_data' => $qrImageData,
            'can_cancel' => $booking->canBeCancelledByCustomer(),
            'within_cancel_window' => $booking->isWithinCustomerCancellationWindow(),
        ]);
    }

    public function openPlayRegistrationDetails(Booking $registration): JsonResponse
    {
        abort_unless((int) $registration->user_id === (int) auth()->id(), 404);

        $registration->loadMissing(['court', 'courtBlock', 'slots', 'paymentReference.receipt']);
        $openPlayBlock = $registration->courtBlock;
        abort_unless($openPlayBlock !== null && $openPlayBlock->type === 'open_play', 404);

        $paymentReference = $registration->paymentReference;
        $receipt = $paymentReference?->receipt;
        $date = $openPlayBlock->block_date->toDateString();
        $start = Carbon::parse($date . ' ' . $openPlayBlock->start_time, 'Asia/Manila');
        $end = Carbon::parse($date . ' ' . $openPlayBlock->end_time, 'Asia/Manila');
        if ($end->lessThanOrEqualTo($start)) {
            $end->addDay();
        }

        $givenUsed = (int) $registration->given_used;
        $reservedUsed = (int) $registration->reserved_used;
        $cashPaid = (int) $registration->cash_paid;
        $qrImageData = $receipt?->receipt_token
            ? 'data:image/svg+xml;base64,' . base64_encode(\App\Support\QrCodeGenerator::svg($receipt->receipt_token))
            : $paymentReference?->qr_image_url;
        $canCancel = $registration->canBeCancelledByCustomer();

        return response()->json([
            'booking_code' => $receipt?->receipt_number ?? 'Booking #' . $registration->id,
            'court' => $registration->court?->name ?? 'Court ' . $registration->court_id,
            'session_title' => $openPlayBlock->title ?: 'Open play',
            'date' => $date,
            'start_time' => $start->format('H:i:s'),
            'end_time' => $end->format('H:i:s'),
            'duration_minutes' => $start->diffInMinutes($end),
            'status' => $registration->status,
            'amount' => (float) $registration->amount,
            'given_used' => $givenUsed,
            'reserved_used' => $reservedUsed,
            'cash_paid' => $cashPaid,
            'total_paid' => $givenUsed + $reservedUsed + $cashPaid,
            'payment_method' => $paymentReference?->payment_method ?? $registration->payment_method,
            'payment_reference' => $paymentReference?->payment_reference ?? $paymentReference?->id,
            'qr_image_data' => $qrImageData,
            'join_url' => route('book.index', [
                'date' => $date,
                'time' => $start->format('H:i'),
                'court' => (int) $registration->court_id,
                'court_block_id' => (int) $openPlayBlock->getKey(),
            ]),
            'cancel_url' => route('user.bookings.cancel', ['booking' => $registration->id]),
            'cancel_preview_url' => route('user.bookings.cancel.preview', ['booking' => $registration->id]),
            'can_cancel' => $canCancel,
            'within_cancel_window' => $registration->isWithinCustomerCancellationWindow(),
        ]);
    }

    public function cancelBooking(Request $request, Booking $booking)
    {
        if ((int) $booking->user_id !== (int) auth()->id()) {
            if (! $request->expectsJson()) {
                abort(403, 'This booking does not belong to you.');
            }

            return response()->json([
                'message' => 'This booking does not belong to you.',
                'code' => 'not_owner',
            ], 403);
        }

        $user = auth()->user();
        $result = app(\App\Services\BookingCancellationService::class)
            ->cancelOne($booking, $user, 'customer');

        if ($result['status'] !== 'cancelled') {
            $message = match ($result['status']) {
                'already_cancelled' => 'This booking is already cancelled.',
                'past'      => 'Past bookings cannot be cancelled.',
                'too_late_to_cancel' => $result['message'] ?? 'Bookings can only be cancelled at least 1 hour before the start time.',
                default     => $result['message'] ?? 'This booking can no longer be cancelled.',
            };

            if (! $request->expectsJson()) {
                return redirect()->back()->with('error', $message);
            }

            return response()->json(['message' => $message, 'code' => $result['status']], 422);
        }

        $bookingDetails = $result['bookings'][0];
        $refundGiven = $bookingDetails['refund_given'];
        $refundReserved = $bookingDetails['refund_reserved'];
        $refundAmount = $refundGiven + $refundReserved;
        app(LumiSuggestionService::class)->forgetForUser((int) $user->user_id);
        session()->forget(GuardSessionState::key('lumi_suggestions_seen'));

        $message = $refundAmount > 0
            ? 'Booking cancelled. ₱' . number_format($refundGiven) . ' returned as given credit and ₱' . number_format($refundReserved) . ' returned as reserved credit.'
            : 'Booking cancelled.';

        if (! $request->expectsJson()) {
            return redirect()->back()->with('success', $message);
        }

        return response()->json([
            'message' => $message,
            'refunded_credit' => $refundGiven,
            'refunded_reserved_credit' => $refundReserved,
            'given_balance' => (int) $result['given_balance'],
            'reserved_balance' => (int) $result['reserved_balance'],
        ]);
    }

    public function previewCancelBooking(Booking $booking): JsonResponse
    {
        if ((int) $booking->user_id !== (int) auth()->id()) {
            return response()->json([
                'message' => 'This booking does not belong to you.',
                'code' => 'not_owner',
            ], 403);
        }

        $result = app(\App\Services\BookingCancellationService::class)
            ->previewOne($booking, 'customer');

        if ($result['status'] !== 'preview') {
            $message = match ($result['status']) {
                'already_cancelled' => 'This booking is already cancelled.',
                'past' => 'Past bookings cannot be cancelled.',
                'too_late_to_cancel' => $result['message'] ?? 'Bookings can only be cancelled at least 1 hour before the start time.',
                default => $result['message'] ?? 'This booking can no longer be cancelled.',
            };

            return response()->json(['message' => $message, 'code' => $result['status']], 422);
        }

        return response()->json([
            'refunded_credit' => $result['refund_given'],
            'refunded_reserved_credit' => $result['refund_reserved'],
        ]);
    }

    public function previewReschedule(Request $request, Booking $booking): JsonResponse
    {
        abort_unless((int) $booking->user_id === (int) auth()->id(), 403);

        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
        ]);

        $quote = DB::transaction(function () use ($booking, $validated): array {
            $locked = Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $locked->user_id === (int) auth()->id(), 403);

            return $this->buildRescheduleQuote($locked, $validated);
        });

        if (isset($quote['code'])) {
            return response()->json(['code' => $quote['code']], 422);
        }

        $extra = (int) $quote['extra'];
        $response = [
            'preview' => $extra > 0,
            'unchanged' => $quote['unchanged'],
            'message' => $quote['unchanged'] ? 'Booking is unchanged.' : null,
            'extra' => $extra,
            'reason' => $extra > 0 ? 'peak time' : null,
            'new_date' => $quote['new_start']->toDateString(),
            'new_start_time' => $quote['new_start']->format('H:i'),
            'new_end_time' => $quote['new_end']->format('H:i'),
            'new_price' => $quote['new_price'],
            'refunded_credit' => $quote['refund_given'],
            'refunded_reserved_credit' => $quote['refund_reserved'],
            'given_balance' => $quote['given_balance'],
            'reserved_balance' => $quote['reserved_balance'],
        ];
        if ($extra > 0) {
            $debitSplit = $this->splitRescheduleDebit($extra, (int) $quote['given_balance']);
            $response += [
                'old_date' => $quote['old_start']->toDateString(),
                'old_start_time' => $quote['old_start']->format('H:i'),
                'old_end_time' => $quote['old_end']->format('H:i'),
                'old_price' => (int) $quote['amount_paid'],
                'debit_credit' => $debitSplit['given'],
                'debit_reserved_credit' => $debitSplit['reserved'],
                'given_balance_after' => (int) $quote['given_balance'] - $debitSplit['given'],
                'reserved_balance_after' => (int) $quote['reserved_balance'] - $debitSplit['reserved'],
            ];
        }

        return response()->json($response);
    }

    public function rescheduleBooking(Request $request, Booking $booking): JsonResponse
    {
        abort_unless((int) $booking->user_id === (int) auth()->id(), 403);

        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
        ]);

        $user = auth()->user();
        $result = DB::transaction(function () use ($booking, $validated, $user): array {
            $locked = Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $locked->user_id === (int) $user->user_id, 403);

            $quote = $this->buildRescheduleQuote($locked, $validated);
            if (isset($quote['code'])) {
                return $quote;
            }

            if ($quote['unchanged']) {
                return [
                    'unchanged' => true,
                    'message' => 'Booking is unchanged.',
                    'booking' => $locked,
                    'given_balance' => $quote['given_balance'],
                    'reserved_balance' => $quote['reserved_balance'],
                ];
            }

            $givenUsed = (int) $locked->given_used;
            $reservedUsed = (int) $locked->reserved_used;
            $cashPaid = (int) $locked->cash_paid;
            $refundGiven = (int) $quote['refund_given'];
            $refundReserved = (int) $quote['refund_reserved'];
            $debitGiven = 0;
            $debitReserved = 0;

            if ($quote['extra'] > 0) {
                $debitSplit = $this->splitRescheduleDebit(
                    (int) $quote['extra'],
                    (int) $quote['given_balance']
                );
                $debitGiven = $debitSplit['given'];
                $debitReserved = $debitSplit['reserved'];
                $givenUsed += $debitGiven;
                $reservedUsed += $debitReserved;
            } elseif ($refundGiven + $refundReserved > 0) {
                $reservedUsedRefund = min($refundReserved, $reservedUsed);
                $cashRefund = $refundReserved - $reservedUsedRefund;
                if ($cashRefund > $cashPaid) {
                    return ['code' => 'invalid_payment_split'];
                }

                $givenUsed -= $refundGiven;
                $reservedUsed -= $reservedUsedRefund;
                $cashPaid -= $cashRefund;
            }

            $oldStart = $quote['old_start'];
            $oldEnd = $quote['old_end'];
            $newStart = $quote['new_start'];
            $newEnd = $quote['new_end'];
            $ledgerNote = sprintf(
                'Rescheduled from %s %s-%s to %s %s-%s.',
                $oldStart->toDateString(),
                $oldStart->format('H:i'),
                $oldEnd->format('H:i'),
                $newStart->toDateString(),
                $newStart->format('H:i'),
                $newEnd->format('H:i'),
            );
            $balances = app(CreditService::class)->adjustForReschedule(
                $user,
                $locked,
                $refundGiven - $debitGiven,
                $refundReserved - $debitReserved,
                $ledgerNote,
            );

            if ($balances === null) {
                return ['code' => 'insufficient_credit'];
            }

            foreach ($quote['windows'] as $window) {
                if (! $window['slot']) {
                    continue;
                }

                $window['slot']->update([
                    'date' => $window['start']->toDateString(),
                    'start_time' => $window['start']->format('H:i:s'),
                    'end_time' => $window['end']->format('H:i:s'),
                    'price' => $window['price'],
                ]);
            }

            $locked->update([
                'date' => $newStart->toDateString(),
                'start_time' => $newStart->format('H:i:s'),
                'end_time' => $newEnd->format('H:i:s'),
                'amount' => $quote['new_amount'],
                'given_used' => $givenUsed,
                'reserved_used' => $reservedUsed,
                'cash_paid' => $cashPaid,
            ]);

            ActivityLogger::log(
                'booking.rescheduled',
                "Booking #{$locked->id} moved from {$oldStart->toDateString()} {$oldStart->format('H:i')} "
                    . "to {$newStart->toDateString()} {$newStart->format('H:i')}. "
                    . "Credit refunded: given {$refundGiven}, reserved {$refundReserved}; "
                    . "credit debited: given {$debitGiven}, reserved {$debitReserved}.",
                actor: $user,
                subject: $locked,
                properties: [
                    'old_date' => $oldStart->toDateString(),
                    'old_start_time' => $oldStart->format('H:i:s'),
                    'old_end_time' => $oldEnd->format('H:i:s'),
                    'new_date' => $newStart->toDateString(),
                    'new_start_time' => $newStart->format('H:i:s'),
                    'new_end_time' => $newEnd->format('H:i:s'),
                    'refunded_given' => $refundGiven,
                    'refunded_reserved' => $refundReserved,
                    'debited_given' => $debitGiven,
                    'debited_reserved' => $debitReserved,
                ],
            );

            return [
                'unchanged' => false,
                'booking' => $locked,
                'given_balance' => $balances['given'],
                'reserved_balance' => $balances['reserved'],
                'refunded_given' => $refundGiven,
                'refunded_reserved' => $refundReserved,
                'debited_given' => $debitGiven,
                'debited_reserved' => $debitReserved,
                'new_price' => $quote['new_price'],
            ];
        });

        if (isset($result['code'])) {
            return response()->json(['code' => $result['code']], 422);
        }

        $updated = $result['booking'];

        return response()->json([
            'message' => $result['unchanged'] ? 'Booking is unchanged.' : 'Booking rescheduled.',
            'unchanged' => $result['unchanged'],
            'booking' => [
                'id' => $updated->id,
                'date' => $updated->date->toDateString(),
                'start_time' => $updated->start_time,
                'end_time' => $updated->end_time,
                'amount' => $updated->amount,
            ],
            'new_price' => $result['new_price'] ?? (int) round((float) $updated->amount),
            'refunded_credit' => $result['refunded_given'] ?? 0,
            'refunded_reserved_credit' => $result['refunded_reserved'] ?? 0,
            'debited_credit' => $result['debited_given'] ?? 0,
            'debited_reserved_credit' => $result['debited_reserved'] ?? 0,
            'given_balance' => $result['given_balance'],
            'reserved_balance' => $result['reserved_balance'],
        ]);
    }

    private function buildRescheduleQuote(Booking $booking, array $validated, bool $lockRows = true): array
    {
        if ($booking->status !== 'paid') {
            return ['code' => 'booking_not_fully_paid'];
        }

        $timezone = 'Asia/Manila';
        $oldDate = $booking->date->toDateString();
        $oldStart = Carbon::parse($oldDate . ' ' . $booking->start_time, $timezone);
        $oldEnd = Carbon::parse($oldDate . ' ' . $booking->end_time, $timezone);
        if ($oldEnd->lessThanOrEqualTo($oldStart)) {
            $oldEnd->addDay();
        }
        if ($oldStart->lessThanOrEqualTo(Carbon::now($timezone))) {
            return ['code' => 'booking_not_upcoming'];
        }

        $amountPaid = (int) $booking->given_used
            + (int) $booking->reserved_used
            + (int) $booking->cash_paid;
        if ($amountPaid <= 0 || $amountPaid !== (int) round((float) $booking->amount)) {
            return ['code' => 'booking_not_fully_paid'];
        }

        $newStart = Carbon::createFromFormat('Y-m-d H:i', $validated['date'] . ' ' . $validated['start_time'], $timezone);
        if ($newStart->lessThanOrEqualTo(Carbon::now($timezone))) {
            return ['code' => 'past_slot'];
        }

        $balances = $this->lockRescheduleBalances((int) $booking->user_id, $lockRows);
        if ($newStart->equalTo($oldStart)) {
            return [
                'unchanged' => true,
                'old_start' => $oldStart,
                'old_end' => $oldEnd,
                'new_start' => $newStart,
                'new_end' => $oldEnd->copy()->setDate(
                    (int) $newStart->format('Y'),
                    (int) $newStart->format('m'),
                    (int) $newStart->format('d'),
                ),
                'new_price' => $amountPaid,
                'new_amount' => (float) $booking->amount,
                'extra' => 0,
                'refund_given' => 0,
                'refund_reserved' => 0,
                'given_balance' => $balances['given'],
                'reserved_balance' => $balances['reserved'],
                'windows' => [],
            ];
        }

        $stepMinutes = BookingHours::stepMinutes();
        if ((int) $newStart->format('i') % $stepMinutes !== 0) {
            return ['code' => 'invalid_slot'];
        }

        if ($booking->court_block_id !== null) {
            return ['code' => 'booking_not_reschedulable'];
        }

        $durationSeconds = $oldEnd->getTimestamp() - $oldStart->getTimestamp();
        if ($durationSeconds <= 0) {
            return ['code' => 'invalid_booking_duration'];
        }
        $newEnd = $newStart->copy()->addSeconds($durationSeconds);

        $availability = app(BookingRescheduleService::class)->isSlotAvailable($booking, $newStart, $lockRows);
        if (! $availability['ok']) {
            return ['code' => $availability['code']];
        }

        $courtQuery = Court::query()->whereKey($booking->court_id);
        if ($lockRows) {
            $courtQuery->lockForUpdate();
        }
        $court = $courtQuery->firstOrFail();

        $slotsQuery = $booking->slots()
            ->where('is_active', true)
            ->orderBy('date')
            ->orderBy('start_time');
        if ($lockRows) {
            $slotsQuery->lockForUpdate();
        }
        $slots = $slotsQuery->get();

        $windows = [];
        if ($slots->isNotEmpty()) {
            foreach ($slots as $slot) {
                $slotDate = (string) $slot->getRawOriginal('date');
                $slotStart = Carbon::parse($slotDate . ' ' . $slot->start_time, $timezone);
                $slotEnd = Carbon::parse($slotDate . ' ' . $slot->end_time, $timezone);
                if ($slotEnd->lessThanOrEqualTo($slotStart)) {
                    $slotEnd->addDay();
                }

                $startOffset = $slotStart->getTimestamp() - $oldStart->getTimestamp();
                $endOffset = $slotEnd->getTimestamp() - $oldStart->getTimestamp();
                if ($startOffset < 0 || $endOffset <= $startOffset || $endOffset > $durationSeconds) {
                    return ['code' => 'invalid_booking_slots'];
                }

                $windows[] = [
                    'slot' => $slot,
                    'start' => $newStart->copy()->addSeconds($startOffset),
                    'end' => $newStart->copy()->addSeconds($endOffset),
                    'price' => 0.0,
                ];
            }
        } else {
            $stepSeconds = $stepMinutes * 60;
            for ($offset = 0; $offset < $durationSeconds; $offset += $stepSeconds) {
                $windowDuration = min($stepSeconds, $durationSeconds - $offset);
                $windows[] = [
                    'slot' => null,
                    'start' => $newStart->copy()->addSeconds($offset),
                    'end' => $newStart->copy()->addSeconds($offset + $windowDuration),
                    'price' => 0.0,
                ];
            }
        }

        $membership = Membership::with('plan')
            ->where('user_id', $booking->user_id)
            ->where('status', 'active')
            ->where('expiry_date', '>=', today()->toDateString())
            ->orderByDesc('expiry_date')
            ->first();
        $discountPercent = (float) ($membership?->plan?->discount_percent ?? 0);
        $settings = BusinessSetting::current();
        $courtAmount = 0.0;

        foreach ($windows as $index => $window) {
            $price = $this->bookingSlotAmount($court, $settings, $stepMinutes, $discountPercent, $window['start']);
            $windows[$index]['price'] = $price;
            $courtAmount += $price;
        }

        $equipmentAmount = $booking->equipment()->get()
            ->sum(fn ($line) => (float) $line->price_each * (int) $line->quantity);
        $newAmount = round($courtAmount + $equipmentAmount, 2);
        $newPrice = (int) round($newAmount);
        $extra = max(0, $newPrice - $amountPaid);
        $refund = max(0, $amountPaid - $newPrice);
        $refundGiven = min($refund, (int) $booking->given_used);
        $refundReserved = $refund - $refundGiven;

        if ($extra > $balances['given'] + $balances['reserved']) {
            return ['code' => 'insufficient_credit'];
        }

        return [
            'unchanged' => false,
            'old_start' => $oldStart,
            'old_end' => $oldEnd,
            'new_start' => $newStart,
            'new_end' => $newEnd,
            'new_amount' => $newAmount,
            'new_price' => $newPrice,
            'amount_paid' => $amountPaid,
            'extra' => $extra,
            'refund_given' => $refundGiven,
            'refund_reserved' => $refundReserved,
            'given_balance' => $balances['given'],
            'reserved_balance' => $balances['reserved'],
            'windows' => $windows,
        ];
    }

    /**
     * @return array{given: int, reserved: int}
     */
    private function splitRescheduleDebit(int $extra, int $givenBalance): array
    {
        $given = min($extra, $givenBalance);

        return [
            'given' => $given,
            'reserved' => $extra - $given,
        ];
    }

    private function lockRescheduleBalances(int $userId, bool $lockRows = true): array
    {
        if ($lockRows) {
            \App\Models\User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
        }
        $walletQuery = CreditWallet::query()->where('user_id', $userId);
        if ($lockRows) {
            $walletQuery->lockForUpdate();
        }
        $wallet = $walletQuery->first();

        return [
            'given' => (int) ($wallet?->given_balance ?? 0),
            'reserved' => (int) ($wallet?->reserved_balance ?? 0),
        ];
    }

    private function bookingSlotAmount(
        Court $court,
        BusinessSetting $settings,
        int $stepMinutes,
        float $discountPercent,
        Carbon $start,
    ): float {
        // Apply peak pricing per slot before membership discounting, matching checkout.
        $event = app(\App\Services\OpenPlayAvailability::class)->eventForSlot(
            (int) $court->id,
            $start->toDateString(),
            $start->format('H:i:s'),
            $start->copy()->addMinutes($stepMinutes)->format('H:i:s'),
        );

        return $event
            ? (float) $event->price_per_player
            : round(
                $settings->applyPeakAdjustment($court->hourly_rate, $start->hour)
                    * ($stepMinutes / 60)
                    * (1 - $discountPercent / 100),
                2,
            );
    }

    /**
     * Lets the checkout page's "waiting for payment" step poll for the
     * outcome of a pending GCash/Landbank booking. Unlike the guest
     * version (which has no session and relies on a poll_token), the
     * user is authenticated, so ownership alone gates this.
     */
    public function bookingStatus(Booking $booking)
    {
        abort_unless($booking->user_id === auth()->id(), 403);

        return response()->json([
            'status' => $booking->status,
        ]);
    }

    /**
     * Full-page replacement for the old "waiting for payment" modal —
     * see GuestBookingController::waiting()'s docblock for the reasoning
     * (accidental cancel-on-close, lost state on refresh). Ownership-
     * gated the same way bookingStatus()/cancelBooking() are, since the
     * user is authenticated and needs no poll_token.
     */
    public function waitingForPayment(Booking $booking)
    {
        abort_unless($booking->user_id === auth()->id(), 403);

        $booking->load('court');

        // Same reasoning as GuestBookingController::waiting() — a
        // multi-date checkout shares one payment_reference across
        // several Booking rows, so pull every sibling under the same
        // payment rather than showing just the one date this booking
        // row happens to be.
        $siblingBookings = Booking::where('payment_reference_id', $booking->payment_reference_id)
            ->orderBy('date')
            ->with('court')
            ->get();

        $paymentReference = \App\Models\PaymentReference::find($booking->payment_reference_id);

        return view('user.bookings.payment-waiting', [
            'booking'            => $booking,
            'userName'           => auth()->user()->name,
            'siblingBookings'    => $siblingBookings,
            'totalAmount'        => $paymentReference->amount ?? $siblingBookings->sum('amount'),
            'statusUrl'          => route('book.status', ['booking' => $booking->id]),
            'cancelUrl'          => route('user.bookings.cancel', ['booking' => $booking->id]),
            'bookUrl'            => route('book.index'),
        ]);
    }

    /**
     * Return existing (non-cancelled) bookings for a court on a given
     * date, so the front end can grey out taken hours. Returns each
     * booking's actual reserved hours (its booking_slots rows) rather
     * than its full start-to-end envelope, matching
     * GuestBookingController::availability() — a booking spanning
     * 4-5 PM and 9-10 PM shouldn't greay out the empty gap in between.
     * Older duration-only bookings (no slot rows) fall back to their
     * envelope.
     */
    public function availability(Request $request)
    {
        $validated = $request->validate([
            'court_id' => ['required', 'integer', 'exists:courts,id'],
            'date'     => ['required', 'date'],
        ]);

        return response()->json(app(BookingAvailabilityService::class)
            ->forCourtDate(
                (int) $validated['court_id'],
                $validated['date'],
                auth()->id() ? (int) auth()->id() : null,
                auth()->user()?->email,
            ));
    }

    /**
     * Active equipment plus how many of each are actually free across
     * every selected hour, mirroring GuestBookingController's version.
     * `slots.*` is "Y-m-d H:i" now (real date + time) — see
     * storeBooking()'s docblock for why.
     */
    public function equipmentAvailability(Request $request)
    {
        $validated = $request->validate([
            'slots'   => ['required', 'array', 'min:1'],
            'slots.*' => ['required', 'date_format:Y-m-d H:i', 'distinct'],
            'court_id' => ['required', 'integer', 'exists:courts,id'],
        ]);

        $stepMinutes = BookingHours::stepMinutes();

        $windows = collect($validated['slots'])->map(function ($key) use ($stepMinutes) {
            $start = Carbon::parse($key);
            $end   = $start->copy()->addMinutes($stepMinutes);
            return [$start->toDateString(), $start->format('H:i:s'), $end->format('H:i:s')];
        });

        if (! empty($validated['court_id'])) {
            foreach ($windows as $window) {
                $start = Carbon::parse($window[0].' '.$window[1], 'Asia/Manila');
                $end = Carbon::parse($window[0].' '.$window[2], 'Asia/Manila');
                if ($end->lessThanOrEqualTo($start)) $end->addDay();
                if (app(\App\Services\CourtBlockClosureAvailability::class)->firstClosedOverlap((int) $validated['court_id'], $start, $end)) {
                    return response()->json(['message' => 'This court is closed during one of the selected times.'], 422);
                }
            }
        }

        $equipment = Equipment::where('status', 'active')
            ->orderBy('category')
            ->orderBy('name')
            ->get();

        return response()->json([
            'equipment' => $equipment->map(function ($item) use ($windows) {
                $available = $windows
                    ->map(fn ($w) => $item->availableStock($w[0], $w[1], $w[2]))
                    ->min();

                return [
                    'id'        => $item->id,
                    'name'      => $item->name,
                    'category'  => $item->category,
                    'price'     => $item->price,
                    'available' => $available,
                ];
            }),
        ]);
    }

    /**
     * Computes a display-only quote with the same validation and pricing path
     * as checkout, without creating bookings, payment references, or holds.
     */
    public function quoteBooking(Request $request): JsonResponse
    {
        return $this->processBookingRequest($request, true);
    }

    /**
     * Creates the selected-date bookings and payment reference in one
     * transaction, recomputing the credit split and selected discount.
     */
    public function storeBooking(Request $request): JsonResponse
    {
        return $this->processBookingRequest($request, false);
    }

    private function processBookingRequest(Request $request, bool $quoteOnly): JsonResponse
    {
        $validated = $request->validate([
            'court_id'          => ['required', 'integer', 'exists:courts,id'],
            'court_block_id'    => ['nullable', 'integer', 'exists:court_blocks,id'],
            'date'              => ['required', 'date', 'after_or_equal:today'],
            'slots'             => ['required', 'array', 'min:1', 'max:60'],
            'slots.*'           => ['required', 'date_format:Y-m-d H:i', 'distinct'],
            'payment_method'    => ['nullable', 'in:qrph'],
            'contact_number'    => $quoteOnly
                ? ['nullable', 'string', 'max:30', 'regex:/^[0-9+\-\s()]{7,30}$/']
                : ['required', 'string', 'max:30', 'regex:/^[0-9+\-\s()]{7,30}$/'],
            // use_credit: 1/0 from the browser. The server recomputes the
            // actual split — this is only the user's intent toggle.
            'use_credit'        => ['nullable', 'boolean'],
            // idempotency_token: a random key the browser generates once
            // per checkout session. Used to deduplicate double-submits
            // the same way the guest flow does.
            'idempotency_token' => $quoteOnly
                ? ['nullable', 'string', 'min:32', 'max:128']
                : ['required', 'string', 'min:32', 'max:128'],
            'equipment'            => ['array'],
            'equipment.*.id'       => ['required_with:equipment', 'integer', 'exists:equipment,id'],
            'equipment.*.quantity' => ['required_with:equipment', 'integer', 'min:1', 'max:20'],
            'customer_coupon_id'   => ['nullable', 'integer'],
        ]);

        $couponId = isset($validated['customer_coupon_id']) ? (int) $validated['customer_coupon_id'] : null;
        if ($couponId !== null && ! config('coupons.enabled')) {
            return response()->json(['message' => 'Coupons are not currently available.'], 422);
        }

        $court = Court::findOrFail($validated['court_id']);
        $user  = auth()->user();

        $openHour    = BookingHours::openHour();
        $closeHour   = BookingHours::closeHour();
        $stepMinutes = BookingHours::stepMinutes();
        $overnight   = $closeHour <= $openHour;

        $slotWindows = [];
        foreach ($validated['slots'] as $key) {
            $start = Carbon::createFromFormat('Y-m-d H:i', $key, 'Asia/Manila');
            $end   = $start->copy()->addMinutes($stepMinutes);

            // The top-level `date` field is only validated as
            // today-or-later, and each slot carries its own real
            // calendar date — see GuestBookingController::resolveSlotGroups()
            // for why each one needs its own past-date check too.
            if ($start->lt(now())) {
                return response()->json([
                    'message' => "The {$start->format('M j, Y g:i A')} slot has already passed.",
                ], 422);
            }

            $sameDayOpen  = $start->copy()->startOfDay()->setTime($openHour, 0);
            $sameDayClose = $overnight
                ? $sameDayOpen->copy()->addDay()->setTime($closeHour, 0)
                : $start->copy()->startOfDay()->setTime($closeHour, 0);
            $withinSameDaySession = $start->gte($sameDayOpen) && $end->lte($sameDayClose);

            $withinPrevDaySession = false;
            if ($overnight) {
                $prevDayOpen  = $sameDayOpen->copy()->subDay();
                $prevDayClose = $prevDayOpen->copy()->addDay()->setTime($closeHour, 0);
                $withinPrevDaySession = $start->gte($prevDayOpen) && $end->lte($prevDayClose);
            }

            if (! $withinSameDaySession && ! $withinPrevDaySession) {
                return response()->json([
                    'message' => "The {$start->format('M j, Y g:i A')} slot falls outside operating hours.",
                ], 422);
            }

            $slotWindows[] = [$start, $end];
        }

        usort($slotWindows, fn ($a, $b) => $a[0]->lt($b[0]) ? -1 : 1);
        $openPlayAvailability = app(\App\Services\OpenPlayAvailability::class);
        try {
            $openPlay = $openPlayAvailability->eventForSelection(
                (int) $court->id,
                $slotWindows,
                isset($validated['court_block_id']) ? (int) $validated['court_block_id'] : null,
            );
        } catch (DuplicateOpenPlayBookingException $e) {
            return response()->json([
                'code' => 'open_play_already_booked',
                'message' => $e->getMessage(),
            ], 422);
        } catch (QueryException $e) {
            if (app(OpenPlayAvailability::class)->isDuplicateConstraintException($e)) {
                return response()->json([
                    'code' => 'open_play_already_booked',
                    'message' => OpenPlayAvailability::ALREADY_BOOKED_MESSAGE,
                ], 422);
            }
            throw $e;
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $groups = [];
        foreach ($slotWindows as $window) {
            $groups[$window[0]->toDateString()][] = $window;
        }
        if ($openPlay) {
            $groups = [$openPlay->block_date->toDateString() => $slotWindows];
        }
        ksort($groups);

        if ($couponId !== null) {
            if ($openPlay) {
                return response()->json(['message' => 'Coupons cannot be used for open play.'], 422);
            }
            if (count($groups) !== 1) {
                return response()->json(['message' => 'Coupons can only be used for a single-date checkout.'], 422);
            }
        }

        // Same formula as GuestBookingController::resolveSlotGroups() —
        // derived from the admin-configured min/max duration rather than
        // a fixed 1–3hr range, so the two flows agree on what's bookable.
        $minSlotsPerDate = max(1, (int) ceil(BookingHours::minDurationHours() * 60 / $stepMinutes));
        $maxSlotsPerDate = max(1, (int) floor(BookingHours::maxDurationHours() * 60 / $stepMinutes));

        foreach ($groups as $dateStr => $windows) {
            if (! $openPlay && (count($windows) < $minSlotsPerDate || count($windows) > $maxSlotsPerDate)) {
                return response()->json([
                    'message' => "Please select between {$minSlotsPerDate} and {$maxSlotsPerDate} slot(s) for "
                        . Carbon::parse($dateStr)->format('M j, Y') . '.',
                ], 422);
            }

            foreach ($windows as [$windowStart, $windowEnd]) {
                $windowDate = $windowStart->toDateString();
                if (BookingHours::isClosed($validated['court_id'], $windowDate)) {
                    return response()->json([
                        'message' => BookingHours::closedReason($validated['court_id'], $windowDate)
                            ?? ('This court is closed on '.Carbon::parse($windowDate)->format('M j, Y').'.'),
                    ], 422);
                }
                if (app(\App\Services\CourtBlockClosureAvailability::class)->firstClosedOverlap((int) $validated['court_id'], $windowStart, $windowEnd)) {
                    return response()->json(['message' => 'This court is closed during one of the selected times. Please choose another time.'], 422);
                }
            }
        }

        // Apply the signed-in user's active membership discount, if any,
        // to the court portion of the price (not equipment).
        $activeMembership = Membership::with('plan')
            ->where('user_id', auth()->id())
            ->where('status', 'active')
            ->where('expiry_date', '>=', today()->toDateString())
            ->orderByDesc('expiry_date')
            ->first();
        $discountPercent = $activeMembership?->plan?->discount_percent ?? 0;

        $settings = BusinessSetting::current();
        $slotAmountFor = fn (Carbon $start) => $this->bookingSlotAmount(
            $court,
            $settings,
            $stepMinutes,
            (float) $discountPercent,
            $start,
        );
        $slotBaseAmountFor = function (Carbon $start) use ($court, $settings, $stepMinutes) {
            return round(
                $settings->applyPeakAdjustment($court->hourly_rate, $start->hour)
                    * ($stepMinutes / 60),
                2
            );
        };

        $expiresAt = now()->addMinutes(PaymentWindows::BOOKING_EXPIRY_MINUTES);

        try {
            $result = DB::transaction(function () use (
                $validated, $court, $user, $groups, $slotWindows, $slotAmountFor,
                $slotBaseAmountFor, $discountPercent, $expiresAt, $couponId, $quoteOnly
            ) {
                // See GuestBookingController::store() for why this lock
                // is needed (closes the double-booking race between the
                // conflict check and the insert below).
                Court::where('id', $court->id)->lockForUpdate()->first();

                // Idempotency: if this checkout key was already committed
                // (e.g. a double-click or a network retry), return the
                // original bookings without creating duplicates or debiting
                // credits again. Same pattern as the guest flow.
                $checkoutKey = $quoteOnly ? null : hash('sha256', $validated['idempotency_token']);
                $existingReference = $checkoutKey === null
                    ? null
                    : PaymentReferenceModel::query()
                        ->where('credit_checkout_key', $checkoutKey)
                        ->lockForUpdate()
                        ->first();
                if ($existingReference) {
                    $existingBookings = Booking::where('payment_reference_id', $existingReference->id)
                        ->orderBy('date')
                        ->lockForUpdate()
                        ->get();
                    if ($existingBookings->isNotEmpty()) {
                        return [
                            'bookings'         => $existingBookings->all(),
                            'paymentReference' => $existingReference,
                            'isPaid'           => $existingReference->isConfirmed(),
                            'idempotent'       => true,
                        ];
                    }
                }

                $openPlayAvailability = app(\App\Services\OpenPlayAvailability::class);
                $openPlay = $openPlayAvailability->eventForSelection(
                    (int) $court->id,
                    $slotWindows,
                    isset($validated['court_block_id']) ? (int) $validated['court_block_id'] : null,
                );
                if ($openPlay) {
                    $openPlay = CourtBlock::query()->whereKey($openPlay->id)->lockForUpdate()->first();
                    if (! $openPlay || ! $openPlayAvailability->selectionMatchesEvent($openPlay, (int) $court->id, $slotWindows)) {
                        throw new \RuntimeException('This open play changed while you were booking. Please refresh and try again.');
                    }
                }

                $customerCoupon = null;
                if ($couponId !== null) {
                    $today = Carbon::now('Asia/Manila')->toDateString();
                    $customerCoupon = CustomerCoupon::query()
                        ->whereKey($couponId)
                        ->where('user_id', $user->user_id)
                        ->lockForUpdate()
                        ->first();

                    if (
                        ! $customerCoupon
                        || $customerCoupon->status !== CustomerCoupon::STATUS_AVAILABLE
                        || ($customerCoupon->expires_at !== null
                            && $customerCoupon->expires_at->toDateString() < $today)
                    ) {
                        throw new \RuntimeException('This coupon is no longer available. Choose another coupon or remove it.');
                    }
                }

                foreach ($groups as $dateStr => $windows) {
                    foreach ($windows as [$slotStart, $slotEnd]) {
                        $slotDate = $slotStart->toDateString();
                        $slotConflict = \App\Models\BookingSlot::whereHas('booking', function ($q) use ($court, $openPlay) {
                                $q->where('court_id', $court->id)
                                    ->whereNotIn('status', ['cancelled', 'expired'])
                                    ->whereNull('court_block_id');
                                if ($openPlay) {
                                    $q->whereNull('payment_reference_id')
                                        ->where(fn ($source) => $source->whereNull('source')->orWhereNotIn('source', ['online', 'walk_in']));
                                }
                            })
                            ->whereDate('date', $slotDate)
                            ->where('start_time', '<', $slotEnd->format('H:i:s'))
                            ->where('end_time', '>', $slotStart->format('H:i:s'))
                            ->exists();

                        if (app(\App\Services\CourtBlockClosureAvailability::class)->firstClosedOverlap((int) $court->id, $slotStart, $slotEnd)) {
                            throw new \RuntimeException('This court is closed during one of the selected times. Please choose another time.');
                        }

                        $legacyQuery = Booking::where('court_id', $court->id)
                            ->whereDate('date', $slotDate)
                            ->whereNotIn('status', ['cancelled', 'expired'])
                            ->whereNull('court_block_id')
                            ->whereDoesntHave('slots')
                            ->where('start_time', '<', $slotEnd->format('H:i:s'))
                            ->where('end_time', '>', $slotStart->format('H:i:s'));
                        if ($openPlay) {
                            $legacyQuery->whereNull('payment_reference_id')
                                ->where(fn ($source) => $source->whereNull('source')->orWhereNotIn('source', ['online', 'walk_in']));
                        }
                        $legacyConflict = $legacyQuery->exists();

                        if ($openPlay) {
                            if ($openPlayAvailability->joined($openPlay, (int) $court->id) >= (int) $openPlay->max_players) {
                                throw new \RuntimeException('Open play is full for one of the selected slots. Please choose another time.');
                            }
                            if ($slotConflict || $legacyConflict) {
                                throw new \RuntimeException('An ordinary booking already overlaps this open play.');
                            }
                            $openPlayAvailability->ensurePlayerCanBook(
                                $openPlay,
                                (int) $user->user_id,
                                $user->email,
                            );
                        } elseif ($slotConflict || $legacyConflict) {
                            throw new \RuntimeException('That slot was just taken. Please pick another time.');
                        }
                    }
                }

                $equipmentLines = collect($validated['equipment'] ?? []);
                $resolvedEquipment = [];
                $allWindows = collect($groups)->flatten(1);

                foreach ($equipmentLines as $line) {
                    $item = Equipment::where('id', $line['id'])->lockForUpdate()->first();

                    if ($item === null) {
                        throw new \RuntimeException('One of the selected rental items no longer exists.');
                    }

                    $minAvailable = $allWindows
                        ->map(fn ($w) => $item->availableStock($w[0]->toDateString(), $w[0]->format('H:i:s'), $w[1]->format('H:i:s')))
                        ->min();

                    if ($line['quantity'] > $minAvailable) {
                        throw new \RuntimeException("Only {$minAvailable} \"{$item->name}\" left for one of your selected hours — please adjust your rental.");
                    }

                    $resolvedEquipment[] = ['item' => $item, 'quantity' => $line['quantity']];
                }

                $courtAmount = $openPlay
                    ? (float) $openPlay->price_per_player
                    : collect($groups)->flatten(1)->sum(fn ($window) => $slotAmountFor($window[0]));
                $eligibleCourtSubtotal = $courtAmount;
                $cardSaving = 0.0;
                $couponSaving = 0.0;
                $appliedDiscount = 'none';
                $appliedSaving = 0.0;

                if (config('coupons.enabled')) {
                    $eligibleCourtSubtotal = $openPlay
                        ? (float) $openPlay->price_per_player
                        : collect($groups)->flatten(1)->sum(fn ($window) => $slotBaseAmountFor($window[0]));
                    $cardSaving = round(max(0, $eligibleCourtSubtotal - $courtAmount), 2);

                    if ($customerCoupon) {
                        $couponSaving = $customerCoupon->discount_type === 'percentage'
                            ? round($eligibleCourtSubtotal * (float) $customerCoupon->discount_value / 100, 2)
                            : min($eligibleCourtSubtotal, (float) $customerCoupon->discount_value);
                        $couponSaving = round(max(0, $couponSaving), 2);
                    }

                    if ($couponSaving > $cardSaving) {
                        $courtAmount = round($eligibleCourtSubtotal - $couponSaving, 2);
                        $appliedDiscount = 'coupon';
                        $appliedSaving = $couponSaving;
                    } elseif ($cardSaving > 0) {
                        $appliedDiscount = 'card';
                        $appliedSaving = $cardSaving;
                    }
                } elseif ($discountPercent > 0) {
                    $appliedDiscount = 'card';
                }

                $equipmentAmount = collect($resolvedEquipment)
                    ->sum(fn ($line) => $line['item']->price * $line['quantity']);
                $totalAmount = round($courtAmount + $equipmentAmount, 2);
                $totalPhp = (int) round($totalAmount);

                // Server-side credit split — the browser only sends
                // use_credit (0 or 1). The wallet is locked here so the
                // balance cannot change between the quote and the debit.
                // quoteAndSpendForGuestCheckout() does its own lockForUpdate()
                // internally; that is a no-op when the same row is already
                // locked in this transaction (PostgreSQL re-entrant lock).
                $split = [
                    'given_used'   => 0,
                    'reserved_used' => 0,
                    'cash_due'     => $totalPhp,
                    'cash_paid'    => 0,
                ];
                if ((bool) ($validated['use_credit'] ?? false)) {
                    $split = app(CreditService::class)->quoteAndSpendForGuestCheckout($user, $totalPhp);
                }
                $isPaid = $split['cash_due'] === 0;

                if ($quoteOnly) {
                    return [
                        'quoteOnly' => true,
                        'quote' => [
                            'court_subtotal' => round($eligibleCourtSubtotal, 2),
                            'card_saving' => round($cardSaving, 2),
                            'coupon_saving' => round($couponSaving, 2),
                            'applied_discount' => $appliedDiscount,
                            'applied_saving' => round($appliedSaving, 2),
                            'court_total' => round($courtAmount, 2),
                            'equipment_subtotal' => round($equipmentAmount, 2),
                            'total' => round($totalAmount, 2),
                            'given_used' => (int) $split['given_used'],
                            'reserved_used' => (int) $split['reserved_used'],
                            'qr_amount' => (int) $split['cash_due'],
                        ],
                    ];
                }

                $paymentReference = PaymentReferenceModel::create([
                    'payment_method'         => 'qrph',
                    'amount'                 => $split['cash_due'],
                    'given_used'             => $split['given_used'],
                    'reserved_used'          => $split['reserved_used'],
                    'cash_due'               => $split['cash_due'],
                    'cash_paid'              => 0,
                    'credit_checkout_key'    => $checkoutKey,
                    'confirmed_at'           => $isPaid ? now() : null,
                    'credit_status'          => $isPaid && ($split['given_used'] + $split['reserved_used'] > 0)
                        ? 'paid'
                        : (($split['given_used'] + $split['reserved_used'] > 0) ? 'held' : 'none'),
                    'matched_credit_user_id' => ($split['given_used'] + $split['reserved_used'] > 0)
                        ? $user->user_id
                        : null,
                ]);

                if ($customerCoupon && $appliedDiscount === 'coupon') {
                    app(CouponRedemptionService::class)->reserve(
                        $customerCoupon,
                        $paymentReference,
                        $eligibleCourtSubtotal,
                        $couponSaving,
                        $isPaid,
                    );
                }

                $bookings = [];
                $isFirstGroup = true;
                $netCourtSlotPrices = [];
                if ($appliedDiscount === 'coupon') {
                    $remainingCouponSavingsCents = (int) round($couponSaving * 100);
                    foreach ($slotWindows as [$slotStart]) {
                        $slotKey = $slotStart->format('Y-m-d H:i');
                        $baseSlotCents = (int) round($slotBaseAmountFor($slotStart) * 100);
                        $slotSavingCents = min($baseSlotCents, $remainingCouponSavingsCents);
                        $netCourtSlotPrices[$slotKey] = ($baseSlotCents - $slotSavingCents) / 100;
                        $remainingCouponSavingsCents -= $slotSavingCents;
                    }

                    if ($remainingCouponSavingsCents !== 0) {
                        throw new \RuntimeException('The coupon discount could not be applied to the selected court slots.');
                    }
                }

                // Running totals for distributing the credit split across
                // multiple booking rows — same bucketing as the guest flow.
                $remainingGiven    = (int) $split['given_used'];
                $remainingReserved = (int) $split['reserved_used'];
                $remainingCash     = (int) $split['cash_due'];

                foreach ($groups as $dateStr => $windows) {
                    $envelopeStart = $windows[0][0];
                    $envelopeEnd   = $windows[count($windows) - 1][1];
                    $dateAmount    = $openPlay
                        ? (float) $openPlay->price_per_player
                        : round(collect($windows)->sum(fn ($window) => $appliedDiscount === 'coupon'
                            ? $netCourtSlotPrices[$window[0]->format('Y-m-d H:i')]
                            : $slotAmountFor($window[0])), 2);
                    $grossBookingAmount = $isFirstGroup
                        ? round($dateAmount + ($totalAmount - $courtAmount), 2)
                        : $dateAmount;
                    $bookingPhp = (int) round($grossBookingAmount);

                    // Allocate credits greedily in given → reserved → cash
                    // order, same as GuestBookingController::store().
                    $allocatedGiven    = min($bookingPhp, $remainingGiven);
                    $remainingGiven   -= $allocatedGiven;
                    $bookingCashLeft   = $bookingPhp - $allocatedGiven;
                    $allocatedReserved = min($bookingCashLeft, $remainingReserved);
                    $remainingReserved -= $allocatedReserved;
                    $bookingCashLeft  -= $allocatedReserved;
                    $allocatedCashDue  = min($bookingCashLeft, $remainingCash);
                    $remainingCash    -= $allocatedCashDue;

                    $booking = Booking::create([
                        'user_id'              => auth()->id(),
                        'customer_name'        => $user->name,
                        'contact_number'       => $validated['contact_number'],
                        'email'                => $user->email,
                        'court_id'             => $court->id,
                        'court_block_id'       => $openPlay?->id,
                        'payment_reference_id' => $paymentReference->id,
                        'payment_method'       => 'qrph',
                        'date'                 => $dateStr,
                        'start_time'           => $envelopeStart->format('H:i:s'),
                        'end_time'             => $envelopeEnd->format('H:i:s'),
                        'given_used'           => $allocatedGiven,
                        'reserved_used'        => $allocatedReserved,
                        'cash_due'             => $allocatedCashDue,
                        'cash_paid'            => $isPaid ? 0 : 0,
                        // See GuestBookingController::store() for why
                        // equipment cost lands entirely on the first date.
                        'amount'               => $grossBookingAmount,
                        'poll_token'           => (function () {
                            do {
                                $token = Str::random(40);
                            } while (Booking::where('poll_token', $token)->exists());
                            return $token;
                        })(),
                        'expires_at'           => $expiresAt,
                        'status'               => $isPaid ? 'paid' : 'pending',
                        'confirmed_at'         => $isPaid ? now() : null,
                    ]);

                    foreach ($windows as [$start, $end]) {
                        $booking->slots()->create([
                            'court_id'   => $court->id,
                            'date'       => $start->toDateString(),
                            'start_time' => $start->format('H:i:s'),
                            'end_time'   => $end->format('H:i:s'),
                            'price'      => $appliedDiscount === 'coupon'
                                ? $netCourtSlotPrices[$start->format('Y-m-d H:i')]
                                : $slotAmountFor($start),
                        ]);
                    }

                    if ($isFirstGroup) {
                        foreach ($resolvedEquipment as $line) {
                            $booking->equipment()->create([
                                'equipment_id' => $line['item']->id,
                                'quantity'     => $line['quantity'],
                                'price_each'   => $line['item']->price,
                            ]);
                        }
                    }

                    $bookings[] = $booking;
                    $isFirstGroup = false;
                }

                // Debit or hold credits ONCE for the whole PaymentReference,
                // not once per booking group. debitForCheckout() locks the
                // wallet row itself, so this is safe inside the transaction.
                if ($split['given_used'] + $split['reserved_used'] > 0) {
                    app(CreditService::class)->debitForCheckout(
                        $user,
                        $split['given_used'],
                        $split['reserved_used'],
                        $paymentReference,
                        null  // payment-reference-level, not per-booking
                    );
                }

                return [
                    'bookings'         => $bookings,
                    'paymentReference' => $paymentReference,
                    'isPaid'           => $isPaid,
                    'applied_discount' => $appliedDiscount,
                ];
            });
        } catch (DuplicateOpenPlayBookingException $e) {
            return response()->json([
                'code' => 'open_play_already_booked',
                'message' => $e->getMessage(),
            ], 422);
        } catch (QueryException $e) {
            if (app(OpenPlayAvailability::class)->isDuplicateConstraintException($e)) {
                return response()->json([
                    'code' => 'open_play_already_booked',
                    'message' => OpenPlayAvailability::ALREADY_BOOKED_MESSAGE,
                ], 422);
            }
            throw $e;
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($quoteOnly) {
            return response()->json(['quote' => $result['quote']]);
        }

        [$bookings, $isPaid] = [$result['bookings'], $result['isPaid']];
        $idempotent = (bool) ($result['idempotent'] ?? false);
        app(LumiSuggestionService::class)->forgetForUser((int) $user->user_id);
        session()->forget(GuardSessionState::key('lumi_suggestions_seen'));

        // Log each booking only on the first (non-idempotent) submit.
        foreach ($bookings as $booking) {
            if ($idempotent) break;
            ActivityLogger::log(
                'booking.created',
                $user->name . " booked {$court->name} on " . Carbon::parse($booking->date)->format('M j, Y') . ' from ' . Carbon::parse($booking->start_time)->format('g:i A') . ' to ' . Carbon::parse($booking->end_time)->format('g:i A') . '.',
                subject: $booking,
                properties: [
                    'court_id'         => $court->id,
                    'date'             => $booking->date->toDateString(),
                    'start_time'       => $booking->start_time,
                    'end_time'         => $booking->end_time,
                    'amount'           => $booking->amount,
                    'payment_method'   => 'qrph',
                    'discount_percent' => $result['applied_discount'] === 'card' ? $discountPercent : 0,
                    'given_used'       => $result['paymentReference']->given_used,
                    'reserved_used'    => $result['paymentReference']->reserved_used,
                    'cash_due'         => $result['paymentReference']->cash_due,
                ],
            );
        }

        return response()->json([
            'message'       => $isPaid
                ? 'Payment complete with credit.'
                : 'Booking submitted! Waiting for payment confirmation.',
            'bookings'      => collect($bookings)->map(fn ($b) => [
                'booking_id' => $b->id,
                'date'       => $b->date->toDateString(),
                'poll_token' => $b->poll_token,
                'amount'     => $b->amount,
            ]),
            'booking_id'    => $bookings[0]->id,
            'poll_token'    => $bookings[0]->poll_token,
            'expires_at'    => $bookings[0]->expires_at?->toIso8601String(),
            'amount'        => $result['paymentReference']->amount,
            'given_used'    => $result['paymentReference']->given_used,
            'reserved_used' => $result['paymentReference']->reserved_used,
            'cash_due'      => $result['paymentReference']->cash_due,
            'status'        => $isPaid ? 'paid' : 'pending',
            'idempotent'    => $idempotent,
        ]);
    }

    public function profile(Request $request)
    {
        $user = $request->user();
        $user->load('membershipProfile');

        return view('user.profile.profile', [
            'profileLayout' => 'layouts.user',
            'profileTitle' => 'Profile | Side House',
            'profileStylesheets' => [
                'css/user/dashboard.css',
                'css/user/user-dashboard.css',
                'css/user/profile.css',
            ],
            'profileScripts' => [],
            'profileSecurityView' => 'partials.profile.security.customer',
            'profileUpdateAction' => route('user.profile.update'),
            'profilePasswordAction' => route('user.profile.password'),
            'canChangePassword' => ! (
                $user->role === 'admin'
                && $request->session()->has(GuardSessionState::key('view_as', 'admin'))
            ),
            'profilePageId' => 'profilePage',
            'canEditEmail' => true,
            'canEditUsername' => true,
            'showUsername' => true,
            'showMembership' => true,
            'showDelete' => true,
            'deleteAccountAction' => route('user.profile.destroy'),
            'deleteZoneDescription' => "Permanently delete your account. This can't be undone.",
            'deleteModalTitle' => 'Delete your account?',
            'deleteModalDescription' => 'This permanently deletes your account and cannot be undone.',
            'deleteCancelLabel' => 'Keep my account',
            'deleteSubmitLabel' => 'Yes, delete account',
            'logoutDescription' => "You'll need to sign in again to access your account.",
            'user' => $user,
            'userName' => $user->name,
        ]);
    }

    /**
     * Update the signed-in user's own profile fields. Deliberately does
     * NOT accept 'role' here — that must stay admin-only, regardless of
     * what a request tries to send, so it's simply never read from input.
     */
    public function updateProfile(Request $request)
    {
        $user = auth()->user();

        $validated = $request->validate([
            'name'     => ['required', 'string', 'max:255'],
            'username' => [
                'required', 'string', 'max:255',
                Rule::unique('users', 'username')->ignore($user->user_id, 'user_id'),
            ],
            'email' => [
                'required', 'email', 'max:255',
                Rule::unique('users', 'email')->ignore($user->user_id, 'user_id'),
            ],
            // Optional — same loose PH-mobile-friendly pattern as the
            // booking flow's contact_number field. Nullable so someone
            // can clear it back out if they want to.
            'phone_number' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\-\s()]{7,30}$/'],
        ]);

        $originalName = $user->name;

        $user->update($validated);

        ActivityLogger::log(
            'profile.updated',
            "{$originalName} updated their profile.",
            subject: $user,
            properties: ['changed_fields' => array_keys($user->getChanges())],
        );

        return redirect()
            ->route('user.profile')
            ->with('success', 'Profile updated.');
    }

    /**
     * Receipt page for a fully-paid booking made by the signed-in user.
     * Ownership-gated (user_id match) so a guessed booking ID alone
     * cannot pull up someone else's receipt. If the payment is not yet
     * confirmed, we bounce back to the waiting page — same pattern as
     * PaymentReceiptController::show() for guests.
     */
    public function receiptForUser(Booking $booking)
    {
        abort_unless($booking->user_id === auth()->id(), 403);

        $paymentReference = $booking->paymentReference;

        if (! $paymentReference || ! $paymentReference->isConfirmed()) {
            return redirect()
                ->route('book.waiting', ['booking' => $booking])
                ->with('status', "Your payment hasn't been confirmed yet.");
        }

        $bookings = $paymentReference->bookings()
            ->with('court')
            ->orderBy('date')
            ->orderBy('start_time')
            ->get();
        $couponRedemption = $paymentReference->couponRedemption()
            ->with('coupon.plan')
            ->where('status', \App\Models\CouponRedemption::STATUS_REDEEMED)
            ->first();

        return view('user.bookings.receipt', [
            'paymentReference' => $paymentReference,
            'bookings'         => $bookings,
            'couponRedemption' => $couponRedemption,
        ]);
    }

    /**
     * Permanently delete the signed-in user's own account. The typed
     * confirmation phrase is checked here too, not just in the browser —
     * client-side gating is just UX, this is the actual security check.
     */
    public function destroyAccount(Request $request)
    {
        abort_unless(auth()->user()?->role === 'user', 403, 'Privileged accounts cannot delete themselves.');

        $request->validate([
            'confirmation' => ['required', 'string'],
        ]);

        if ($request->input('confirmation') !== 'DELETE MY ACCOUNT') {
            return back()->withErrors([
                'confirmation' => 'Type "DELETE MY ACCOUNT" exactly to confirm.',
            ]);
        }

        $user = auth()->user();

        // Only pending bookings get auto-cancelled here — same rule
        // cancelBooking() enforces for the self-service cancel button.
        // A 'paid' booking has confirmed revenue behind it; cancelling it
        // without an actual refund/cancellation-policy decision would
        // make that revenue vanish from reports with no refund record.
        // Those have to go through staff (Admin\BookingController).
        Booking::where('user_id', $user->user_id)
            ->where('status', 'pending')
            ->where('date', '>=', today()->toDateString())
            ->update(['status' => 'cancelled']);

        ActivityLogger::log(
            'account.deleted',
            "{$user->name} deleted their own account.",
            actor: $user,
            subject: $user,
        );

        $multiGuard = config('auth.multi_guard');
        $guard = GuardSessionState::logoutCurrentGuard($request);

        $user->delete();

        if ($multiGuard) {
            $loginRoute = $guard === 'customer' ? 'login' : $guard.'.login';

            return redirect()->route($loginRoute);
        }

        return redirect()->route('landing');
    }
}
