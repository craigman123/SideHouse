<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BusinessSetting;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\CouponRedemption;
use App\Models\CreditPaymentHold;
use App\Models\CreditWallet;
use App\Models\CustomerCoupon;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\PaymentReference;
use App\Models\User;
use App\Services\CouponRedemptionService;
use App\Support\BookingHours;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactionsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

class CustomerCouponCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $transactionsManager = new DatabaseTransactionsManager([]);
        $this->app->instance('db.transactions', $transactionsManager);
        DB::connection()->setTransactionManager($transactionsManager);

        Cache::forget('business_settings.current');
        BusinessSetting::query()->firstOrFail()->update([
            'open_hour' => 8,
            'close_hour' => 0,
            'step_minutes' => 30,
            'min_duration_hours' => 1,
            'max_duration_hours' => 3,
            'closed_weekdays' => [],
        ]);
        Cache::forget('business_settings.current');
        config(['coupons.enabled' => true]);
    }

    public function test_coupon_quote_checkout_and_paid_webhook_redeem_once_and_show_saved_discount(): void
    {
        Queue::fake();
        $user = $this->user();
        $court = $this->court();
        $coupon = $this->coupon($user, [
            'discount_value' => 100,
            'expires_at' => null,
        ]);
        $wallet = CreditWallet::query()->create([
            'user_id' => $user->user_id,
            'given_balance' => 100,
            'reserved_balance' => 25,
        ]);
        $payload = $this->payload($court, $this->date(), ['08:00', '08:30'], $coupon);
        $this->signIn($user);

        $this->get(route('book.index'))
            ->assertOk()
            ->assertSee($coupon->plan->name)
            ->assertSee('No expiry');

        $this->postJson(route('book.quote'), array_merge($payload, ['use_credit' => true]))
            ->assertOk()
            ->assertJsonPath('quote.court_subtotal', 500)
            ->assertJsonPath('quote.card_saving', 0)
            ->assertJsonPath('quote.coupon_saving', 100)
            ->assertJsonPath('quote.applied_discount', 'coupon')
            ->assertJsonPath('quote.court_total', 400)
            ->assertJsonPath('quote.total', 400)
            ->assertJsonPath('quote.given_used', 100)
            ->assertJsonPath('quote.reserved_used', 25)
            ->assertJsonPath('quote.qr_amount', 275);

        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('payment_reference', 0);
        $this->assertSame(CustomerCoupon::STATUS_AVAILABLE, $coupon->fresh()->status);

        $response = $this->postJson(route('book.store'), array_merge($payload, [
            'idempotency_token' => str_pad('coupon-checkout', 32, '0'),
            'use_credit' => true,
        ]))->assertOk()
            ->assertJsonPath('amount', '275.00')
            ->assertJsonPath('given_used', 100)
            ->assertJsonPath('reserved_used', 25)
            ->assertJsonPath('cash_due', 275);

        $booking = Booking::query()->findOrFail($response->json('bookings.0.booking_id'));
        $reference = PaymentReference::query()->findOrFail($booking->payment_reference_id);
        $redemption = CouponRedemption::query()->sole();

        $this->assertSame(400.0, (float) $booking->amount);
        $this->assertSame(CouponRedemption::STATUS_RESERVED, $redemption->status);
        $this->assertSame(CustomerCoupon::STATUS_RESERVED, $coupon->fresh()->status);
        $this->assertSame(0, (int) $wallet->fresh()->given_balance);
        $this->assertSame(0, (int) $wallet->fresh()->reserved_balance);
        $this->assertSame('held', CreditPaymentHold::query()->sole()->status);

        $reference->update(['payment_intent_id' => 'pi_coupon_checkout']);
        $attributes = [
            'payment_intent_id' => $reference->payment_intent_id,
            'amount' => 27500,
            'currency' => 'PHP',
        ];
        $this->postPaymentPaidWebhook('evt_coupon_paid', $attributes)
            ->assertOk()
            ->assertJsonPath('message', 'OK');
        $this->postPaymentPaidWebhook('evt_coupon_paid', $attributes)
            ->assertOk()
            ->assertJsonPath('message', 'Already processed');
        $this->postPaymentPaidWebhook('evt_coupon_paid_retry', $attributes)
            ->assertOk()
            ->assertJsonPath('message', 'No pending bookings');

        $this->assertSame('paid', $booking->fresh()->status);
        $this->assertSame(CouponRedemption::STATUS_REDEEMED, $redemption->fresh()->status);
        $this->assertSame(CustomerCoupon::STATUS_REDEEMED, $coupon->fresh()->status);
        $this->assertSame(1, CouponRedemption::query()->count());
        $this->assertSame('paid', CreditPaymentHold::query()->sole()->status);

        $this->get(route('book.receipt', ['booking' => $booking->id]))
            ->assertOk()
            ->assertSee($coupon->plan->name)
            ->assertSee('100.00')
            ->assertDontSee('pi_coupon_checkout');
    }

    public function test_coupon_competes_with_card_discount_and_fixed_amount_is_capped(): void
    {
        $user = $this->user();
        $court = $this->court();
        $cardPlan = $this->plan([
            'name' => 'Ten Percent Card',
            'type' => 'card',
            'discount_percent' => 10,
        ]);
        Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $cardPlan->id,
            'start_date' => now('Asia/Manila')->toDateString(),
            'expiry_date' => now('Asia/Manila')->addDays(30)->toDateString(),
            'status' => 'active',
        ]);
        $coupon = $this->coupon($user, ['discount_value' => 50]);
        $payload = $this->payload($court, $this->date(), ['08:00', '08:30'], $coupon);
        $this->signIn($user);

        $this->postJson(route('book.quote'), $payload)
            ->assertOk()
            ->assertJsonPath('quote.card_saving', 50)
            ->assertJsonPath('quote.coupon_saving', 50)
            ->assertJsonPath('quote.applied_discount', 'card')
            ->assertJsonPath('quote.applied_saving', 50)
            ->assertJsonPath('quote.court_total', 450);

        $coupon->update(['discount_value' => 75]);
        $payload = $this->payload($court, $this->date(), ['08:00', '08:30'], $coupon);
        $this->postJson(route('book.quote'), $payload)
            ->assertOk()
            ->assertJsonPath('quote.applied_discount', 'coupon')
            ->assertJsonPath('quote.coupon_saving', 75)
            ->assertJsonPath('quote.court_total', 425);

        $coupon->update(['discount_value' => 600]);
        $payload = $this->payload($court, $this->date(), ['08:00', '08:30'], $coupon);
        $this->postJson(route('book.quote'), $payload)
            ->assertOk()
            ->assertJsonPath('quote.coupon_saving', 500)
            ->assertJsonPath('quote.applied_discount', 'coupon')
            ->assertJsonPath('quote.court_total', 0);

        $this->assertSame(CustomerCoupon::STATUS_AVAILABLE, $coupon->fresh()->status);
        $this->assertDatabaseCount('coupon_redemptions', 0);
    }

    public function test_coupon_rejects_multidate_and_open_play_checkouts(): void
    {
        $user = $this->user();
        $court = $this->court();
        $coupon = $this->coupon($user);
        $date = $this->date();
        $this->signIn($user);

        $multiDate = $this->payload($court, $date, ['08:00', '08:30'], $coupon);
        $multiDate['slots'] = [
            $date.' 08:00',
            $date.' 08:30',
            CarbonImmutable::parse($date, 'Asia/Manila')->addDay()->toDateString().' 08:00',
            CarbonImmutable::parse($date, 'Asia/Manila')->addDay()->toDateString().' 08:30',
        ];
        $this->postJson(route('book.quote'), $multiDate)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Coupons can only be used for a single-date checkout.');

        $block = CourtBlock::query()->create([
            'court_id' => $court->id,
            'type' => 'open_play',
            'title' => 'Coupon Exclusion Test',
            'block_date' => $date,
            'start_time' => '14:00',
            'end_time' => '17:00',
            'created_by' => $user->user_id,
            'max_players' => 8,
            'price_per_player' => 150,
        ]);
        $openPlay = $this->payload(
            $court,
            $date,
            ['14:00', '14:30', '15:00', '15:30', '16:00', '16:30'],
            $coupon,
        );
        $openPlay['court_block_id'] = $block->id;
        $this->postJson(route('book.quote'), $openPlay)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Coupons cannot be used for open play.');

        $this->assertSame(CustomerCoupon::STATUS_AVAILABLE, $coupon->fresh()->status);
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_flag_off_hides_coupon_checkout_and_keeps_existing_card_price(): void
    {
        config(['coupons.enabled' => false]);
        $user = $this->user();
        $court = $this->court();
        $plan = $this->plan([
            'type' => 'card',
            'discount_percent' => 10,
        ]);
        Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $plan->id,
            'start_date' => now('Asia/Manila')->toDateString(),
            'expiry_date' => now('Asia/Manila')->addDays(30)->toDateString(),
            'status' => 'active',
        ]);
        $coupon = $this->coupon($user);
        $date = $this->date();
        $this->signIn($user);

        $this->get(route('book.index'))
            ->assertOk()
            ->assertDontSee('bookingCustomerCoupon')
            ->assertDontSee('Apply coupon');

        $payload = $this->payload($court, $date, ['08:00', '08:30']);
        $response = $this->postJson(route('book.store'), array_merge($payload, [
            'idempotency_token' => str_pad('coupon-disabled', 32, '0'),
        ]))->assertOk()
            ->assertJsonPath('amount', '450.00');

        $booking = Booking::query()->findOrFail($response->json('bookings.0.booking_id'));
        $this->assertSame(450.0, (float) $booking->amount);
        $this->assertSame(CustomerCoupon::STATUS_AVAILABLE, $coupon->fresh()->status);
        $this->assertDatabaseCount('coupon_redemptions', 0);

        $this->postJson(route('book.quote'), array_merge($payload, [
            'customer_coupon_id' => $coupon->id,
        ]))->assertUnprocessable()
            ->assertJsonPath('message', 'Coupons are not currently available.');
    }

    public function test_coupon_reservation_is_single_use_and_unpaid_release_respects_coupon_expiry(): void
    {
        $user = $this->user();
        $coupon = $this->coupon($user, ['expires_at' => null]);
        $firstReference = $this->paymentReference('pi_coupon_first');
        $secondReference = $this->paymentReference('pi_coupon_second');
        $service = app(CouponRedemptionService::class);

        DB::transaction(fn () => $service->reserve($coupon, $firstReference, 500, 100));

        try {
            DB::transaction(fn () => $service->reserve($coupon, $secondReference, 500, 100));
            $this->fail('A reserved coupon must not be reserved a second time.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('no longer available', $exception->getMessage());
        }

        $this->assertSame(1, CouponRedemption::query()->count());
        $this->assertSame(CustomerCoupon::STATUS_RESERVED, $coupon->fresh()->status);
        $this->assertTrue(DB::transaction(fn () => $service->releaseForUnpaidPayment($firstReference)));
        $this->assertSame(CustomerCoupon::STATUS_AVAILABLE, $coupon->fresh()->status);
        $this->assertSame(CouponRedemption::STATUS_RELEASED, CouponRedemption::query()->sole()->status);

        DB::transaction(fn () => $service->reserve($coupon->fresh(), $secondReference, 500, 100));
        $coupon->update(['expires_at' => now('Asia/Manila')->subDay()->toDateString()]);

        $this->assertTrue(DB::transaction(fn () => $service->releaseForUnpaidPayment($secondReference)));
        $this->assertSame(CustomerCoupon::STATUS_EXPIRED, $coupon->fresh()->status);
        $this->assertSame(2, CouponRedemption::query()->where('status', CouponRedemption::STATUS_RELEASED)->count());
    }

    public function test_expiry_and_late_payment_do_not_release_a_newer_coupon_reservation(): void
    {
        Queue::fake();
        $user = $this->user();
        $court = $this->court();
        $coupon = $this->coupon($user, ['expires_at' => null]);
        $this->signIn($user);

        $payload = $this->payload($court, $this->date(), ['08:00', '08:30'], $coupon);
        $response = $this->postJson(route('book.store'), array_merge($payload, [
            'idempotency_token' => str_pad('coupon-expiring', 32, '0'),
        ]))->assertOk();
        $booking = Booking::query()->findOrFail($response->json('bookings.0.booking_id'));
        $oldReference = PaymentReference::query()->findOrFail($booking->payment_reference_id);
        $oldReference->update(['payment_intent_id' => 'pi_coupon_expired']);
        $booking->update(['expires_at' => now()->subSecond()]);

        $this->artisan('bookings:expire-unconfirmed-qrph')->assertExitCode(0);
        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame(CustomerCoupon::STATUS_AVAILABLE, $coupon->fresh()->status);

        $newReference = $this->paymentReference('pi_coupon_new_checkout');
        DB::transaction(fn () => app(CouponRedemptionService::class)->reserve(
            $coupon->fresh(),
            $newReference,
            500,
            100,
        ));
        $this->postPaymentPaidWebhook('evt_coupon_late', [
            'payment_intent_id' => 'pi_coupon_expired',
            'amount' => (int) round((float) $oldReference->amount * 100),
            'currency' => 'PHP',
        ])->assertOk()
            ->assertJsonPath('message', 'Booking already cancelled');

        $this->assertSame(CustomerCoupon::STATUS_RESERVED, $coupon->fresh()->status);
        $this->assertSame(CouponRedemption::STATUS_RESERVED, CouponRedemption::query()
            ->where('payment_reference_id', $newReference->id)
            ->sole()
            ->status);
        $this->assertSame(CouponRedemption::STATUS_RELEASED, CouponRedemption::query()
            ->where('payment_reference_id', $oldReference->id)
            ->sole()
            ->status);
    }

    private function user(): User
    {
        $this->sequence++;
        $suffix = 'coupon-checkout-'.$this->sequence;

        return User::query()->create([
            'username' => $suffix,
            'name' => 'Coupon Checkout Customer',
            'email' => $suffix.'@example.test',
            'phone_number' => '09123456789',
            'password' => 'password',
            'role' => 'user',
            'access_version' => 1,
        ]);
    }

    private function signIn(User $user): void
    {
        $guard = config('auth.multi_guard') ? 'customer' : 'web';
        $suffix = config('auth.multi_guard') ? '_'.$guard : '';
        $this->actingAs($user, $guard)->withSession([
            'access_version_user_id'.$suffix => $user->user_id,
            'access_version'.$suffix => (int) $user->access_version,
            'mfa_passed_at'.$suffix => now()->timestamp,
            'mfa_passed_user_id'.$suffix => $user->user_id,
        ]);
    }

    private function court(): Court
    {
        $this->sequence++;

        return Court::query()->create([
            'name' => 'Coupon Checkout Court '.$this->sequence,
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 500,
            'status' => 'active',
        ]);
    }

    private function plan(array $attributes = []): MembershipPlan
    {
        $this->sequence++;

        return MembershipPlan::query()->create(array_merge([
            'name' => 'Court Coupon Plan '.$this->sequence,
            'description' => 'Single-use court coupon.',
            'price' => 0,
            'type' => 'coupon',
            'discount_type' => 'fixed',
            'discount_value' => 100,
            'discount_percent' => 0,
            'players' => 1,
            'duration_days' => 30,
            'expiry_date' => now('Asia/Manila')->addDays(30)->toDateString(),
            'status' => 'active',
        ], $attributes));
    }

    private function coupon(User $user, array $attributes = []): CustomerCoupon
    {
        $plan = $this->plan();

        return CustomerCoupon::query()->create(array_merge([
            'user_id' => $user->user_id,
            'membership_plan_id' => $plan->id,
            'discount_type' => 'fixed',
            'discount_value' => 100,
            'expires_at' => now('Asia/Manila')->addDays(30)->toDateString(),
            'status' => CustomerCoupon::STATUS_AVAILABLE,
        ], $attributes));
    }

    private function date(): string
    {
        for ($offset = 3; $offset < 20; $offset++) {
            $date = CarbonImmutable::now('Asia/Manila')->addDays($offset)->toDateString();
            if (! BookingHours::isWeekdayClosed($date)) {
                return $date;
            }
        }

        $this->fail('Could not find an open date for the coupon checkout test.');
    }

    private function payload(Court $court, string $date, array $times, ?CustomerCoupon $coupon = null): array
    {
        $payload = [
            'court_id' => $court->id,
            'date' => $date,
            'slots' => array_map(static fn (string $time): string => $date.' '.$time, $times),
            'payment_method' => 'qrph',
            'contact_number' => '09123456789',
            'use_credit' => false,
        ];
        if ($coupon) {
            $payload['customer_coupon_id'] = $coupon->id;
        }

        return $payload;
    }

    private function paymentReference(string $intentId): PaymentReference
    {
        return PaymentReference::query()->create([
            'payment_method' => 'qrph',
            'amount' => 500,
            'cash_due' => 500,
            'cash_paid' => 0,
            'payment_intent_id' => $intentId,
            'credit_status' => 'none',
        ]);
    }

    private function postPaymentPaidWebhook(string $eventId, array $paymentAttributes): TestResponse
    {
        $payload = json_encode([
            'data' => [
                'id' => $eventId,
                'attributes' => [
                    'type' => 'payment.paid',
                    'data' => [
                        'id' => 'pay_'.$eventId,
                        'attributes' => $paymentAttributes,
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $secret = 'coupon-webhook-test-secret';
        config(['services.paymongo.webhook_secret' => $secret]);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

        return $this->call('POST', '/guest-book/payment/qrph/webhook', [], [], [], [
            'HTTP_PAYMONGO_SIGNATURE' => "t={$timestamp},te={$signature},li=",
            'CONTENT_TYPE' => 'application/json',
        ], $payload);
    }
}
