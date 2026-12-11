<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Services\CourtConflictService;
use App\Services\AdminCalendarOverrideWarnings;
use App\Services\ActivePaymentHoldService;
use App\Services\OpenPlayAvailability;
use App\Services\UserAccessService;
use App\Support\ActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CourtBlockController extends Controller
{
    public function store(
        Request $request,
        CourtConflictService $conflicts,
        ActivePaymentHoldService $activePaymentHolds,
        UserAccessService $access,
    ): JsonResponse
    {
        $requestedType = $request->input('type');
        if (in_array($requestedType, ['closed', 'maintenance', 'open_play'], true)) {
            abort_unless($access->allowsCalendarEventType($request->user(), $requestedType), 403);
        }

        $validated = $request->validate([
            'court_id' => ['nullable', 'integer', 'exists:courts,id'],
            'type' => ['required', Rule::in(['closed', 'maintenance', 'open_play'])],
            'title' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'block_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.CarbonImmutable::now('Asia/Manila')->toDateString()],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'different:start_time'],
            'max_players' => ['required_if:type,open_play', 'nullable', 'integer', 'min:1'],
            'price_per_player' => ['required_if:type,open_play', 'nullable', 'numeric', 'min:0'],
        ]);
        abort_unless($access->allowsCalendarEventType($request->user(), $validated['type']), 403);
        $venueNow = CarbonImmutable::now('Asia/Manila');
        if ($validated['block_date'] === $venueNow->toDateString()
            && $validated['start_time'] < $venueNow->format('H:i')) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'start_time' => 'Choose a start time that has not passed in Asia/Manila.',
            ]);
        }

        $courtId = isset($validated['court_id']) ? (int) $validated['court_id'] : null;
        $start = $validated['start_time'];
        $end = $validated['end_time'];
        if ($end < $start) {
            $duration = (24 * 60 - $this->minutes($start)) + $this->minutes($end);
        } else {
            $duration = $this->minutes($end) - $this->minutes($start);
        }

        if ($duration <= 0 || $duration > 24 * 60) {
            return response()->json(['message' => 'The block duration must be between one minute and 24 hours.'], 422);
        }

        $result = DB::transaction(function () use ($validated, $courtId, $conflicts, $activePaymentHolds) {
            $courts = $courtId === null
                ? Court::query()->orderBy('id')->lockForUpdate()->get(['id'])
                : Court::query()->whereKey($courtId)->lockForUpdate()->get(['id']);

            if ($courts->isEmpty()) {
                return ['conflict' => ['type' => 'court', 'id' => null, 'title' => 'No courts are available.']];
            }

            foreach ($courts as $court) {
                $blockStart = CarbonImmutable::parse(
                    $validated['block_date'].' '.$validated['start_time'],
                    config('app.timezone'),
                );
                $blockEnd = CarbonImmutable::parse(
                    $validated['block_date'].' '.$validated['end_time'],
                    config('app.timezone'),
                );
                if ($blockEnd->lessThanOrEqualTo($blockStart)) {
                    $blockEnd = $blockEnd->addDay();
                }
                if ($hold = $activePaymentHolds->firstOverlapping((int) $court->id, $blockStart, $blockEnd)) {
                    return ['active_hold' => $hold];
                }

                $conflict = $conflicts->findConflict(
                    (int) $court->id,
                    $validated['block_date'],
                    $validated['start_time'],
                    $validated['end_time'],
                    null,
                    null,
                    true,
                    [],
                    true,
                );

                if ($conflict !== null) {
                    $conflict['court_id'] = (int) $court->id;
                    return ['conflict' => $conflict];
                }
            }

            $block = CourtBlock::create([
                ...$validated,
                'max_players' => $validated['type'] === 'open_play' ? $validated['max_players'] : null,
                'price_per_player' => $validated['type'] === 'open_play' ? $validated['price_per_player'] : null,
                'court_id' => $courtId,
                'created_by' => auth()->user()->user_id,
            ]);

            return ['block' => $block];
        });

        if (isset($result['active_hold'])) {
            return response()->json(['message' => $activePaymentHolds->message($result['active_hold'])], 422);
        }

        if (isset($result['conflict'])) {
            return response()->json([
                'message' => 'The selected time conflicts with an existing booking, block, or closure.',
                'conflict' => $result['conflict'],
            ], 422);
        }

        /** @var CourtBlock $block */
        $block = $result['block'];
        ActivityLogger::log(
            'court_block.created',
            sprintf('%s created a %s block (%s) for %s.', auth()->user()->name, $block->type, $block->title, $block->block_date->format('M j, Y')),
            subject: $block,
            properties: $block->only(['court_id', 'type', 'title', 'block_date', 'start_time', 'end_time']),
        );

        return response()->json(['message' => 'Court block created.', 'block' => $block], 201);
    }

    public function destroy(Request $request, CourtBlock $block, UserAccessService $access): JsonResponse
    {
        $deleted = DB::transaction(function () use ($request, $block, $access) {
            $initial = CourtBlock::query()->whereKey($block->id)->firstOrFail();

            if ($initial->court_id === null) {
                Court::query()->orderBy('id')->lockForUpdate()->get(['id']);
            } else {
                Court::query()->whereKey($initial->court_id)->lockForUpdate()->firstOrFail();
            }

            $locked = CourtBlock::query()->whereKey($block->id)->lockForUpdate()->firstOrFail();
            abort_unless($access->allowsCalendarEventType($request->user(), $locked->type), 403);
            $details = $locked->only(['id', 'court_id', 'type', 'title', 'block_date', 'start_time', 'end_time']);
            $locked->delete();

            return $details;
        });

        ActivityLogger::log(
            'court_block.deleted',
            sprintf('%s deleted the %s block (%s) for %s.', auth()->user()->name, $deleted['type'], $deleted['title'], $deleted['block_date']),
            subject: $block,
            properties: $deleted,
        );

        return response()->json(['message' => 'Court block deleted.', 'id' => $block->id]);
    }

    public function update(
        Request $request,
        CourtBlock $block,
        AdminCalendarOverrideWarnings $overrideWarnings,
        ActivePaymentHoldService $activePaymentHolds,
        UserAccessService $access,
    ): JsonResponse
    {
        abort_unless($access->allowsCalendarEventType($request->user(), $block->type), 403);
        $requestedType = $request->input('type');
        if (in_array($requestedType, ['closed', 'maintenance', 'open_play'], true)) {
            abort_unless($access->allowsCalendarEventType($request->user(), $requestedType), 403);
        }

        $validated = $request->validate([
            'type' => ['sometimes', 'required', Rule::in(['closed', 'maintenance', 'open_play'])],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'court_id' => ['sometimes', 'nullable', 'integer', 'exists:courts,id'],
            'block_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'start_time' => ['sometimes', 'required', 'date_format:H:i'],
            'end_time' => ['sometimes', 'required', 'date_format:H:i', 'different:start_time'],
            'max_players' => ['required_if:type,open_play', 'nullable', 'integer', 'min:1'],
            'price_per_player' => ['required_if:type,open_play', 'nullable', 'numeric', 'min:0'],
            'expected_updated_at' => ['sometimes', 'required', 'date'],
        ]);

        $result = DB::transaction(function () use ($request, $block, $validated, $overrideWarnings, $activePaymentHolds, $access) {
            $locked = CourtBlock::query()->whereKey($block->id)->lockForUpdate()->firstOrFail();
            abort_unless($access->allowsCalendarEventType($request->user(), $locked->type), 403);
            $nextType = $validated['type'] ?? $locked->type;
            abort_unless($access->allowsCalendarEventType($request->user(), $nextType), 403);
            if (isset($validated['expected_updated_at'])
                && \Carbon\Carbon::parse($validated['expected_updated_at'])->format('U.u') !== $locked->updated_at->format('U.u')) {
                return ['stale' => $locked->load('court')];
            }
            $courtId = array_key_exists('court_id', $validated) ? $validated['court_id'] : $locked->court_id;
            $date = $validated['block_date'] ?? $locked->block_date->toDateString();
            $startTime = $validated['start_time'] ?? substr((string) $locked->start_time, 0, 5);
            $endTime = $validated['end_time'] ?? substr((string) $locked->end_time, 0, 5);
            $scheduleChanged = $courtId !== $locked->court_id
                || $date !== $locked->block_date->toDateString()
                || $startTime !== substr((string) $locked->start_time, 0, 5)
                || $endTime !== substr((string) $locked->end_time, 0, 5);
            if ($scheduleChanged && $locked->type !== 'open_play') {
                return ['rejected' => 'Closed and maintenance blocks cannot be rescheduled.'];
            }
            $oldStart = substr((string) $locked->start_time, 0, 5);
            $duration = $this->minutes($endTime) <= $this->minutes($startTime)
                ? (1440 - $this->minutes($startTime)) + $this->minutes($endTime)
                : $this->minutes($endTime) - $this->minutes($startTime);
            if ($duration <= 0 || $duration > 1440) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'end_time' => 'The block duration must be between one minute and 24 hours.',
                ]);
            }

            $allCourtIds = $locked->court_id === null || $courtId === null;
            if ($allCourtIds) {
                $courtRows = Court::query()->orderBy('id')->lockForUpdate()->get(['id']);
            } else {
                $ids = array_values(array_unique([(int) $locked->court_id, (int) $courtId]));
                sort($ids);
                $courtRows = Court::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
            }
            $targetCourts = $courtId === null
                ? $courtRows
                : $courtRows->where('id', (int) $courtId)->values();
            if ($targetCourts->isEmpty()) {
                return ['conflict' => ['type' => 'court', 'id' => null, 'title' => 'No courts are available.']];
            }

            $warnings = [];
            foreach ($targetCourts as $court) {
                $warnings = [...$warnings, ...$overrideWarnings->forInterval(
                    (int) $court->id,
                    $date,
                    $startTime,
                    $endTime,
                    null,
                    (int) $locked->id,
                )];
            }
            $warnings = collect($warnings)->unique(fn ($warning) => $warning['code'].':'.implode(',', $warning['item_ids']))->values()->all();

            $participantBookings = collect();
            $participantIds = [];
            $movedBookings = collect();
            if ($scheduleChanged && $locked->type === 'open_play') {
                $participantIds = app(OpenPlayAvailability::class)->participantBookings($locked)->pluck('id')->all();
                if ($participantIds !== []) {
                    $participantBookings = Booking::query()->whereIn('id', $participantIds)
                        ->whereNotIn('status', ['cancelled', 'expired'])
                        ->orderBy('id')->lockForUpdate()->get();
                    $participantIds = $participantBookings->pluck('id')->all();
                    foreach ($participantBookings as $participant) {
                        if ($activePaymentHolds->isActive($participant)) {
                            return ['rejected' => $activePaymentHolds->message($participant)];
                        }
                    }
                    $oldStartDateTime = CarbonImmutable::parse(
                        $locked->block_date->toDateString().' '.$oldStart,
                        'Asia/Manila',
                    );
                    $newStartDateTime = CarbonImmutable::parse("{$date} {$startTime}", 'Asia/Manila');
                    $shiftMinutes = intdiv($newStartDateTime->getTimestamp() - $oldStartDateTime->getTimestamp(), 60);
                    $conflictingPlayerIds = [];

                    foreach ($participantBookings as $participant) {
                        $targetCourtId = $courtId ?? (int) $participant->court_id;
                        $bookingSchedule = $this->shiftSchedule(
                            $participant->date->toDateString(),
                            substr((string) $participant->start_time, 0, 8),
                            substr((string) $participant->end_time, 0, 8),
                            $shiftMinutes,
                        );
                        $targetStart = CarbonImmutable::parse(
                            $bookingSchedule['date'].' '.$bookingSchedule['start_time'],
                            'Asia/Manila',
                        );
                        $targetEnd = CarbonImmutable::parse(
                            $bookingSchedule['date'].' '.$bookingSchedule['end_time'],
                            'Asia/Manila',
                        );
                        if ($targetEnd->lessThanOrEqualTo($targetStart)) {
                            $targetEnd = $targetEnd->addDay();
                        }
                        if ($hold = $activePaymentHolds->firstOverlapping(
                            $targetCourtId,
                            $targetStart,
                            $targetEnd,
                            $participantIds,
                        )) {
                            return ['rejected' => $activePaymentHolds->message($hold)];
                        }
                        $conflict = app(CourtConflictService::class)->findConflict(
                            $targetCourtId,
                            $bookingSchedule['date'],
                            $bookingSchedule['start_time'],
                            $bookingSchedule['end_time'],
                            null,
                            (int) $locked->id,
                            true,
                            $participantIds,
                            true,
                        );
                        if ($conflict !== null) {
                            $conflictingPlayerIds[] = (int) $participant->id;
                        }
                    }

                    $conflictingPlayerIds = array_values(array_unique($conflictingPlayerIds));
                    if ($conflictingPlayerIds !== []) {
                        $count = count($conflictingPlayerIds);
                        return ['rejected' => "The move would conflict with {$count} joined ".($count === 1 ? 'player.' : 'players.')];
                    }

                    foreach ($participantBookings as $participant) {
                        $targetCourtId = $courtId ?? (int) $participant->court_id;
                        $bookingSchedule = $this->shiftSchedule(
                            $participant->date->toDateString(),
                            substr((string) $participant->start_time, 0, 8),
                            substr((string) $participant->end_time, 0, 8),
                            $shiftMinutes,
                        );
                        $participant->court_id = $targetCourtId;
                        $participant->court_block_id = $locked->id;
                        $participant->date = $bookingSchedule['date'];
                        $participant->start_time = $bookingSchedule['start_time'];
                        $participant->end_time = $bookingSchedule['end_time'];
                        $participant->save();

                        $activeSlots = $participant->slots()->where('is_active', true)->orderBy('id')->lockForUpdate()->get();
                        foreach ($activeSlots as $slot) {
                            $slotSchedule = $this->shiftSchedule(
                                $slot->date->toDateString(),
                                substr((string) $slot->start_time, 0, 8),
                                substr((string) $slot->end_time, 0, 8),
                                $shiftMinutes,
                            );
                            $slot->court_id = $targetCourtId;
                            $slot->date = $slotSchedule['date'];
                            $slot->start_time = $slotSchedule['start_time'];
                            $slot->end_time = $slotSchedule['end_time'];
                            $slot->save();
                        }
                        $movedBookings->push($participant->load(['court', 'slots', 'equipment.equipment']));
                    }
                }
            }

            if (($scheduleChanged || $locked->type !== $nextType) && $nextType === 'open_play') {
                $blockStart = CarbonImmutable::parse("{$date} {$startTime}", 'Asia/Manila');
                $blockEnd = CarbonImmutable::parse("{$date} {$endTime}", 'Asia/Manila');
                if ($blockEnd->lessThanOrEqualTo($blockStart)) {
                    $blockEnd = $blockEnd->addDay();
                }
                foreach ($targetCourts as $court) {
                    if ($hold = $activePaymentHolds->firstOverlapping(
                        (int) $court->id,
                        $blockStart,
                        $blockEnd,
                        $participantIds,
                    )) {
                        return ['rejected' => $activePaymentHolds->message($hold)];
                    }
                }
            }

            $locked->fill([
                'type' => $validated['type'] ?? $locked->type,
                'title' => $validated['title'] ?? $locked->title,
                'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $locked->notes,
                'court_id' => $courtId,
                'block_date' => $date,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'max_players' => ($validated['type'] ?? $locked->type) === 'open_play'
                    ? ($validated['max_players'] ?? $locked->max_players) : null,
                'price_per_player' => ($validated['type'] ?? $locked->type) === 'open_play'
                    ? ($validated['price_per_player'] ?? $locked->price_per_player) : null,
            ])->save();

            return [
                'block' => $locked->load('court'),
                'warnings' => $warnings,
                'moved_bookings' => $movedBookings,
                'participant_count' => $locked->type === 'open_play'
                    ? app(OpenPlayAvailability::class)->participantCount($locked)
                    : null,
            ];
        });

        if (isset($result['stale'])) {
            $stale = $result['stale'];
            return response()->json([
                'message' => 'This calendar item changed while you were moving it. The latest version has been loaded.',
                'block' => [
                    'id' => $stale->id, 'updated_at' => $stale->updated_at?->format('Y-m-d\\TH:i:s.uP'),
                    'court_id' => $stale->court_id, 'type' => $stale->type, 'title' => $stale->title,
                    'notes' => $stale->notes, 'block_date' => $stale->block_date->toDateString(),
                    'start_time' => substr((string) $stale->start_time, 0, 5),
                    'end_time' => substr((string) $stale->end_time, 0, 5),
                    'max_players' => $stale->max_players,
                    'price_per_player' => $stale->price_per_player,
                ],
            ], 409);
        }

        if (isset($result['rejected'])) return response()->json(['message' => $result['rejected']], 422);

        /** @var CourtBlock $updated */
        $updated = $result['block'];
        $overlappedItemIds = collect($result['warnings'])->filter(fn ($warning) => str_starts_with($warning['code'], 'overlaps_'))
            ->flatMap(fn ($warning) => $warning['item_ids'])->unique()->values()->all();
        ActivityLogger::log(
            'calendar.admin_override',
            sprintf('%s applied an admin calendar override to event #%s.', auth()->user()->name, $updated->id),
            subject: $updated,
            properties: [
                'admin_override' => true, 'event_id' => $updated->id, 'warnings' => $result['warnings'],
                'old_time' => ['date' => $block->block_date->toDateString(), 'start' => substr((string) $block->start_time, 0, 5), 'end' => substr((string) $block->end_time, 0, 5)],
                'new_time' => ['date' => $updated->block_date->toDateString(), 'start' => substr((string) $updated->start_time, 0, 5), 'end' => substr((string) $updated->end_time, 0, 5)],
                'old_amount' => null, 'new_amount' => null, 'overlapped_item_ids' => $overlappedItemIds,
                'moved_booking_ids' => collect($result['moved_bookings'])->pluck('id')->values()->all(),
            ],
        );
        ActivityLogger::log(
            'court_block.updated',
            sprintf('%s edited the %s block (%s) for %s.', auth()->user()->name, $updated->type, $updated->title, $updated->block_date->format('M j, Y')),
            subject: $updated,
            properties: $updated->only(['court_id', 'type', 'title', 'block_date', 'start_time', 'end_time']),
        );

        return response()->json([
            'message' => 'Calendar event updated.',
            'admin_override' => true,
            'warnings' => $result['warnings'],
            'block' => [
                'id' => $updated->id,
                'updated_at' => $updated->updated_at?->format('Y-m-d\\TH:i:s.uP'),
                'court_id' => $updated->court_id,
                'type' => $updated->type,
                'title' => $updated->title,
                'notes' => $updated->notes,
                'block_date' => $updated->block_date->toDateString(),
                'start_time' => substr((string) $updated->start_time, 0, 5),
                'end_time' => substr((string) $updated->end_time, 0, 5),
                'max_players' => $updated->max_players,
                'price_per_player' => $updated->price_per_player,
                'participant_count' => $result['participant_count'],
            ],
            'moved_bookings' => collect($result['moved_bookings'])->map(fn (Booking $booking) => [
                'id' => $booking->id,
                'updated_at' => $booking->updated_at?->format('Y-m-d\\TH:i:s.uP'),
                'court_id' => $booking->court_id,
                'date' => $booking->date->toDateString(),
                'start' => substr((string) $booking->start_time, 0, 5),
                'end' => substr((string) $booking->end_time, 0, 5),
                'slots' => $booking->slots->where('is_active', true)->map(fn ($slot) => [
                    'date' => $slot->date->toDateString(),
                    'start' => substr((string) $slot->start_time, 0, 5),
                    'end' => substr((string) $slot->end_time, 0, 5),
                ])->values(),
            ])->values(),
        ]);
    }

    private function shiftSchedule(string $date, string $startTime, string $endTime, int $minutes): array
    {
        $start = CarbonImmutable::parse("{$date} {$startTime}", 'Asia/Manila');
        $end = CarbonImmutable::parse("{$date} {$endTime}", 'Asia/Manila');
        if ($end->lessThanOrEqualTo($start)) $end = $end->addDay();
        $start = $start->addMinutes($minutes);
        $end = $end->addMinutes($minutes);

        return [
            'date' => $start->toDateString(),
            'start_time' => $start->format('H:i:s'),
            'end_time' => $end->format('H:i:s'),
        ];
    }

    private function minutes(string $time): int
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));
        return $hour * 60 + $minute;
    }
}
