<?php

namespace App\Http\Controllers\Guest;

use App\Exceptions\DuplicateOpenPlayBookingException;
use App\Services\OpenPlayAvailability;
use App\Support\PaymentWindows;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingSlot;
use App\Models\BusinessSetting;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\CourtClosure;
use App\Models\Equipment;
use App\Models\PaymentReference as PaymentReferenceModel;
use App\Models\CreditWallet;
use App\Models\CreditTransaction;
use App\Models\CreditPaymentHold;
use App\Enums\CreditType;
use App\Enums\CreditDirection;
use App\Enums\CreditReason;
use App\Services\CreditService;
use App\Models\SpecificDateTimeClosure;
use App\Support\ActivityLogger;
use App\Support\BookingHours;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class GuestBookingController extends Controller
{
    // Opening/closing hours, slot length, and min/max booking duration
    // now live in the business_settings table (see App\Support\BookingHours
    // and Admin\ScheduleController) instead of being hardcoded here.
    // User_UserController should switch to the same BookingHours calls
    // rather than keeping its own separate copy of these values.

    public function landing(Request $request)
    {
        $courts = Court::where('status', 'active')->orderBy('name')->get();

        // The guest widget only ever books the first active court (see
        // initBooking() in guest-book.js), so the calendar only needs
        // closures that apply to that one court — either scoped to it
        // directly, or store-wide (court_id null).
        $primaryCourtId = $courts->first()?->id;

        $closureDates = CourtClosure::upcoming()
            ->where(function ($query) use ($primaryCourtId) {
                $query->whereNull('court_id');
                if ($primaryCourtId) {
                    $query->orWhere('court_id', $primaryCourtId);
                }
            })
            ->get(['date', 'reason'])
            ->map(fn ($closure) => [
                'date'   => $closure->date->toDateString(),
                'reason' => $closure->reason,
            ])
            ->values();

        // Peak pricing is global (one window, applies to every court) —
        // handed to the guest widget as plain data attributes so book.js
        // can mirror BusinessSetting::applyPeakAdjustment() client-side
        // for the running fee display. The server-computed amount in
        // store()/paymentPage() below remains the source of truth; this
        // is display-only.
        $settings = BusinessSetting::current();
        $weeklySchedule = $this->buildWeeklyScheduleDays($settings, $primaryCourtId);

        $guestCredit = null;
        $guestCreditEmail = null;
        $verified = $request->session()->get('guest_credit_verified');
        if (is_array($verified) && ! empty($verified['verified_at']) && ! empty($verified['email'])) {
            $hours = max(1, (int) config('credit.guest_verified_hours', 12));
            if ((int) $verified['verified_at'] + $hours * 3600 >= now()->timestamp
                && ! empty($verified['user_id'])
                && ($verified['matched'] ?? true) !== false) {
                $walletUser = \App\Models\User::query()->whereKey($verified['user_id'])->first();
                if ($walletUser) {
                    $wallet = \App\Models\CreditWallet::query()->where('user_id', $walletUser->user_id)->first();
                    $given = (int) ($wallet->given_balance ?? 0);
                    $reserved = (int) ($wallet->reserved_balance ?? 0);
                    $guestCredit = ['given' => $given, 'reserved' => $reserved, 'total' => $given + $reserved];
                    $guestCreditEmail = $walletUser->email;
                }
            }
        }

        return view('landing', [
            'courts'              => $courts,
            'openHour'            => BookingHours::openHour(),
            'closeHour'           => BookingHours::closeHour(),
            'minDuration'         => BookingHours::minDurationHours(),
            'maxDuration'         => BookingHours::maxDurationHours(),
            'stepMinutes'         => BookingHours::stepMinutes(),
            'closedWeekdays'      => BookingHours::closedWeekdays(),
            'closureDates'        => $closureDates,
            'weeklySchedule'      => $weeklySchedule,
            'specificDateClosing' => SpecificDateTimeClosure::upcoming()->get(),
            'peakStartHour'       => $settings->hasPeakPricing() ? $settings->peak_start_hour : null,
            'peakEndHour'         => $settings->hasPeakPricing() ? $settings->peak_end_hour : null,
            'peakAdjustmentType'  => $settings->hasPeakPricing() ? $settings->peak_adjustment_type : null,
            'peakAdjustmentValue' => $settings->hasPeakPricing() ? $settings->peak_adjustment_value : null,
            'guestCredit'         => $guestCredit,
            'guestCreditEmail'    => $guestCreditEmail,
            'christmasThemeEnabled' => (bool) $settings->christmas_theme_enabled,
        ]);
    }

    /**
     * Two 7-day blocks (Mon–Sun) — this week and next week — for the
     * landing page's "Weekly Schedule" tables. Kept separate from
     * buildScheduleDays()'s rolling 5-day window above since that one is
     * anchored on "yesterday" rather than calendar week boundaries.
     */
    private function buildWeeklyScheduleDays(BusinessSetting $settings, ?int $courtId): array
    {
        $today = Carbon::today();
        $thisWeekStart = $today->copy()->startOfWeek(Carbon::MONDAY);
        $nextWeekStart = $thisWeekStart->copy()->addWeek();

        return [
            'thisWeek' => $this->buildWeekRows($thisWeekStart, $settings, $today, $courtId),
            'nextWeek' => $this->buildWeekRows($nextWeekStart, $settings, $today, $courtId),
        ];
    }

    /**
     * Closing-time info for a single date, flagging when a
     * SpecificDateTimeClosure has shortened that day versus the usual
     * global closing hour — so the schedule tables can show the usual
     * time struck through next to the actual (earlier) one.
     */
    private function closeTimeInfo(string $dateStr): array
    {
        $closeMinutes = BookingHours::closeHourForDate($dateStr);
        $usualCloseMinutes = BookingHours::closeHour() * 60;

        $closesAt = Carbon::createFromTime(0, 0, 0)->addMinutes($closeMinutes)->format('g:i A');
        $usualClosesAt = Carbon::createFromTime(0, 0, 0)->addMinutes($usualCloseMinutes)->format('g:i A');

        // Compare the formatted strings, not the raw minute counts — a
        // normal midnight close can come back as either 0 or 1440
        // minutes depending on which of these two calls produced it,
        // and both render as "12:00 AM". Comparing the raw numbers was
        // flagging every ordinary day as an early closure.
        return [
            'closes_at'       => $closesAt,
            'usual_closes_at' => $usualClosesAt,
            'hasEarlyClosure' => $closesAt !== $usualClosesAt,
        ];
    }

    private function buildWeekRows(Carbon $weekStart, BusinessSetting $settings, Carbon $today, ?int $courtId): array
    {
        $days = [];
        $averageRate = (float) ($courtId ? Court::whereKey($courtId)->value('hourly_rate') : 0);

        for ($i = 0; $i < 7; $i++) {
            $date = $weekStart->copy()->addDays($i);
            $dateStr = $date->toDateString();

            // Whole-day closures — closed weekdays and one-off
            // CourtClosure dates — reuse the same check the booking
            // calendar itself uses, so the two never drift apart.
            $isFullyClosed = $courtId ? BookingHours::isClosed($courtId, $dateStr) : false;

            // Closing time (global or per-date)
            $close = $this->closeTimeInfo($dateStr);

            // Opening time (always global)
            $openTime = Carbon::createFromTime($settings->open_hour, 0, 0)
                ->format('g:i A');

            // Rates
            $peakRate = $settings->hasPeakPricing()
                ? round($settings->applyPeakAdjustment($averageRate, $settings->peak_start_hour), 2)
                : null;

            $isToday = $date->isSameDay($today);
            $isPast = $date->lt($today);

            if ($isToday) {
                $dateLabel = 'Today';
            } elseif ($date->isSameDay($today->copy()->subDay())) {
                $dateLabel = 'Yesterday';
            } elseif ($isPast) {
                // Anything further back than yesterday just reads "Past"
                // rather than spelling out the date.
                $dateLabel = 'Past';
            } elseif ($date->isSameDay($today->copy()->addDay())) {
                $dateLabel = 'Tomorrow';
            } else {
                $dateLabel = $date->format('D, M j');
            }

            $days[] = [
                'date'            => $dateStr,
                'dateLabel'       => $dateLabel,
                'opens_at'        => $openTime,
                'closes_at'       => $close['closes_at'],
                'usual_closes_at' => $close['usual_closes_at'],
                'hasEarlyClosure' => $close['hasEarlyClosure'],
                'average'         => $averageRate,
                'peak'            => $peakRate,
                'isToday'         => $isToday,
                'isPast'          => $isPast,
                'isFullyClosed'   => $isFullyClosed,
            ];
        }

        return $days;
    }

    /**
     * Hours booked per day for the current month, for the landing page's
     * "Court Usage This Month" bar chart. Hours are attributed to the
     * booking's `date` (its start date) even when a slot runs past
     * midnight, so an overnight booking doesn't get split across two bars.
     */
    public function monthlyStats()
    {
        $monthStart = Carbon::now()->startOfMonth();
        $monthEnd   = Carbon::now()->endOfMonth();

        $bookings = Booking::whereBetween('date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->where('status', '!=', 'cancelled')
            ->get(['date', 'start_time', 'end_time']);

        $hoursByDate = [];
        $bookingsByDate = [];

        foreach ($bookings as $booking) {
            $dateStr = Carbon::parse($booking->date)->toDateString();

            $start = Carbon::parse($dateStr . ' ' . $booking->start_time);
            $end   = Carbon::parse($dateStr . ' ' . $booking->end_time);

            // Overnight booking (e.g. starts 22:00, ends 02:00) — end_time
            // is earlier than start_time on the same stored date, so push
            // it to the next calendar day to get the real duration.
            if ($end->lte($start)) {
                $end->addDay();
            }

            $hoursByDate[$dateStr] = ($hoursByDate[$dateStr] ?? 0) + ($start->diffInMinutes($end) / 60);
            $bookingsByDate[$dateStr] = ($bookingsByDate[$dateStr] ?? 0) + 1;
        }

        $days = [];
        for ($date = $monthStart->copy(); $date->lte($monthEnd); $date->addDay()) {
            $dateStr = $date->toDateString();
            $days[] = [
                'day'      => $date->day,
                'date'     => $dateStr,
                'hours'    => round($hoursByDate[$dateStr] ?? 0, 2),
                'bookings' => $bookingsByDate[$dateStr] ?? 0,
                'reason'   => $closuresByDate[$dateStr]->reason ?? null,
            ];
        }

        return response()->json([
            'month_label' => $monthStart->format('F Y'),
            'days'        => $days,
        ]);
    }

    /**
     * Same shape as User_UserController::availability() at the top level
     * (a flat list of booked ranges), but the guest widget now books
     * individual hours rather than one continuous range, so a booking's
     * *actual* reserved hours (its booking_slots rows) are returned
     * instead of its full start-to-end envelope — otherwise a booking
     * spanning 4–5 PM and 9–10 PM would incorrectly grey out the empty
     * 5–9 PM gap for everyone else too. Older duration-only bookings
     * (no slot rows) fall back to their envelope, same as before.
     */
    public function availability(Request $request)
    {
        $validated = $request->validate([
            'court_id' => ['required', 'integer', 'exists:courts,id'],
            'date'     => ['required', 'date'],
        ]);

        // Slots are looked up by their OWN date now, not the parent
        // booking's envelope date — a tail slot from an overnight booking
        // that started the day before (e.g. a 6 AM slot booked as part of
        // "yesterday's" 4 PM–close session) still needs to show as booked
        // when a guest checks today's availability, even though the
        // parent Booking's own `date` column is yesterday.
        $slots = BookingSlot::where('date', $validated['date'])
            ->whereHas('booking', function ($q) use ($validated) {
                $q->where('court_id', $validated['court_id'])
                    ->where('status', '!=', 'cancelled');
            })
            ->get(['start_time', 'end_time']);

        $booked = $slots->map(fn ($slot) => [
            'start' => substr($slot->start_time, 0, 5),
            'end'   => substr($slot->end_time, 0, 5),
        ])->all();

        // Legacy bookings made before booking_slots existed have no slot
        // rows at all — fall back to their envelope on booking.date,
        // same as before. These predate the overnight-rollover bug fix
        // entirely, so their date is whatever was originally (possibly
        // incorrectly) stored.
        $legacyBookings = Booking::where('court_id', $validated['court_id'])
            ->where('date', $validated['date'])
            ->where('status', '!=', 'cancelled')
            ->whereDoesntHave('slots')
            ->get(['start_time', 'end_time']);

        foreach ($legacyBookings as $booking) {
            $booked[] = [
                'start' => substr($booking->start_time, 0, 5),
                'end'   => substr($booking->end_time, 0, 5),
            ];
        }

        $courtId = (int) $validated['court_id'];

        // PayMongo QR Ph maintenance windows that fall on this date — the guest
        // picker should grey these specific hours out so no one can select a
        // slot they won't be able to pay for.
        $maintenanceRanges = \App\Models\PaymongoMaintenanceWindow::currentAndUpcoming()
            ->filter(fn ($w) => $w->start_at->isSameDay(\Carbon\Carbon::parse($validated['date']))
                || $w->end_at->isSameDay(\Carbon\Carbon::parse($validated['date'])))
            ->map(fn ($w) => [
                'start'   => $w->start_at->format('H:i'),
                'end'     => $w->end_at->format('H:i'),
                'subject' => $w->subject,
            ])
            ->values();

        $date = $validated['date'];
        $closeMinutes = BookingHours::closeHourForDate($validated['date']);
        $verified = $this->verifiedGuestSession($request);

        return response()->json([
            'booked'              => $booked,
            'open_play'           => app(OpenPlayAvailability::class)->forDate($courtId, $date, null, $verified['email']),
            'closed_blocks'       => app(\App\Services\CourtBlockClosureAvailability::class)->closedRangesForDate($courtId, $date),
            'closed'              => BookingHours::isClosed($courtId, $date),
            'closed_reason'       => BookingHours::closedReason($courtId, $date),
            'maintenance_blocked' => $maintenanceRanges,
            'close_minutes'       => $closeMinutes,
        ]);
    }

    /**
     * Active equipment plus how many of each are actually free across
     * every hour the guest has selected so far, so the rental step can
     * grey out sold-out items instead of just listing raw stock totals.
     * Selected hours no longer have to be contiguous OR on the same
     * date, so this takes the *minimum* available count across every
     * one of them — the item needs to be free for each real date+hour
     * requested, not just one.
     *
     * `slots.*` is now "Y-m-d H:i" (real date + time), matching store()
     * — see that method's docblock for why.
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

    // "Find Your Booking" lookup (search + OTP) now lives in
    // GuestBookingSearchController — kept separate since it's an
    // unauthenticated, email-identity-facing flow with its own
    // rate-limit/cache concerns, distinct from the booking-creation flow
    // this controller owns.

    /**
     * Turns a flat list of "Y-m-d H:i" slot keys into groups keyed by
     * distinct calendar date, each holding that date's [start, end]
     * Carbon window pairs sorted in order — and validates every slot
     * along the way (falls within operating hours for its real or
     * overnight-rollover session, and each date's slot count is within
     * the configured min/max duration and isn't closed). Shared by
     * store() (which needs this to actually create the bookings) and
     * paymentPage() (which needs the same validated shape purely to
     * render an accurate summary before anything is created) so the two
     * can never drift out of sync on what counts as a valid selection.
     *
     * Throws RuntimeException with a guest-facing message on any
     * validation failure — callers decide how to surface that (a 422
     * JSON response from store(), a redirect with a flash error from
     * paymentPage()).
     *
     * @param  array<string>  $slotKeys  Each "Y-m-d H:i", as sent by the client.
     * @return array<string, array<array{0: Carbon, 1: Carbon}>>
     */
    private function resolveSlotGroups(int $courtId, array $slotKeys, ?int $courtBlockId = null): array
    {
        $openHour    = BookingHours::openHour();
        $closeHour   = BookingHours::closeHour();
        $stepMinutes = BookingHours::stepMinutes();
        $overnight   = $closeHour <= $openHour;

        // Every slot's real calendar date + time, parsed straight from
        // what the frontend sent — no more guessing which direction to
        // roll a bare time, since the true date already came from the
        // client (book.js/guest-book.js pick it directly off the
        // calendar day the guest clicked).
        $slotWindows = [];
        foreach ($slotKeys as $key) {
            $start = Carbon::createFromFormat('Y-m-d H:i', $key, 'Asia/Manila');
            $end   = $start->copy()->addMinutes($stepMinutes);

            // The top-level `date` field is only validated as
            // today-or-later — it's a fallback label, not authoritative
            // (see this method's docblock). Each slot carries its own
            // real calendar date, so each one needs its own past-date
            // check too, or a request with a future `date` but a
            // crafted past `slots.*` entry would sail through the
            // operating-hours check below and book an already-elapsed
            // hour.
            if ($start->lt(now())) {
                throw new \RuntimeException("The {$start->format('M j, Y g:i A')} slot has already passed.");
            }

            // A slot can legitimately belong to either the session that
            // opens ON its own calendar date, or — for an overnight
            // court only — the tail end of the session that opened the
            // day before and runs past midnight into it.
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
                throw new \RuntimeException("The {$start->format('M j, Y g:i A')} slot falls outside operating hours.");
            }

            $slotWindows[] = [$start, $end];
        }

        usort($slotWindows, fn ($a, $b) => $a[0]->lt($b[0]) ? -1 : 1);
        app(\App\Services\OpenPlayAvailability::class)
            ->eventForSelection($courtId, $slotWindows, $courtBlockId);

        // One group per distinct real calendar date — this is what
        // becomes one Booking row each, all sharing one payment.
        $groups = [];
        foreach ($slotWindows as $window) {
            $groups[$window[0]->toDateString()][] = $window;
        }
        ksort($groups);

        // Same min/max duration rule as before, just checked per date
        // now instead of against the whole multi-date selection.
        $minSlotsPerDate = max(1, (int) ceil(BookingHours::minDurationHours() * 60 / $stepMinutes));
        $maxSlotsPerDate = max(1, (int) floor(BookingHours::maxDurationHours() * 60 / $stepMinutes));

        foreach ($groups as $dateStr => $windows) {
            // Specific close check
            $closeMinutes = BookingHours::closeHourForDate($dateStr);
            $closeTime = Carbon::parse($dateStr, 'Asia/Manila')->startOfDay()->addMinutes($closeMinutes);

            // Check if the entire date is closed
            if (BookingHours::isClosed($courtId, $dateStr)) {
                throw new \RuntimeException('This court is closed on ' . Carbon::parse($dateStr)->format('M j, Y') . '.');
            }

            foreach ($windows as [$start, $end]) {
                if (app(\App\Services\CourtBlockClosureAvailability::class)->firstClosedOverlap($courtId, $start, $end)) {
                    throw new \RuntimeException('This court is closed during one of the selected times. Please choose another time.');
                }
                if ($end->gt($closeTime)) {
                    throw new \RuntimeException("The court closes at {$closeTime->format('g:i A')} on " . Carbon::parse($dateStr)->format('M j, Y') . ".");
                }

                if (BookingHours::isClosed($courtId, $dateStr)) {
                    throw new \RuntimeException('This court is closed on ' . Carbon::parse($dateStr)->format('M j, Y') . '.');
                }
            }
        }

        return $groups;
    }

    /**
     * Full-page replacement for the old "Almost Done" modal (guest info +
     * payment method + Confirm) — reached from the equipment step's
     * Continue button instead of opening a modal, so refreshing this page
     * (or a stray backdrop click, back before this) can't silently wipe
     * out the guest's date/time/equipment picks the way the old modal's
     * click-outside-to-close could. Nothing is persisted server-side yet
     * at this point — the guest's picks travel here as query params and
     * go straight back out in the page's own form; store() below is still
     * the only place a Booking actually gets created.
     *
     * Re-validates the slot selection with the exact same rules store()
     * enforces (via resolveSlotGroups()) purely so this page can render
     * an accurate summary/total — it is NOT the source of truth for
     * conflicts or stock, both of which store() re-checks itself under
     * lockForUpdate() at final submit. A guest can still land here with a
     * technically valid selection that someone else grabs a moment later;
     * that's handled the same way it always was, by store() returning a
     * 422 and the page's script bouncing back to the calendar.
     */
    public function paymentPage(Request $request)
    {
        $validated = $request->validate([
            'court_id'             => ['required', 'integer', 'exists:courts,id'],
            'court_block_id'       => ['nullable', 'integer', 'exists:court_blocks,id'],
            'date'                 => ['required', 'date'],
            'slots'                => ['required', 'array', 'min:1'],
            'slots.*'              => ['required', 'date_format:Y-m-d H:i', 'distinct'],
            'equipment'            => ['array'],
            'equipment.*.id'       => ['required_with:equipment', 'integer', 'exists:equipment,id'],
            'equipment.*.quantity' => ['required_with:equipment', 'integer', 'min:1', 'max:20'],
        ]);

        $court = Court::findOrFail($validated['court_id']);

        try {
            $groups = $this->resolveSlotGroups(
                (int) $validated['court_id'],
                $validated['slots'],
                isset($validated['court_block_id']) ? (int) $validated['court_block_id'] : null,
            );
        } catch (\RuntimeException $e) {
            return redirect()->route('landing')->with('error', $e->getMessage());
        }

        $stepMinutes = BookingHours::stepMinutes();
        $settings    = BusinessSetting::current();

        // Peak pricing is applied per hour slot (see
        // BusinessSetting::applyPeakAdjustment()'s docblock) rather than
        // once for the whole booking, since a selection spanning the
        // peak boundary has mixed rates across its own hours.
        $slotAmountFor = function (Carbon $start) use ($court, $settings, $stepMinutes) {
            $event = app(\App\Services\OpenPlayAvailability::class)->eventForSlot(
                (int) $court->id, $start->toDateString(), $start->format('H:i:s'), $start->copy()->addMinutes($stepMinutes)->format('H:i:s')
            );
            return $event ? (float) $event->price_per_player : round(
                $settings->applyPeakAdjustment($court->hourly_rate, $start->hour) * ($stepMinutes / 60), 2
            );
        };

        $openPlayAvailability = app(OpenPlayAvailability::class);
        $openPlay = $openPlayAvailability->eventForSelection(
            (int) $court->id,
            collect($groups)->flatten(1)->all(),
            isset($validated['court_block_id']) ? (int) $validated['court_block_id'] : null,
        );
        $verified = $this->verifiedGuestSession($request);
        $alreadyBookedOpenPlay = $openPlay !== null
            && $openPlayAvailability->playerHasActiveBooking($openPlay, null, $verified['email']);
        $totalSlotCount = collect($groups)->sum(fn ($windows) => count($windows));
        $courtAmount    = $openPlay
            ? (float) $openPlay->price_per_player
            : round(collect($groups)->flatten(1)->sum(fn ($window) => $slotAmountFor($window[0])), 2);

        // Resolved purely for display (name/price/subtotal) — quantities
        // aren't re-checked against live stock here on purpose; see the
        // docblock above for why store() staying the sole authority is
        // fine.
        $equipmentLines = collect($validated['equipment'] ?? []);
        $catalog = $equipmentLines->isNotEmpty()
            ? Equipment::whereIn('id', $equipmentLines->pluck('id'))->get()->keyBy('id')
            : collect();

        $resolvedEquipment = $equipmentLines
            ->map(function ($line) use ($catalog) {
                $item = $catalog->get($line['id']);
                if (! $item) {
                    return null;
                }

                return [
                    'id'       => $item->id,
                    'name'     => $item->name,
                    'price'    => (float) $item->price,
                    'quantity' => (int) $line['quantity'],
                    'subtotal' => round($item->price * $line['quantity'], 2),
                ];
            })
            ->filter()
            ->values();

        $equipmentAmount = round($resolvedEquipment->sum('subtotal'), 2);
        $totalAmount     = round($courtAmount + $equipmentAmount, 2);

        $dateSummaries = [];
        foreach ($groups as $dateStr => $windows) {
            $start = $windows[0][0];
            $end   = $windows[count($windows) - 1][1];
            $dateSummaries[] = Carbon::parse($dateStr)->format('M j, Y') . ', '
                . $start->format('g:i A') . '–' . $end->format('g:i A');
        }

        return view('guest.guest_payment', [
            'court'              => $court,
            'courtId'            => $court->id,
            'courtBlockId'       => $validated['court_block_id'] ?? null,
            'date'               => $validated['date'],
            'slots'              => $validated['slots'],
            'dateSummaries'      => $dateSummaries,
            'equipmentLines'     => $resolvedEquipment,
            'courtAmount'        => $courtAmount,
            'equipmentAmount'    => $equipmentAmount,
            'totalAmount'        => $totalAmount,
            'paymentHoldMinutes' => PaymentWindows::BOOKING_EXPIRY_MINUTES,
            'storeUrl'           => route('guest.book.store'),
            'waitingUrlTemplate' => route('guest.book.waiting', ['booking' => '__ID__'], false),
            'landingUrl'         => route('landing'),
            'googleClientId'     => config('services.google.client_id'),
            'alreadyBookedOpenPlay' => $alreadyBookedOpenPlay,
            'openPlayDuplicateMessage' => OpenPlayAvailability::ALREADY_BOOKED_MESSAGE,
        ]);
    }

    /**
     * Creates one Booking per distinct calendar date the guest selected,
     * all sharing a single PaymentReference — a guest who books Aug 19
     * and Aug 20 in the same checkout pays once, and gets 2 Booking rows
     * (each with its own booking_slots and its own reminder_sent_at) both
     * pointing at that one payment. See App\Models\PaymentReference.
     *
     * `slots.*` is "Y-m-d H:i" — the slot's real calendar date + time —
     * instead of a bare time. This is the actual fix for "can't book
     * separate dates at once": previously only a bare time was sent, so
     * the same clock hour on two different real dates collided on the
     * `distinct` validation rule below even though they weren't actually
     * the same slot.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'court_id' => ['required', 'integer', 'exists:courts,id'],
            'court_block_id' => ['nullable', 'integer', 'exists:court_blocks,id'],
            // Kept as a sanity anchor (must not be in the past) and as a
            // fallback label — the slot dates below are what's actually
            // authoritative for what gets booked.
            'date' => ['required', 'date', 'after_or_equal:today'],
            'slots'          => ['required', 'array', 'min:1', 'max:60'],
            'slots.*'        => ['required', 'date_format:Y-m-d H:i', 'distinct'],
            'payment_method' => ['nullable', 'in:qrph'],
            'guest_name'     => ['required', 'string', 'max:255'],
            // Loose on purpose (7–30 digits/spaces/dashes/parens/+) since
            // this needs to accept PH mobile numbers in several common
            // formats without being a full phone-format validator.
            'guest_contact'  => ['required', 'string', 'max:30', 'regex:/^[0-9+\-\s()]{7,30}$/'],
            'use_credit' => ['nullable', 'boolean'],
            'idempotency_token' => ['required', 'string', 'min:32', 'max:128'],
            'equipment'            => ['array'],
            'equipment.*.id'       => ['required_with:equipment', 'integer', 'exists:equipment,id'],
            'equipment.*.quantity' => ['required_with:equipment', 'integer', 'min:1', 'max:20'],
        ]);

        $verified = $this->verifiedGuestSession($request);
        $guestEmail = $verified['email'];
        $creditUser = $verified['user'];
        if ($guestEmail === null) {
            return response()->json(['message' => 'Sign in with Google to verify your email before booking.'], 422);
        }

        $court = Court::findOrFail($validated['court_id']);

        try {
            $groups = $this->resolveSlotGroups(
                (int) $validated['court_id'],
                $validated['slots'],
                isset($validated['court_block_id']) ? (int) $validated['court_block_id'] : null,
            );
            $slotWindows = collect($groups)->flatten(1)->all();
            $openPlay = app(\App\Services\OpenPlayAvailability::class)
                ->eventForSelection(
                    (int) $validated['court_id'],
                    $slotWindows,
                    isset($validated['court_block_id']) ? (int) $validated['court_block_id'] : null,
                );
            if ($openPlay) {
                $groups = [$openPlay->block_date->toDateString() => $slotWindows];
            }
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

        $stepMinutes = BookingHours::stepMinutes();
        $settings    = BusinessSetting::current();

        // Same per-hour peak calculation as paymentPage() — kept as a
        // closure so store() and paymentPage() can never drift apart on
        // what a given slot actually costs.
        $slotAmountFor = function (Carbon $start) use ($court, $settings, $stepMinutes) {
            $event = app(\App\Services\OpenPlayAvailability::class)->eventForSlot(
                (int) $court->id, $start->toDateString(), $start->format('H:i:s'), $start->copy()->addMinutes($stepMinutes)->format('H:i:s')
            );
            return $event ? (float) $event->price_per_player : round(
                $settings->applyPeakAdjustment($court->hourly_rate, $start->hour) * ($stepMinutes / 60), 2
            );
        };

        $expiresAt = now()->addMinutes(PaymentWindows::BOOKING_EXPIRY_MINUTES);

        try {
            $result = DB::transaction(function () use (
                $validated, $court, $groups, $slotWindows, $slotAmountFor,
                $guestEmail, $expiresAt, $creditUser
            ) {
                // Lock the court row for the rest of this transaction —
                // see the original single-date version of this method
                // for the full race-condition reasoning. Still needed
                // here for exactly the same reason, just covering every
                // date group instead of one.
                Court::where('id', $court->id)->lockForUpdate()->first();

                $checkoutKey = hash('sha256', $validated['idempotency_token']);
                $existingReference = PaymentReferenceModel::query()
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
                            'bookings' => $existingBookings,
                            'paymentReference' => $existingReference,
                            'isPaid' => $existingReference->isConfirmed(),
                            'idempotent' => true,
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

                foreach ($groups as $dateStr => $windows) {
                    foreach ($windows as [$slotStart, $slotEnd]) {
                        $slotDate = $slotStart->toDateString();
                        $slotConflict = BookingSlot::whereHas('booking', function ($q) use ($court, $openPlay) {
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
                                null,
                                $guestEmail,
                                $validated['guest_contact'],
                            );
                        } elseif ($slotConflict || $legacyConflict) {
                            throw new \RuntimeException('That slot was just taken. Please pick another time.');
                        }
                    }
                }

                // Equipment stock re-checked inside the same lock, across
                // EVERY selected hour on EVERY selected date — an item
                // has to be free for all of them, not just one, so take
                // the minimum available across the whole multi-date
                // selection.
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
                $equipmentAmount = collect($resolvedEquipment)
                    ->sum(fn ($line) => $line['item']->price * $line['quantity']);
                $totalAmount = round($courtAmount + $equipmentAmount, 2);
                $totalPhp = (int) round($totalAmount);

                $split = [
                    'given_used' => 0,
                    'reserved_used' => 0,
                    'cash_due' => $totalPhp,
                    'cash_paid' => 0,
                ];
                if ($creditUser && (bool) ($validated['use_credit'] ?? true)) {
                    $split = app(CreditService::class)->quoteAndSpendForGuestCheckout($creditUser, $totalPhp);
                }
                $isPaid = $split['cash_due'] === 0;

                // One shared payment for the whole checkout, however many
                // dates it covers.
                $paymentReference = PaymentReferenceModel::create([
                    'payment_method'    => 'qrph',
                    'amount'            => $split['cash_due'],
                    'given_used'        => $split['given_used'],
                    'reserved_used'     => $split['reserved_used'],
                    'cash_due'          => $split['cash_due'],
                    'cash_paid'         => $isPaid ? 0 : 0,
                    'credit_checkout_key' => hash('sha256', $validated['idempotency_token']),
                    'confirmed_at'      => $isPaid ? now() : null,
                    'credit_status'     => $isPaid && ($split['given_used'] + $split['reserved_used'] > 0)
                        ? 'paid'
                        : (($split['given_used'] + $split['reserved_used'] > 0) ? 'held' : 'none'),
                    'matched_credit_user_id' => $creditUser?->user_id,
                ]);

                $bookings = [];
                $isFirstGroup = true;
                $remainingGiven = (int) $split['given_used'];
                $remainingReserved = (int) $split['reserved_used'];
                $remainingCash = (int) $split['cash_due'];

                foreach ($groups as $dateStr => $windows) {
                    $envelopeStart = $windows[0][0];
                    $envelopeEnd   = $windows[count($windows) - 1][1];
                    $dateAmount    = $openPlay
                        ? (float) $openPlay->price_per_player
                        : round(collect($windows)->sum(fn ($window) => $slotAmountFor($window[0])), 2);
                    $grossBookingAmount = $isFirstGroup
                        ? round($dateAmount + ($totalAmount - $courtAmount), 2)
                        : $dateAmount;
                    $bookingPhp = (int) round($grossBookingAmount);
                    $allocatedGiven = 0;
                    $allocatedReserved = 0;
                    $allocatedCashDue = 0;
                    $allocatedGiven = min($bookingPhp, $remainingGiven);
                    $remainingGiven -= $allocatedGiven;
                    $bookingCashRemaining = $bookingPhp - $allocatedGiven;
                    $allocatedReserved = min($bookingCashRemaining, $remainingReserved);
                    $remainingReserved -= $allocatedReserved;
                    $bookingCashRemaining -= $allocatedReserved;
                    $allocatedCashDue = min($bookingCashRemaining, $remainingCash);
                    $remainingCash -= $allocatedCashDue;

                    $booking = Booking::create([
                        'user_id'              => null,
                        'customer_name'        => $validated['guest_name'],
                        'contact_number'       => $validated['guest_contact'],
                        'email'                => $guestEmail,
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
                        // Equipment cost is billed entirely on the
                        // earliest date's booking (see below) rather than
                        // split across dates — keeps "amount" additions
                        // across all bookings under one payment equal to
                        // the total actually charged, without having to
                        // invent a per-date equipment split the guest
                        // never chose.
                        'amount'               => $isFirstGroup ? round($dateAmount + ($totalAmount - $courtAmount), 2) : $dateAmount,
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
                            'price'      => $slotAmountFor($start),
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

                    if ($creditUser && ($allocatedGiven > 0 || $allocatedReserved > 0)) {
                        app(CreditService::class)->debitForCheckout(
                            $creditUser,
                            $allocatedGiven,
                            $allocatedReserved,
                            $paymentReference,
                            $booking->id
                        );
                    }

                    $bookings[] = $booking;
                    $isFirstGroup = false;
                }

                return [
                    'bookings'         => $bookings,
                    'paymentReference' => $paymentReference,
                    'isPaid'           => $isPaid,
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

        [$bookings, $isPaid] = [$result['bookings'], $result['isPaid']];
        $idempotent = (bool) ($result['idempotent'] ?? false);

        // Logged after the transaction commits, not inside it — a
        // checkout that gets rolled back (slot conflict, stock conflict,
        // etc.) should never leave a log entry behind. One log line per
        // date booked.
        foreach ($bookings as $booking) {
            if ($idempotent) break;
            ActivityLogger::log(
                'booking.created',
                sprintf(
                    '%s booked %s on %s from %s to %s.',
                    $booking->customer_name,
                    $court->name,
                    Carbon::parse($booking->date)->format('M d, Y'),
                    Carbon::parse($booking->start_time)->format('g:i A'),
                    Carbon::parse($booking->end_time)->format('g:i A'),
                ),
                actor: null,
                subject: $booking,
                properties: [
                    'payment_method' => 'qrph',
                    'amount'         => $booking->amount,
                    'status'         => $booking->status,
                ],
            );

        }

        return response()->json([
            'message'    => $isPaid
                ? 'Payment complete with credit.'
                : 'Booking submitted! Generate your QR Ph code to complete payment.',
            'bookings'   => collect($bookings)->map(fn ($b) => [
                'booking_id' => $b->id,
                'date'       => $b->date->toDateString(),
                'poll_token' => $b->poll_token,
                'amount'     => $b->amount,
            ]),
            'booking_id' => $bookings[0]->id,
            'poll_token' => $bookings[0]->poll_token,
            'expires_at' => $bookings[0]->expires_at?->toIso8601String(),
            'amount'     => $result['paymentReference']->amount,
            'given_used' => $result['paymentReference']->given_used,
            'reserved_used' => $result['paymentReference']->reserved_used,
            'cash_due' => $result['paymentReference']->cash_due,
            'status' => $isPaid ? 'paid' : 'pending',
            'idempotent' => $idempotent,
        ]);
    }

    /**
     * Lets the guest's own browser poll for the outcome of their pending
     * GCash booking, without needing an account or session — the
     * poll_token generated at booking time (and handed back in the store()
     * response) stands in for auth here.
     */

    public function status(Request $request, Booking $booking)
    {
        $token = session()->get('booking_token_' . $booking->id);

        if (!$token) {
            $token = (string) $request->query('token', '');
        }

        if ($token === '' || ! $booking->poll_token || ! hash_equals($booking->poll_token, $token)) {
            abort(403);
        }

        return response()->json([
            'status' => $booking->status,
        ]);
    }

    /**
     * Full-page replacement for the old "waiting for GCash/Landbank
     * payment" modal. A modal could be dismissed by accident (the only
     * button in it both closed the modal AND cancelled the booking —
     * there was no way to "just close" it), and any JS-only countdown/
     * polling state was lost on refresh. This page has none of those
     * problems: it's seeded fresh from the database on every load/
     * refresh, closing the tab or hitting back does nothing destructive,
     * and the single "Cancel booking" button is unambiguous about what
     * it does. Same poll_token gate as status()/cancel() — no session
     * needed, since guests have none.
     */
    public function waiting(Request $request, Booking $booking)
    {
        // Same fallback order as status()/cancel()/cancelAll(): prefer the
        // token already stashed in session from an earlier visit, and only
        // fall back to the query param when there isn't one yet (e.g. the
        // very first visit from the booking-confirmation redirect). Without
        // this fallback, any redirect back to this route that forgets to
        // re-attach ?token= (e.g. PaymentReceiptController::show() when the
        // payment isn't confirmed yet) 403s even for the booking's rightful
        // owner.
        $token = session()->get('booking_token_' . $booking->id);

        if (!$token) {
            $token = (string) $request->query('token', '');
        }

        if ($token === '' || ! $booking->poll_token || ! hash_equals($booking->poll_token, $token)) {
            abort(403);
        }

        session()->put('booking_token_' . $booking->id, $token);

        $booking->load('court');

        // A multi-date checkout shares one payment_reference across several
        // Booking rows (see PaymentReference's docblock) — pull every sibling
        // under the same payment so the waiting page shows everything the
        // guest is paying for, not just the one date this particular booking
        // row happens to be.
        $siblingBookings = Booking::where('payment_reference_id', $booking->payment_reference_id)
            ->orderBy('date')
            ->with('court')
            ->get();

        $paymentReference = PaymentReferenceModel::find($booking->payment_reference_id);

        return view('guest.payment-waiting', [
            'booking'         => $booking,
            'siblingBookings' => $siblingBookings,
            'totalAmount'     => $paymentReference->amount ?? $siblingBookings->sum('amount'),
            'token'           => $token,
            'statusUrl'       => route('guest.book.status', ['booking' => $booking->id]),  // Removed ?token=
            'cancelAllUrl'    => route('guest.book.cancel-all', ['booking' => $booking->id]), // Removed ?token=
            'landingUrl'      => route('landing'),
            'receiptUrl'      => route('guest.book.receipt' , ['booking' => $booking->id]), 
        ]);
    }

    /** Cancel every still-pending date attached to this one checkout. */
    public function cancelAll(Request $request, Booking $booking)
    {
         $token = session()->get('booking_token_' . $booking->id);
    
        // Fallback to query param for backwards compatibility
        if (!$token) {
            $token = (string) $request->query('token', '');
        }

        if ($token === '' || ! $booking->poll_token || ! hash_equals($booking->poll_token, $token)) {
            abort(403);
        }

        $result = app(\App\Services\BookingCancellationService::class)->cancelGuestCheckout($booking);

        return response()->json($result);
    }

    /**
     * Verifies a Google Identity Services ID token against Google's
     * tokeninfo endpoint and returns the verified, Google-owned email
     * address — or null if the token is missing, expired, unverified,
     * or wasn't issued for this site's OAuth client.
     *
     * Uses the tokeninfo endpoint (rather than a JWKS/signature library)
     * to avoid adding a dependency; it's an extra network round trip per
     * booking, which is fine at guest-booking volume. If that ever
     * becomes a bottleneck, swap this for google/apiclient's
     * Google_Client::verifyIdToken(), which checks the signature locally.
     */
    private function verifyGoogleIdToken(string $idToken): ?string
    {
        $clientId = config('services.google.client_id');
        if (! $clientId) {
            return null;
        }

        try {
            $response = Http::timeout(5)->get('https://oauth2.googleapis.com/tokeninfo', [
                'id_token' => $idToken,
            ]);
        } catch (\Throwable $e) {
            return null;
        }

        if (! $response->ok()) {
            return null;
        }

        $claims = $response->json();

        if (! is_array($claims) || empty($claims['email']) || empty($claims['aud'])) {
            return null;
        }

        // aud must match our OAuth client — otherwise this is a token
        // issued for a completely different Google app.
        if (! hash_equals($clientId, (string) $claims['aud'])) {
            return null;
        }

        // Google sends this as the string "true"/"false", not a boolean.
        $emailVerified = ($claims['email_verified'] ?? 'false') === 'true'
            || ($claims['email_verified'] ?? false) === true;

        if (! $emailVerified) {
            return null;
        }

        return $claims['email'];
    }

    /**
     * @return array{email: ?string, user: ?\App\Models\User}
     */
    private function verifiedGuestSession(Request $request): array
    {
        $verified = $request->session()->get('guest_credit_verified');
        if (! is_array($verified) || empty($verified['verified_at']) || empty($verified['email'])) {
            return ['email' => null, 'user' => null];
        }

        $hours = max(1, (int) config('credit.guest_verified_hours', 12));
        if ((int) $verified['verified_at'] + $hours * 3600 < now()->timestamp) {
            return ['email' => null, 'user' => null];
        }

        $email = OpenPlayAvailability::normalizeEmail((string) $verified['email']);
        if ($email === null) {
            return ['email' => null, 'user' => null];
        }

        $creditUser = null;
        if (! empty($verified['user_id']) && ($verified['matched'] ?? true) !== false) {
            $creditUser = \App\Models\User::query()
                ->whereKey($verified['user_id'])
                ->whereRaw('LOWER(email) = LOWER(?)', [$email])
                ->first();
        }

        return ['email' => $email, 'user' => $creditUser];
    }
}
