<?php

namespace Tests\Feature;

use App\Exceptions\DuplicateOpenPlayBookingException;
use App\Models\Booking;
use App\Models\BusinessSetting;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\MembershipProfile;
use App\Models\User;
use App\Services\OpenPlayAvailability;
use App\Support\BookingHours;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OpenPlayDuplicateBookingTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::forget('business_settings.current');
        BusinessSetting::query()->firstOrFail()->update([
            'open_hour' => 8,
            'close_hour' => 0,
            'step_minutes' => 30,
            'closed_weekdays' => [],
        ]);
        Cache::forget('business_settings.current');
    }

    public function test_logged_in_user_cannot_book_same_open_play_twice_when_pending_or_paid(): void
    {
        $admin = $this->actor('admin');
        $user = $this->actor('user');
        $court = $this->court();
        $date = $this->nextOpenDate($court);
        $block = $this->openPlay($admin, $court, $date);
        $slots = $this->slots($date, '14:00', '16:00');

        $this->actAs($user);

        $first = $this->postJson(route('book.store'), $this->userPayload($court, $block, $slots, 'user-first-1'))
            ->assertOk();
        $booking = Booking::query()->findOrFail($first->json('booking_id'));
        $this->assertSame('pending', $booking->status);

        $this->postJson(route('book.store'), $this->userPayload($court, $block, $slots, 'user-second-1'))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'open_play_already_booked')
            ->assertJsonPath('message', "You've already booked this open play session.");

        $this->postJson(route('book.quote'), array_merge($this->userPayload($court, $block, $slots, 'user-quote-1'), [
            'use_credit' => false,
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'open_play_already_booked')
            ->assertJsonPath('message', "You've already booked this open play session.");

        $booking->update(['status' => 'paid', 'confirmed_at' => now()]);

        $this->postJson(route('book.store'), $this->userPayload($court, $block, $slots, 'user-third-1'))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'open_play_already_booked')
            ->assertJsonPath('message', "You've already booked this open play session.");

        $this->assertSame(1, Booking::query()->where('court_block_id', $block->id)->count());
    }

    public function test_guest_cannot_book_same_open_play_twice_with_same_email_or_contact_number(): void
    {
        $admin = $this->actor('admin');
        $court = $this->court();
        $date = $this->nextOpenDate($court);
        $block = $this->openPlay($admin, $court, $date, ['max_players' => 8]);
        $slots = $this->slots($date, '14:00', '16:00');

        $guestBookingId = $this->withSession($this->guestSession('Guest.One@example.test'))
            ->postJson(route('guest.book.store'), [
                'court_id' => $court->id,
                'court_block_id' => $block->id,
                'date' => $date,
                'slots' => $slots,
                'guest_name' => 'Guest One',
                'guest_contact' => '0917-111-2222',
                'idempotency_token' => $this->token('guest-first-1'),
            ])
            ->assertOk()
            ->json('booking_id');

        // Same email (case-insensitive) + different contact number is blocked.
        $this->withSession($this->guestSession('guest.one@example.test'))
            ->postJson(route('guest.book.store'), [
                'court_id' => $court->id,
                'court_block_id' => $block->id,
                'date' => $date,
                'slots' => $slots,
                'guest_name' => 'Guest One Again',
                'guest_contact' => '09998887777',
                'idempotency_token' => $this->token('guest-same-email'),
            ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'open_play_already_booked')
            ->assertJsonPath('message', "You've already booked this open play session.");

        // Different email + same contact number (formatted differently) is blocked.
        $this->withSession($this->guestSession('guest.other@example.test'))
            ->postJson(route('guest.book.store'), [
                'court_id' => $court->id,
                'court_block_id' => $block->id,
                'date' => $date,
                'slots' => $slots,
                'guest_name' => 'Guest One Phone',
                'guest_contact' => '0917 111 2222',
                'idempotency_token' => $this->token('guest-same-phone'),
            ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'open_play_already_booked')
            ->assertJsonPath('message', "You've already booked this open play session.");

        // Walk-in route uses the same shared service check once active booking is paid.
        Booking::query()->whereKey($guestBookingId)->update(['status' => 'paid', 'confirmed_at' => now()]);
        $this->actAsAdmin($admin);
        $this->postJson('/admin/bookings', [
            'customer_name' => 'Walk-in Duplicate',
            'contact_number' => '09171112222',
            'email' => null,
            'court_id' => $court->id,
            'date' => $date,
            'start_time' => '14:00',
            'end_time' => '16:00',
            'amount' => 150,
            'payment_method' => 'cash',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('message', "You've already booked this open play session.");

        $this->assertSame(1, Booking::query()->where('court_block_id', $block->id)->count());
    }

    public function test_cancelled_expired_or_refunded_booking_allows_rebook_and_different_session_is_allowed(): void
    {
        $admin = $this->actor('admin');
        $user = $this->actor('user');
        $court = $this->court();
        $date = $this->nextOpenDate($court);
        $blockA = $this->openPlay($admin, $court, $date, ['start_time' => '10:00', 'end_time' => '12:00', 'title' => 'Session A']);
        $blockB = $this->openPlay($admin, $court, $date, ['start_time' => '16:00', 'end_time' => '18:00', 'title' => 'Session B']);
        $slotsA = $this->slots($date, '10:00', '12:00');
        $slotsB = $this->slots($date, '16:00', '18:00');

        $this->actAs($user);

        // Book session A, then cancel -> rebooking session A succeeds.
        $firstId = $this->postJson(route('book.store'), $this->userPayload($court, $blockA, $slotsA, 'rebook-cancel-1'))
            ->assertOk()
            ->json('booking_id');
        Booking::query()->whereKey($firstId)->update(['status' => 'cancelled']);

        $secondId = $this->postJson(route('book.store'), $this->userPayload($court, $blockA, $slotsA, 'rebook-cancel-2'))
            ->assertOk()
            ->json('booking_id');

        // Booking a different session B while active in A is allowed.
        $this->postJson(route('book.store'), $this->userPayload($court, $blockB, $slotsB, 'different-session-b'))
            ->assertOk();

        // Mark second A booking as expired -> rebooking session A succeeds.
        Booking::query()->whereKey($secondId)->update(['status' => 'expired']);
        $thirdId = $this->postJson(route('book.store'), $this->userPayload($court, $blockA, $slotsA, 'rebook-expired-3'))
            ->assertOk()
            ->json('booking_id');

        // Mark third A booking as refunded -> rebooking session A succeeds.
        Booking::query()->whereKey($thirdId)->update(['status' => 'refunded']);
        $this->postJson(route('book.store'), $this->userPayload($court, $blockA, $slotsA, 'rebook-refunded-4'))
            ->assertOk();
    }

    public function test_shared_service_locks_session_row_and_database_unique_index_blocks_duplicate_active_rows(): void
    {
        $admin = $this->actor('admin');
        $user = $this->actor('user');
        $court = $this->court();
        $date = $this->nextOpenDate($court);
        $block = $this->openPlay($admin, $court, $date);
        $slots = $this->slots($date, '14:00', '16:00');

        $this->actAs($user);

        // Two requests simulated with distinct idempotency tokens inside serialized lock.
        $responses = [];
        DB::enableQueryLog();
        $responses[] = $this->postJson(route('book.store'), $this->userPayload($court, $block, $slots, 'concurrent-1'));
        $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        DB::disableQueryLog();

        $this->assertTrue(
            str_contains(strtolower($queries), 'court_blocks') && str_contains(strtolower($queries), 'where "id" = ?'),
            'Expected transaction to lock the CourtBlock row during open play booking.'
        );

        $responses[] = $this->postJson(route('book.store'), $this->userPayload($court, $block, $slots, 'concurrent-2'));

        $this->assertSame(200, $responses[0]->status());
        $this->assertSame(422, $responses[1]->status());
        $this->assertSame("You've already booked this open play session.", $responses[1]->json('message'));
        $this->assertSame(1, Booking::query()->where('court_block_id', $block->id)->where('user_id', $user->user_id)->count());

        // Direct DB partial unique index enforcement for active rows (user & guest email).
        $this->expectException(QueryException::class);
        Booking::query()->create([
            'user_id' => $user->user_id,
            'customer_name' => $user->name,
            'contact_number' => '09171234567',
            'email' => $user->email,
            'court_id' => $court->id,
            'court_block_id' => $block->id,
            'date' => $date,
            'start_time' => '14:00:00',
            'end_time' => '16:00:00',
            'amount' => 150,
            'payment_method' => 'qrph',
            'status' => 'confirmed',
        ]);
    }

    public function test_shared_service_throws_duplicate_exception_when_called_directly(): void
    {
        $admin = $this->actor('admin');
        $user = $this->actor('user');
        $court = $this->court();
        $date = $this->nextOpenDate($court);
        $block = $this->openPlay($admin, $court, $date);

        Booking::query()->create([
            'user_id' => $user->user_id,
            'customer_name' => $user->name,
            'contact_number' => '09171234567',
            'email' => $user->email,
            'court_id' => $court->id,
            'court_block_id' => $block->id,
            'date' => $date,
            'start_time' => '14:00:00',
            'end_time' => '16:00:00',
            'amount' => 150,
            'payment_method' => 'qrph',
            'status' => 'pending',
        ]);

        $this->expectException(DuplicateOpenPlayBookingException::class);
        $this->expectExceptionMessage("You've already booked this open play session.");

        DB::transaction(fn () => app(OpenPlayAvailability::class)->ensurePlayerCanBook(
            $block,
            (int) $user->user_id,
            $user->email,
        ));
    }

    public function test_ui_and_availability_endpoints_expose_duplicate_state_and_message(): void
    {
        $admin = $this->actor('admin');
        $user = $this->actor('user');
        $court = $this->court();
        $date = $this->nextOpenDate($court);
        $bookedBlock = $this->openPlay($admin, $court, $date, ['start_time' => '10:00', 'end_time' => '12:00', 'title' => 'Booked Session']);
        $openBlock = $this->openPlay($admin, $court, $date, ['start_time' => '16:00', 'end_time' => '18:00', 'title' => 'Open Session']);
        $slots = $this->slots($date, '10:00', '12:00');

        $plan = MembershipPlan::query()->create([
            'name' => 'Card Plan',
            'type' => 'card',
            'price' => 500,
            'duration_days' => 30,
            'discount_percent' => 10,
            'status' => 'active',
        ]);
        Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $plan->id,
            'start_date' => now()->subDay()->toDateString(),
            'expiry_date' => now()->addDays(29)->toDateString(),
            'status' => 'active',
        ]);
        MembershipProfile::query()->create([
            'user_id' => $user->user_id,
            'skill_level' => 'intermediate',
            'contact_name' => $user->name,
            'contact_email' => $user->email,
            'contact_phone' => '09171234567',
            'joined_at' => now(),
        ]);

        $this->actAs($user);
        $this->postJson(route('book.store'), $this->userPayload($court, $bookedBlock, $slots, 'ui-user-book-1'))
            ->assertOk();

        $this->getJson(route('book.availability', ['court_id' => $court->id, 'date' => $date]))
            ->assertOk()
            ->assertJsonPath('open_play.0.id', $bookedBlock->id)
            ->assertJsonPath('open_play.0.already_booked', true)
            ->assertJsonPath('open_play.1.id', $openBlock->id)
            ->assertJsonPath('open_play.1.already_booked', false);

        $membershipResponse = $this->get(route('user.membership'))
            ->assertOk()
            ->assertSee("You've already booked this open play session.");

        $membershipHtml = $membershipResponse->getContent();
        $this->assertStringContainsString('open-play-item--disabled', $membershipHtml);
        $this->assertStringContainsString('Join Open Session', $membershipHtml);
        $this->assertStringNotContainsString('Join Booked Session', $membershipHtml);

        $this->get(route('book.index'))
            ->assertOk()
            ->assertSee('id="userOpenPlayDuplicateNotice"', false);

        // Guest UI checks: availability + payment page.
        Auth::guard(config('auth.multi_guard') ? 'customer' : 'web')->logout();

        $guestEmail = 'guest-ui@example.test';
        $this->withSession($this->guestSession($guestEmail))
            ->postJson(route('guest.book.store'), [
                'court_id' => $court->id,
                'court_block_id' => $bookedBlock->id,
                'date' => $date,
                'slots' => $slots,
                'guest_name' => 'Guest UI',
                'guest_contact' => '09179998888',
                'idempotency_token' => $this->token('ui-guest-book-1'),
            ])
            ->assertOk();

        $this->withSession($this->guestSession($guestEmail))
            ->getJson(route('guest.book.availability', ['court_id' => $court->id, 'date' => $date]))
            ->assertOk()
            ->assertJsonPath('open_play.0.already_booked', true)
            ->assertJsonPath('open_play.1.already_booked', false);

        $this->withSession($this->guestSession($guestEmail))
            ->get(route('guest.book.payment', [
                'court_id' => $court->id,
                'court_block_id' => $bookedBlock->id,
                'date' => $date,
                'slots' => $slots,
            ]))
            ->assertOk()
            ->assertSee('data-open-play-already-booked="1"', false)
            ->assertSee("You've already booked this open play session.");
    }

    private function actor(string $role): User
    {
        $this->seq++;

        return User::query()->create([
            'username' => "{$role}-dup-{$this->seq}",
            'name' => ucfirst($role).' Player '.$this->seq,
            'email' => "{$role}-dup-{$this->seq}@example.test",
            'password' => 'password',
            'role' => $role,
        ]);
    }

    private function actAs(User $user): void
    {
        $guard = config('auth.multi_guard') ? 'customer' : 'web';
        Auth::shouldUse($guard);
        $suffix = config('auth.multi_guard') ? '_'.$guard : '';
        $this->actingAs($user, $guard)->withSession([
            'access_version_user_id'.$suffix => $user->user_id,
            'access_version'.$suffix => 1,
            'mfa_passed_at'.$suffix => now()->timestamp,
            'mfa_passed_user_id'.$suffix => $user->user_id,
        ]);
    }

    private function actAsAdmin(User $admin): void
    {
        $guard = config('auth.multi_guard') ? 'admin' : 'web';
        Auth::shouldUse($guard);
        $suffix = config('auth.multi_guard') ? '_'.$guard : '';
        $this->actingAs($admin, $guard)->withSession([
            'access_version_user_id'.$suffix => $admin->user_id,
            'access_version'.$suffix => 1,
            'mfa_passed_at'.$suffix => now()->timestamp,
            'mfa_passed_user_id'.$suffix => $admin->user_id,
        ]);
    }

    private function court(): Court
    {
        return Court::query()->create([
            'name' => 'Duplicate Check Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 500,
            'status' => 'active',
        ]);
    }

    private function nextOpenDate(Court $court): string
    {
        for ($offset = 2; $offset < 20; $offset++) {
            $date = CarbonImmutable::now('Asia/Manila')->addDays($offset)->toDateString();
            if (! BookingHours::isClosed((int) $court->id, $date)) {
                return $date;
            }
        }

        $this->fail('Could not find an open court date.');
    }

    private function openPlay(User $creator, Court $court, string $date, array $overrides = []): CourtBlock
    {
        return CourtBlock::query()->create(array_merge([
            'court_id' => $court->id,
            'type' => 'open_play',
            'title' => 'Open Play Duplicate Test',
            'block_date' => $date,
            'start_time' => '14:00',
            'end_time' => '16:00',
            'created_by' => $creator->user_id,
            'max_players' => 8,
            'price_per_player' => 150,
        ], $overrides));
    }

    private function slots(string $date, string $start, string $end): array
    {
        $cursor = CarbonImmutable::parse($date.' '.$start, 'Asia/Manila');
        $finish = CarbonImmutable::parse($date.' '.$end, 'Asia/Manila');
        if ($finish->lessThanOrEqualTo($cursor)) {
            $finish = $finish->addDay();
        }

        $slots = [];
        while ($cursor->lessThan($finish)) {
            $slots[] = $cursor->format('Y-m-d H:i');
            $cursor = $cursor->addMinutes(BookingHours::stepMinutes());
        }

        return $slots;
    }

    private function token(string $seed): string
    {
        return str_pad($seed, 32, '0');
    }

    private function userPayload(Court $court, CourtBlock $block, array $slots, string $tokenSeed): array
    {
        return [
            'court_id' => $court->id,
            'court_block_id' => $block->id,
            'date' => $block->block_date->toDateString(),
            'slots' => $slots,
            'payment_method' => 'qrph',
            'contact_number' => '09171234567',
            'idempotency_token' => $this->token($tokenSeed),
            'use_credit' => false,
        ];
    }

    private function guestSession(string $email): array
    {
        return [
            'guest_credit_verified' => [
                'email' => $email,
                'verified_at' => now()->timestamp,
                'matched' => false,
            ],
        ];
    }
}
