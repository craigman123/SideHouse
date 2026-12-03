<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BusinessSetting;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\PaymentReference;
use App\Models\User;
use App\Services\AdminBookingsCalendarData;
use App\Services\OpenPlayAvailability;
use App\Services\OpenPlayResultService;
use App\Support\BookingHours;
use App\Jobs\SendPaymentReceiptEmail;
use App\Mail\PaymentReceiptMail;
use App\Models\Receipt;
use App\Observers\PaymentReferenceObserver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OpenPlayBookingJoinTest extends TestCase
{
    use RefreshDatabase;

    private int $actorNumber = 0;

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

    public function test_member_and_guest_join_the_selected_play_and_are_not_calendar_bookings(): void
    {
        $staff = $this->actor('admin');
        $court = $this->court();
        $date = $this->nextOpenDate($court);
        $block = $this->block($staff, $court, $date);

        $this->withSession([
            'guest_credit_verified' => [
                'email' => 'verified-guest@example.test',
                'verified_at' => now()->timestamp,
                'matched' => true,
            ],
        ])->get(route('guest.book.payment', [
            'court_id' => $court->id,
            'court_block_id' => $block->id,
            'date' => $date,
            'slots' => $this->slots($date, '14:00', '17:00'),
        ]))->assertOk()
            ->assertSee('data-court-block-id="'.$block->id.'"', false)
            ->assertViewHas('courtAmount', 150.0)
            ->assertViewHas('totalAmount', 150.0);

        $guest = $this->joinAsGuest($court, $block, 'guest@example.test', $this->token('guest-open-play-1'));
        $member = $this->joinAsMember($court, $block, $this->token('member-open-play-1'));

        foreach ([$guest, $member] as $booking) {
            $this->assertSame($block->id, $booking->court_block_id);
            $this->assertSame($date, $booking->date->toDateString());
            $this->assertSame('14:00:00', $booking->start_time);
            $this->assertSame('17:00:00', $booking->end_time);
            $this->assertSame($court->id, $booking->court_id);
            $this->assertSame(150.0, (float) $booking->amount);
            $paymentReference = PaymentReference::query()->findOrFail($booking->payment_reference_id);
            $this->assertSame(150.0, (float) $paymentReference->amount);
        }

        $this->assertSame(2, app(OpenPlayAvailability::class)->joined($block, (int) $court->id));
        $result = app(OpenPlayResultService::class)->createFromBlock($block, $staff);
        $this->assertSame(2, $result->players->count());
        $this->assertEqualsCanonicalizing(
            ['guest@example.test', 'Member Player'],
            $result->players->pluck('display_name')->all(),
        );

        $calendar = app(AdminBookingsCalendarData::class)->forRange(
            CarbonImmutable::parse($date, 'Asia/Manila'),
            CarbonImmutable::parse($date, 'Asia/Manila'),
        );
        $this->assertSame([], $calendar['bookings']->all());
        $this->assertSame(2, $calendar['blocks']->first()['participant_count']);
    }

    public function test_ordinary_booking_cannot_overlap_open_play_and_capacity_is_freed_on_cancel(): void
    {
        $staff = $this->actor('admin');
        $court = $this->court();
        $date = $this->nextOpenDate($court);
        $block = $this->block($staff, $court, $date, ['max_players' => 1]);
        $slots = $this->slots($date, '14:00', '17:00');

        $this->actAs($this->actor('user'));
        $ordinaryPayload = $this->memberPayload($court, $block, $slots, $this->token('ordinary-overlap'));
        unset($ordinaryPayload['court_block_id']);
        $this->postJson(route('book.store'), $ordinaryPayload)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Open play must be joined from its event. Ordinary bookings cannot overlap open play.');

        $first = $this->joinAsGuest($court, $block, 'First Guest', $this->token('first-guest-play'));
        $secondToken = $this->token('second-guest-play');
        $secondResponse = $this->guestStoreResponse($court, $block, 'Second Guest', $secondToken);
        $secondResponse->assertUnprocessable()->assertJsonPath('message', 'Open play is full for one of the selected slots. Please choose another time.');
        $this->assertSame(1, app(OpenPlayAvailability::class)->joined($block, (int) $court->id));
        $this->getJson('/guest-book/availability?court_id='.$court->id.'&date='.$block->block_date->toDateString())
            ->assertOk()
            ->assertJsonPath('open_play.0.joined', 1)
            ->assertJsonPath('open_play.0.max_players', 1);

        $this->postJson(route('guest.book.cancel-all', $first->id).'?token='.$first->poll_token)
            ->assertOk()
            ->assertJsonPath('status', 'cancelled');
        $this->assertSame(0, app(OpenPlayAvailability::class)->joined($block, (int) $court->id));

        $this->guestStoreResponse($court, $block, 'Second Guest', $secondToken)->assertOk();
        $this->assertSame(1, app(OpenPlayAvailability::class)->joined($block, (int) $court->id));
    }

    public function test_walk_in_roster_player_uses_the_same_open_play_capacity_as_booked_joiners(): void
    {
        $admin = $this->actor('admin');
        $court = $this->court();
        $date = $this->nextOpenDate($court);
        $block = $this->block($admin, $court, $date, ['max_players' => 1]);
        $result = app(OpenPlayResultService::class)->createFromBlock($block, $admin);
        app(OpenPlayResultService::class)->addGuest(
            $result,
            'Walk-in guest',
            'walk-in@example.test',
            null,
            $admin,
        );

        $this->assertSame(1, app(OpenPlayAvailability::class)->joined($block, (int) $court->id));
        $this->actAs($this->actor('user'));
        $this->guestStoreResponse($court, $block, 'Second Guest', $this->token('walk-in-capacity'))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Open play is full for one of the selected slots. Please choose another time.');
    }

    public function test_open_play_price_is_once_for_short_and_long_sessions_and_matches_qr_and_receipt(): void
    {
        $staff = $this->actor('admin');
        $court = $this->court();
        $date = $this->nextOpenDate($court);
        $shortBlock = $this->block($staff, $court, $date, [
            'title' => 'Short open play',
            'start_time' => '14:00',
            'end_time' => '15:00',
            'price_per_player' => 200,
        ]);
        $longBlock = $this->block($staff, $court, $date, [
            'title' => 'Long open play',
            'start_time' => '18:00',
            'end_time' => '22:00',
            'price_per_player' => 200,
        ]);

        $this->withSession([
            'guest_credit_verified' => [
                'email' => 'verified-guest@example.test',
                'verified_at' => now()->timestamp,
                'matched' => true,
            ],
        ])->get(route('guest.book.payment', [
            'court_id' => $court->id,
            'court_block_id' => $longBlock->id,
            'date' => $date,
            'slots' => $this->slots($date, '18:00', '22:00'),
        ]))->assertOk()
            ->assertViewHas('courtAmount', 200.0)
            ->assertViewHas('totalAmount', 200.0)
            ->assertSee('PHP 200.00')
            ->assertSee('₱200.00');

        $shortResponse = $this->guestStoreResponse(
            $court,
            $shortBlock,
            'Short Session Guest',
            $this->token('short-session-price'),
        )->assertOk();
        $longResponse = $this->guestStoreResponse(
            $court,
            $longBlock,
            'Long Session Guest',
            $this->token('long-session-price'),
        )->assertOk();
        $this->assertSame(200.0, (float) $shortResponse->json('amount'));
        $this->assertSame(200.0, (float) $longResponse->json('amount'));
        $shortBooking = Booking::query()->findOrFail($shortResponse->json('booking_id'));
        $longBooking = Booking::query()->findOrFail($longResponse->json('booking_id'));

        foreach ([$shortBooking, $longBooking] as $booking) {
            $this->assertSame(200.0, (float) $booking->amount);
            $paymentReference = PaymentReference::query()->findOrFail($booking->payment_reference_id);
            $this->assertSame(200.0, (float) $paymentReference->amount);
            $this->assertSame(200, (int) $paymentReference->cash_due);
        }

        $longPaymentReference = PaymentReference::query()->findOrFail($longBooking->payment_reference_id);
        $this->fakePaymongo();
        $this->postJson(route('guest.book.payment.qrph'), [
            'booking_id' => $longBooking->id,
            'token' => $longBooking->poll_token,
        ])->assertOk();
        Http::assertSent(static fn (HttpRequest $request): bool => str_ends_with($request->url(), '/payment_intents')
            && ($request['data']['attributes']['amount'] ?? null) === 20000);

        Mail::fake();
        Queue::fake();
        $longPaymentReference->update([
            'confirmed_at' => now(),
            'cash_paid' => 200,
        ]);
        $longBooking->update([
            'status' => 'paid',
            'confirmed_at' => now(),
            'cash_paid' => 200,
        ]);
        (new PaymentReferenceObserver())->updated($longPaymentReference);

        $receipt = Receipt::query()
            ->where('payment_reference_id', $longPaymentReference->id)
            ->sole();
        (new SendPaymentReceiptEmail($receipt->id))->handle();
        Mail::assertSent(PaymentReceiptMail::class, static function (PaymentReceiptMail $mail): bool {
            $html = $mail->render();

            return str_contains($html, '&#8369;200.00')
                && str_contains($html, 'Booking total');
        });
    }

    public function test_regular_booking_keeps_hourly_pricing(): void
    {
        $court = $this->court();
        $date = $this->nextOpenDate($court);
        $this->actAs($this->actor('user'));

        $response = $this->postJson(route('book.store'), [
            'court_id' => $court->id,
            'date' => $date,
            'slots' => $this->slots($date, '10:00', '12:00'),
            'payment_method' => 'qrph',
            'contact_number' => '09171234567',
            'idempotency_token' => $this->token('regular-hourly-price'),
            'use_credit' => false,
        ])->assertOk();

        $booking = Booking::query()->findOrFail($response->json('booking_id'));
        $paymentReference = PaymentReference::query()->findOrFail($booking->payment_reference_id);
        $this->assertSame(1000.0, (float) $booking->amount);
        $this->assertSame(1000.0, (float) $paymentReference->amount);
    }

    public function test_am_pm_noon_and_late_evening_open_play_times_are_stored_as_local_wall_clock_values(): void
    {
        $staff = $this->actor('admin');
        $court = $this->court();
        $date = $this->nextOpenDate($court);
        $ranges = [
            ['09:00', '10:00'],
            ['12:00', '13:00'],
            ['14:00', '15:00'],
            ['23:00', '00:00'],
        ];

        foreach ($ranges as $index => [$start, $end]) {
            $block = $this->block($staff, $court, $date, [
                'title' => 'Time regression '.$index,
                'start_time' => $start,
                'end_time' => $end,
                'max_players' => 2,
            ]);
            $booking = $this->joinAsMember(
                $court,
                $block,
                $this->token('time-regression-'.$index),
                $start,
                $end,
            );

            $this->assertSame($start.':00', $booking->start_time);
            $this->assertSame($end.':00', $booking->end_time);
            $this->assertSame($start.':00', $booking->slots->first()->start_time);
            $this->assertSame($date, $booking->slots->first()->date->toDateString());
            $this->assertSame(150.0, (float) $booking->amount);
        }
    }

    private function actor(string $role): User
    {
        $this->actorNumber++;

        return User::query()->create([
            'username' => "{$role}-join-{$this->actorNumber}",
            'name' => $role === 'user' ? 'Member Player' : ucfirst($role).' Join Test',
            'email' => "{$role}-join-{$this->actorNumber}@example.test",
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

    private function court(): Court
    {
        return Court::query()->create([
            'name' => 'Join Test Court',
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
            if (! BookingHours::isClosed((int) $court->id, $date)) return $date;
        }

        $this->fail('Could not find an open court date for the test.');
    }

    private function block(User $creator, Court $court, string $date, array $overrides = []): CourtBlock
    {
        return CourtBlock::query()->create(array_merge([
            'court_id' => $court->id,
            'type' => 'open_play',
            'title' => 'Join Test Open Play',
            'block_date' => $date,
            'start_time' => '14:00',
            'end_time' => '17:00',
            'created_by' => $creator->user_id,
            'max_players' => 8,
            'price_per_player' => 150,
        ], $overrides));
    }

    private function slots(string $date, string $start, string $end): array
    {
        $cursor = CarbonImmutable::parse($date.' '.$start, 'Asia/Manila');
        $finish = CarbonImmutable::parse($date.' '.$end, 'Asia/Manila');
        if ($finish->lessThanOrEqualTo($cursor)) $finish = $finish->addDay();

        $slots = [];
        while ($cursor->lessThan($finish)) {
            $slots[] = $cursor->format('Y-m-d H:i');
            $cursor = $cursor->addMinutes(BookingHours::stepMinutes());
        }

        return $slots;
    }

    private function token(string $token): string
    {
        return str_pad($token, 32, '0');
    }

    private function memberPayload(Court $court, CourtBlock $block, array $slots, string $token): array
    {
        return [
            'court_id' => $court->id,
            'court_block_id' => $block->id,
            'date' => $block->block_date->toDateString(),
            'slots' => $slots,
            'payment_method' => 'qrph',
            'contact_number' => '09171234567',
            'idempotency_token' => $token,
            'use_credit' => false,
        ];
    }

    private function joinAsMember(
        Court $court,
        CourtBlock $block,
        string $token,
        string $start = '14:00',
        string $end = '17:00',
    ): Booking {
        $user = $this->actor('user');
        $this->actAs($user);
        $response = $this->postJson(route('book.store'), $this->memberPayload(
            $court,
            $block,
            $this->slots($block->block_date->toDateString(), $start, $end),
            $token,
        ))->assertOk();

        return Booking::query()->findOrFail($response->json('bookings.0.booking_id'));
    }

    private function guestStoreResponse(Court $court, CourtBlock $block, string $name, string $token)
    {
        $date = $block->block_date->toDateString();

        return $this->withSession([
            'guest_credit_verified' => [
                'email' => 'verified-guest@example.test',
                'verified_at' => now()->timestamp,
                'matched' => true,
            ],
        ])->postJson(route('guest.book.store'), [
            'court_id' => $court->id,
            'court_block_id' => $block->id,
            'date' => $date,
            'slots' => $this->slots($date, substr((string) $block->start_time, 0, 5), substr((string) $block->end_time, 0, 5)),
            'guest_name' => $name,
            'guest_contact' => '09171234567',
            'idempotency_token' => $token,
        ]);
    }

    private function joinAsGuest(Court $court, CourtBlock $block, string $name, string $token): Booking
    {
        $response = $this->guestStoreResponse($court, $block, $name, $token);
        $this->assertSame(200, $response->status(), $response->getContent());

        return Booking::query()->findOrFail($response->json('booking_id'));
    }

    private function fakePaymongo(): void
    {
        config(['services.paymongo.secret' => 'sk_test_open_play']);

        Http::fake([
            'api.paymongo.com/v1/payment_intents' => Http::response([
                'data' => [
                    'id' => 'pi_open_play_test',
                    'attributes' => ['client_key' => 'client_open_play_test'],
                ],
            ]),
            'api.paymongo.com/v1/payment_methods' => Http::response([
                'data' => ['id' => 'pm_open_play_test'],
            ]),
            'api.paymongo.com/v1/payment_intents/pi_open_play_test/attach' => Http::response([
                'data' => [
                    'id' => 'pi_open_play_test',
                    'attributes' => [
                        'next_action' => [
                            'code' => [
                                'image_url' => 'https://paymongo.example/open-play-qr.png',
                                'expires_at' => now()->addHour()->timestamp,
                            ],
                        ],
                    ],
                ],
            ]),
        ]);
    }
}
