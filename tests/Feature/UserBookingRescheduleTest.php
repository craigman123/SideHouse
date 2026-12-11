<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\CourtBlock;
use App\Models\Court;
use App\Models\CourtClosure;
use App\Models\CreditTransaction;
use App\Models\CreditWallet;
use App\Models\SpecificDateTimeClosure;
use App\Models\User;
use App\Models\BusinessSetting;
use App\Models\WeeklyCourtClosure;
use App\Services\BookingAvailabilityVersion;
use App\Support\GuardSessionState;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactionsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class UserBookingRescheduleTest extends TestCase
{
    use RefreshDatabase;

    private static int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $transactionsManager = new DatabaseTransactionsManager([]);
        $this->app->instance('db.transactions', $transactionsManager);
        DB::connection()->setTransactionManager($transactionsManager);
        Carbon::setTestNow(Carbon::parse('2030-05-15 10:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_equal_price_reschedule_moves_booking_without_credit_change(): void
    {
        $user = $this->user();
        $court = $this->court(100);
        $price = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);

        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '11:00'])
            ->assertOk()
            ->assertJsonPath('new_price', $price)
            ->assertJsonPath('refunded_credit', 0)
            ->assertJsonPath('debited_credit', 0);

        $this->assertSame('2030-05-17', $booking->fresh()->date->toDateString());
        $this->assertSame(0, CreditTransaction::query()->where('booking_id', $booking->id)->count());
    }

    public function test_cheaper_reschedule_refunds_given_and_reserved_credit(): void
    {
        $user = $this->user();
        $court = $this->court(200);
        $oldPrice = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $oldPrice,
            'given_used' => 50,
            'reserved_used' => $oldPrice - 50,
        ]);
        $court->update(['hourly_rate' => 100]);
        $newPrice = $this->price($court, '11:00');
        $expectedRefund = $oldPrice - $newPrice;
        $expectedGivenRefund = min(50, $expectedRefund);

        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '11:00'])
            ->assertOk()
            ->assertJsonPath('new_price', $newPrice)
            ->assertJsonPath('refunded_credit', $expectedGivenRefund)
            ->assertJsonPath('refunded_reserved_credit', $expectedRefund - $expectedGivenRefund);

        $wallet = CreditWallet::query()->where('user_id', $user->user_id)->firstOrFail();
        $this->assertSame($expectedGivenRefund, (int) $wallet->given_balance);
        $this->assertSame($expectedRefund - $expectedGivenRefund, (int) $wallet->reserved_balance);
    }

    public function test_pricier_reschedule_previews_then_debits_given_before_reserved_credit(): void
    {
        $user = $this->user();
        $court = $this->court(100);
        $oldPrice = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $oldPrice,
            'given_used' => 40,
            'reserved_used' => $oldPrice - 40,
        ]);
        $wallet = CreditWallet::query()->create([
            'user_id' => $user->user_id,
            'given_balance' => 50,
            'reserved_balance' => 200,
        ]);
        $court->update(['hourly_rate' => 200]);
        $newPrice = $this->price($court, '11:00');
        $extra = $newPrice - $oldPrice;

        $previewResponse = $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '11:00'], true)
            ->assertOk()
            ->assertJsonPath('preview', true)
            ->assertJsonPath('extra', $extra)
            ->assertJsonPath('reason', 'peak time')
            ->assertJsonPath('old_date', '2030-05-16')
            ->assertJsonPath('old_start_time', '11:00')
            ->assertJsonPath('old_end_time', '12:00')
            ->assertJsonPath('old_price', $oldPrice)
            ->assertJsonPath('debit_credit', min(50, $extra))
            ->assertJsonPath('debit_reserved_credit', max(0, $extra - 50))
            ->assertJsonPath('given_balance_after', 0)
            ->assertJsonPath('reserved_balance_after', 200 - max(0, $extra - 50));

        $this->assertSame(50, (int) $wallet->fresh()->given_balance);
        $this->assertSame(200, (int) $wallet->fresh()->reserved_balance);
        $this->assertSame('2030-05-16', $booking->fresh()->date->toDateString());

        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '11:00'])
            ->assertOk()
            ->assertJsonPath('debited_credit', $previewResponse->json('debit_credit'))
            ->assertJsonPath('debited_reserved_credit', $previewResponse->json('debit_reserved_credit'));

        $this->assertSame(0, (int) $wallet->fresh()->given_balance);
        $this->assertSame(200 - max(0, $extra - 50), (int) $wallet->fresh()->reserved_balance);
        $this->assertSame($newPrice, (int) $booking->fresh()->given_used + (int) $booking->fresh()->reserved_used);
    }

    public function test_preview_debit_split_matches_confirm_for_multiple_credit_balances(): void
    {
        $cases = [
            ['hourly_rate' => 150, 'given' => 80, 'reserved' => 100],
            ['hourly_rate' => 200, 'given' => 30, 'reserved' => 200],
            ['hourly_rate' => 300, 'given' => 0, 'reserved' => 400],
        ];

        foreach ($cases as $case) {
            $user = $this->user();
            $court = $this->court(100);
            $oldPrice = $this->price($court, '11:00');
            $booking = $this->booking($user, $court, [
                'amount' => $oldPrice,
                'reserved_used' => $oldPrice,
            ]);
            $wallet = CreditWallet::query()->create([
                'user_id' => $user->user_id,
                'given_balance' => $case['given'],
                'reserved_balance' => $case['reserved'],
            ]);

            $court->update(['hourly_rate' => $case['hourly_rate']]);
            $newPrice = $this->price($court, '11:00');
            $extra = $newPrice - $oldPrice;
            $expectedGivenDebit = min($extra, $case['given']);
            $expectedReservedDebit = $extra - $expectedGivenDebit;

            $preview = $this->postAs(
                $user,
                $booking,
                ['date' => '2030-05-17', 'start_time' => '11:00'],
                true
            )
                ->assertOk()
                ->assertJsonPath('extra', $extra)
                ->assertJsonPath('debit_credit', $expectedGivenDebit)
                ->assertJsonPath('debit_reserved_credit', $expectedReservedDebit);

            $this->assertSame($extra, (int) $preview->json('debit_credit') + (int) $preview->json('debit_reserved_credit'));
            $this->assertSame($case['given'], (int) $wallet->fresh()->given_balance);
            $this->assertSame($case['reserved'], (int) $wallet->fresh()->reserved_balance);
            $this->assertSame('2030-05-16', $booking->fresh()->date->toDateString());

            $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '11:00'])
                ->assertOk()
                ->assertJsonPath('debited_credit', $preview->json('debit_credit'))
                ->assertJsonPath('debited_reserved_credit', $preview->json('debit_reserved_credit'));
        }
    }

    public function test_pricier_reschedule_without_enough_credit_is_rejected_without_moving(): void
    {
        $user = $this->user();
        $court = $this->court(100);
        $oldPrice = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $oldPrice,
            'cash_due' => $oldPrice,
            'cash_paid' => $oldPrice,
        ]);
        $court->update(['hourly_rate' => 200]);

        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '11:00'], true)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'insufficient_credit');
        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '11:00'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'insufficient_credit');

        $this->assertSame('2030-05-16', $booking->fresh()->date->toDateString());
    }

    public function test_court_block_closed_slot_is_rejected_by_preview_confirm_and_move_options(): void
    {
        $user = $this->user();
        $court = $this->court(100);
        $price = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);
        CourtBlock::create([
            'court_id' => $court->id,
            'type' => 'closed',
            'title' => 'Closed 9-2',
            'block_date' => '2030-05-17',
            'start_time' => '09:00',
            'end_time' => '14:00',
            'created_by' => $user->user_id,
        ]);

        $preview = $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '12:00'], true);
        $confirm = $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '12:00']);
        $moveOptions = $this->moveOptionsAs($user, $booking, '2030-05-17', '2030-05-18')->assertOk();
        $optionMissing = collect($moveOptions->json('options'))->doesntContain(
            fn (array $option) => $option['date'] === '2030-05-17'
                && substr((string) $option['start_time'], 0, 5) === '12:00'
        );
        $this->assertTrue($preview->status() === 422
            && in_array($preview->json('code'), ['closed', 'conflict'], true)
            && $confirm->status() === 422
            && in_array($confirm->json('code'), ['closed', 'conflict'], true)
            && $optionMissing,
            sprintf(
                'Weekly closure results: preview=%d/%s, confirm=%d/%s, move-option-missing=%s',
                $preview->status(),
                (string) $preview->json('code'),
                $confirm->status(),
                (string) $confirm->json('code'),
                $optionMissing ? 'yes' : 'no',
            ),
        );
        $this->assertSame('2030-05-16', $booking->fresh()->date->toDateString());
    }

    public function test_maintenance_slot_is_rejected_by_preview_confirm_and_move_options(): void
    {
        $user = $this->user();
        $court = $this->court(100);
        $price = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);
        CourtBlock::create([
            'court_id' => $court->id,
            'type' => 'maintenance',
            'title' => 'Maintenance',
            'block_date' => '2030-05-17',
            'start_time' => '09:00',
            'end_time' => '14:00',
            'created_by' => $user->user_id,
        ]);

        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '12:00'], true)
            ->assertUnprocessable();
        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '12:00'])
            ->assertUnprocessable();
        $moveOptions = $this->moveOptionsAs($user, $booking, '2030-05-17', '2030-05-18')->assertOk();
        $this->assertMoveOptionMissing($moveOptions, '2030-05-17', '12:00');
    }

    public function test_weekly_court_closure_slot_is_rejected_by_preview_confirm_and_move_options(): void
    {
        $user = $this->user();
        $court = $this->court(100);
        $price = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);
        WeeklyCourtClosure::create([
            'weekday' => Carbon::parse('2030-05-17')->dayOfWeek,
            'court_id' => $court->id,
            'start_time' => '09:00',
            'end_time' => '14:00',
            'reason' => 'Friday closure',
            'active' => true,
        ]);

        $preview = $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '12:00'], true);
        $confirm = $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '12:00']);
        $moveOptions = $this->moveOptionsAs($user, $booking, '2030-05-17', '2030-05-18')->assertOk();
        $optionMissing = collect($moveOptions->json('options'))->doesntContain(
            fn (array $option) => $option['date'] === '2030-05-17'
                && substr((string) $option['start_time'], 0, 5) === '12:00'
        );
        $this->assertTrue(
            $preview->status() === 422
                && in_array($preview->json('code'), ['closed', 'conflict'], true)
                && $confirm->status() === 422
                && in_array($confirm->json('code'), ['closed', 'conflict'], true)
                && $optionMissing,
            sprintf(
                'Weekly closure results: preview=%d/%s, confirm=%d/%s, move-option-missing=%s',
                $preview->status(),
                (string) $preview->json('code'),
                $confirm->status(),
                (string) $confirm->json('code'),
                $optionMissing ? 'yes' : 'no',
            ),
        );
    }

    public function test_full_date_court_closure_is_rejected_by_preview_confirm_and_move_options(): void
    {
        $user = $this->user();
        $court = $this->court(100);
        $price = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);
        CourtClosure::create([
            'court_id' => $court->id,
            'date' => '2030-05-17',
            'reason' => 'Private event',
        ]);

        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '12:00'], true)
            ->assertUnprocessable();
        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '12:00'])
            ->assertUnprocessable();
        $moveOptions = $this->moveOptionsAs($user, $booking, '2030-05-17', '2030-05-18')->assertOk();
        $this->assertMoveOptionMissing($moveOptions, '2030-05-17', '12:00');
    }

    public function test_closed_weekday_is_rejected_by_preview_confirm_and_move_options(): void
    {
        $user = $this->user();
        $court = $this->court(100);
        $price = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);
        $settings = BusinessSetting::current();
        $settings->update(['closed_weekdays' => [Carbon::parse('2030-05-17')->dayOfWeek]]);

        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '12:00'], true)
            ->assertUnprocessable();
        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '12:00'])
            ->assertUnprocessable();
        $moveOptions = $this->moveOptionsAs($user, $booking, '2030-05-17', '2030-05-18')->assertOk();
        $this->assertMoveOptionMissing($moveOptions, '2030-05-17', '12:00');
    }

    public function test_specific_date_closure_is_rejected_by_preview_confirm_and_move_options(): void
    {
        $user = $this->user();
        $court = $this->court(100);
        $price = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);
        SpecificDateTimeClosure::create([
            'date' => '2030-05-17',
            'time_closing' => '11:00',
        ]);

        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '12:00'], true)
            ->assertUnprocessable();
        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '12:00'])
            ->assertUnprocessable();
        $moveOptions = $this->moveOptionsAs($user, $booking, '2030-05-17', '2030-05-18')->assertOk();
        $this->assertMoveOptionMissing($moveOptions, '2030-05-17', '12:00');
    }

    public function test_unchanged_target_still_skips_availability_checks(): void
    {
        $user = $this->user();
        $court = $this->court(100);
        $price = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);
        CourtClosure::create([
            'court_id' => $court->id,
            'date' => '2030-05-16',
            'reason' => 'Closed existing booking',
        ]);

        $this->postAs($user, $booking, ['date' => '2030-05-16', 'start_time' => '11:00'], true)
            ->assertOk()
            ->assertJsonPath('unchanged', true)
            ->assertJsonPath('message', 'Booking is unchanged.');
        $this->postAs($user, $booking, ['date' => '2030-05-16', 'start_time' => '11:00'])
            ->assertOk()
            ->assertJsonPath('unchanged', true)
            ->assertJsonPath('message', 'Booking is unchanged.');
    }

    public function test_batch_move_options_returns_only_movable_upcoming_paid_bookings(): void
    {
        $user = $this->user();
        $court = $this->court(100);
        $price = $this->price($court, '11:00');
        $movable = $this->booking($user, $court, [
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);
        $this->booking($user, $court, [
            'status' => 'cancelled',
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);
        $past = $this->booking($user, $court, [
            'date' => '2030-05-14',
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);
        WeeklyCourtClosure::create([
            'weekday' => 5,
            'court_id' => null,
            'start_time' => '05:00',
            'end_time' => '14:00',
            'reason' => null,
            'active' => true,
        ]);

        $response = $this->batchMoveOptionsAs($user, '2030-05-17', '2030-05-18')->assertOk();
        $options = $response->json('options');
        $this->assertArrayNotHasKey((string) $past->id, $options);
        $this->assertArrayHasKey((string) $movable->id, $options);
        foreach ($options[(string) $movable->id] as $slot) {
            $this->assertFalse($slot['date'] === '2030-05-17'
                && substr((string) $slot['start_time'], 0, 5) === '12:00');
        }
    }

    public function test_batch_move_options_query_count_stays_flat_for_ten_bookings(): void
    {
        $user = $this->user();
        $court = $this->court(100);
        $price = $this->price($court, '11:00');
        foreach (range(1, 10) as $index) {
            $this->booking($user, $court, [
                'date' => '2030-05-'.str_pad((string) (15 + $index), 2, '0', STR_PAD_LEFT),
                'amount' => $price,
                'cash_due' => $price,
                'cash_paid' => $price,
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->batchMoveOptionsAs($user, '2030-05-16', '2030-05-30')->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertLessThanOrEqual(80, $queries);
    }

    public function test_availability_version_cache_invalidates_on_booking_block_closure_and_setting_changes(): void
    {
        $version = app(BookingAvailabilityVersion::class);
        $start = $version->current();
        $user = $this->user();
        $court = $this->court(100);
        $booking = $this->booking($user, $court);
        $this->assertGreaterThan($start, $version->current());

        $start = $version->current();
        $booking->update(['date' => '2030-05-17']);
        $this->assertGreaterThan($start, $version->current());

        $start = $version->current();
        $block = CourtBlock::create([
            'court_id' => $court->id,
            'type' => 'closed',
            'title' => 'Closed',
            'block_date' => '2030-05-17',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'created_by' => $user->user_id,
        ]);
        $this->assertGreaterThan($start, $version->current());

        $start = $version->current();
        $block->delete();
        $this->assertGreaterThan($start, $version->current());

        $start = $version->current();
        $closure = CourtClosure::create([
            'court_id' => $court->id,
            'date' => '2030-05-18',
            'reason' => 'Test closure',
        ]);
        $this->assertGreaterThan($start, $version->current());

        $start = $version->current();
        $closure->delete();
        $this->assertGreaterThan($start, $version->current());

        $start = $version->current();
        BusinessSetting::current()->update(['closed_weekdays' => [5]]);
        $this->assertGreaterThan($start, $version->current());

        $start = $version->current();
        $weekly = \App\Models\WeeklyCourtClosure::create([
            'weekday' => 5,
            'court_id' => $court->id,
            'start_time' => '09:00',
            'end_time' => '10:00',
            'active' => true,
        ]);
        $this->assertGreaterThan($start, $version->current());

        $start = $version->current();
        $weekly->delete();
        $this->assertGreaterThan($start, $version->current());

        $start = $version->current();
        $specific = SpecificDateTimeClosure::create([
            'date' => '2030-05-19',
            'time_closing' => '12:00',
        ]);
        $this->assertGreaterThan($start, $version->current());

        $start = $version->current();
        $specific->delete();
        $this->assertGreaterThan($start, $version->current());
    }

    public function test_real_friday_weekly_closure_rejects_08_to_09_preview_confirm_and_move_options(): void
    {
        $user = $this->user();
        $court = $this->court(100);
        $price = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);
        WeeklyCourtClosure::create([
            'weekday' => 5,
            'court_id' => null,
            'start_time' => '05:00',
            'end_time' => '14:00',
            'reason' => null,
            'active' => true,
        ]);

        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '08:00'], true)->assertUnprocessable();
        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '08:00'])->assertUnprocessable();
        $moveOptions = $this->moveOptionsAs($user, $booking, '2030-05-17', '2030-05-18')->assertOk();
        $this->assertMoveOptionMissing($moveOptions, '2030-05-17', '08:00');
    }

    public function test_partial_overlap_with_closed_block_is_rejected(): void
    {
        $user = $this->user();
        $court = $this->court(100);
        $price = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);
        CourtBlock::create([
            'court_id' => $court->id,
            'type' => 'closed',
            'title' => 'Partial closure',
            'block_date' => '2030-05-17',
            'start_time' => '13:30',
            'end_time' => '15:00',
            'created_by' => $user->user_id,
        ]);

        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '13:00'], true)
            ->assertUnprocessable();
        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '13:00'])
            ->assertUnprocessable();
    }

    public function test_midnight_crossing_closed_block_is_rejected(): void
    {
        $user = $this->user();
        $court = $this->court(100);
        $price = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);
        CourtBlock::create([
            'court_id' => $court->id,
            'type' => 'closed',
            'title' => 'Overnight closure',
            'block_date' => '2030-05-17',
            'start_time' => '22:00',
            'end_time' => '02:00',
            'created_by' => $user->user_id,
        ]);

        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '23:00'], true)
            ->assertUnprocessable();
        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '23:00'])
            ->assertUnprocessable();
    }

    public function test_customer_other_booking_is_rejected_but_small_step_overlap_with_old_slot_is_allowed(): void
    {
        $user = $this->user();
        $court = $this->court(100);
        $price = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);
        $otherBooking = $this->booking($user, $court, [
            'date' => '2030-05-17',
            'start_time' => '12:00:00',
            'end_time' => '13:00:00',
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);

        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '12:00'], true)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'conflict');
        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '12:00'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'conflict');
        $this->assertNotNull($otherBooking->id);

        $this->postAs($user, $booking, ['date' => '2030-05-16', 'start_time' => '11:30'])
            ->assertOk();
        $this->assertSame('11:30:00', $booking->fresh()->start_time);
    }

    public function test_conflicting_target_slot_is_rejected_without_moving(): void
    {
        $user = $this->user();
        $otherUser = $this->user();
        $court = $this->court(100);
        $price = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);
        $this->booking($otherUser, $court, [
            'date' => '2030-05-17',
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);

        $this->postAs($user, $booking, ['date' => '2030-05-17', 'start_time' => '11:00'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'conflict');
        $this->assertSame('2030-05-16', $booking->fresh()->date->toDateString());
    }

    public function test_past_target_slot_is_rejected_without_moving(): void
    {
        $user = $this->user();
        $court = $this->court(100);
        $price = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);

        $this->postAs($user, $booking, ['date' => '2030-05-14', 'start_time' => '11:00'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'past_slot');
        $this->assertSame('2030-05-16', $booking->fresh()->date->toDateString());
    }

    public function test_non_owner_cannot_preview_or_confirm_reschedule(): void
    {
        $user = $this->user();
        $otherUser = $this->user();
        $court = $this->court(100);
        $price = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $price,
            'cash_due' => $price,
            'cash_paid' => $price,
        ]);
        $payload = ['date' => '2030-05-17', 'start_time' => '11:00'];

        $this->postAs($otherUser, $booking, $payload, true)->assertForbidden();
        $this->postAs($otherUser, $booking, $payload)->assertForbidden();
        $this->assertSame('2030-05-16', $booking->fresh()->date->toDateString());
    }

    public function test_repeated_confirmation_is_idempotent(): void
    {
        $user = $this->user();
        $court = $this->court(200);
        $oldPrice = $this->price($court, '11:00');
        $booking = $this->booking($user, $court, [
            'amount' => $oldPrice,
            'given_used' => $oldPrice,
        ]);
        $court->update(['hourly_rate' => 100]);
        $payload = ['date' => '2030-05-17', 'start_time' => '11:00'];

        $this->postAs($user, $booking, $payload)->assertOk();
        $wallet = CreditWallet::query()->where('user_id', $user->user_id)->firstOrFail();
        $balanceAfterFirst = (int) $wallet->given_balance;
        $ledgerCountAfterFirst = CreditTransaction::query()->where('booking_id', $booking->id)->count();

        $this->postAs($user, $booking, $payload)
            ->assertOk()
            ->assertJsonPath('unchanged', true);

        $this->assertSame($balanceAfterFirst, (int) $wallet->fresh()->given_balance);
        $this->assertSame($ledgerCountAfterFirst, CreditTransaction::query()->where('booking_id', $booking->id)->count());
    }

    private function user(): User
    {
        self::$sequence++;

        return User::query()->create([
            'username' => 'reschedule-user-'.self::$sequence,
            'name' => 'Reschedule User '.self::$sequence,
            'email' => 'reschedule-user-'.self::$sequence.'@example.test',
            'password' => 'password',
            'role' => 'user',
        ]);
    }

    private function court(int $hourlyRate): Court
    {
        return Court::query()->create([
            'name' => 'Reschedule Court '.self::$sequence,
            'width' => 10,
            'length' => 20,
            'hourly_rate' => $hourlyRate,
            'status' => 'active',
        ]);
    }

    private function booking(User $user, Court $court, array $overrides = []): Booking
    {
        return Booking::query()->create(array_merge([
            'user_id' => $user->user_id,
            'customer_name' => $user->name,
            'contact_number' => '09171234567',
            'email' => $user->email,
            'court_id' => $court->id,
            'date' => '2030-05-16',
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'amount' => 100,
            'given_used' => 0,
            'reserved_used' => 0,
            'cash_due' => 0,
            'cash_paid' => 0,
            'status' => 'paid',
            'source' => 'online',
        ], $overrides));
    }

    private function price(Court $court, string $startTime): int
    {
        $start = Carbon::parse('2030-05-16 '.$startTime, 'Asia/Manila');
        $settings = BusinessSetting::current();
        $stepMinutes = \App\Support\BookingHours::stepMinutes();

        return (int) round(
            $settings->applyPeakAdjustment($court->hourly_rate, $start->hour)
            * ($stepMinutes / 60)
            * (60 / $stepMinutes),
        );
    }

    private function postAs(User $user, Booking $booking, array $payload, bool $preview = false)
    {
        $guard = config('auth.multi_guard') ? 'customer' : null;
        $sessionGuard = config('auth.multi_guard') ? $guard : null;
        $this->actingAs($user, $guard)->withSession([
            GuardSessionState::key('mfa_passed_at', $sessionGuard) => now()->timestamp,
            GuardSessionState::key('mfa_passed_user_id', $sessionGuard) => $user->user_id,
            GuardSessionState::key('access_version_user_id', $sessionGuard) => $user->user_id,
            GuardSessionState::key('access_version', $sessionGuard) => 1,
        ]);

        $suffix = $preview ? '/reschedule/preview' : '/reschedule';

        return $this->postJson('/my-bookings/'.$booking->id.$suffix, $payload);
    }

    private function batchMoveOptionsAs(User $user, string $start, string $end)
    {
        $guard = config('auth.multi_guard') ? 'customer' : null;
        $sessionGuard = config('auth.multi_guard') ? $guard : null;
        $this->actingAs($user, $guard)->withSession([
            GuardSessionState::key('mfa_passed_at', $sessionGuard) => now()->timestamp,
            GuardSessionState::key('mfa_passed_user_id', $sessionGuard) => $user->user_id,
            GuardSessionState::key('access_version_user_id', $sessionGuard) => $user->user_id,
            GuardSessionState::key('access_version', $sessionGuard) => 1,
        ]);
        return $this->getJson('/my-bookings/move-options-batch?start='.$start.'&end='.$end);
    }

    private function moveOptionsAs(User $user, Booking $booking, string $start, string $end)
    {
        $guard = config('auth.multi_guard') ? 'customer' : null;
        $sessionGuard = config('auth.multi_guard') ? $guard : null;
        $this->actingAs($user, $guard)->withSession([
            GuardSessionState::key('mfa_passed_at', $sessionGuard) => now()->timestamp,
            GuardSessionState::key('mfa_passed_user_id', $sessionGuard) => $user->user_id,
            GuardSessionState::key('access_version_user_id', $sessionGuard) => $user->user_id,
            GuardSessionState::key('access_version', $sessionGuard) => 1,
        ]);

        return $this->getJson('/my-bookings/'.$booking->id.'/move-options?start='.$start.'&end='.$end);
    }

    private function assertMoveOptionMissing($response, string $date, string $startTime): void
    {
        foreach ($response->json('options') as $option) {
            $this->assertFalse(
                $option['date'] === $date && substr((string) $option['start_time'], 0, 5) === $startTime,
                "Move options unexpectedly contains {$date} {$startTime}",
            );
        }
    }
}
