<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BusinessSetting;
use App\Models\CardPurchase;
use App\Models\CreditPaymentHold;
use App\Models\CreditTransaction;
use App\Models\CreditWallet;
use App\Models\Court;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\MembershipProfile;
use App\Models\PaymentReference;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CardPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role = 'user'): User
    {
        static $sequence = 0;
        $sequence++;

        return User::create([
            'username' => "card-purchase-{$role}-{$sequence}",
            'name' => ucfirst($role).' Purchaser',
            'email' => "card-purchase-{$role}-{$sequence}@example.test",
            'phone_number' => '09123456789',
            'password' => 'password',
            'role' => $role,
            'access_version' => 1,
        ]);
    }

    private function signIn(User $user, array $extraSession = []): self
    {
        return $this->actingAs($user)->withSession(array_merge([
            'access_version_user_id' => $user->user_id,
            'access_version' => (int) $user->access_version,
            'mfa_passed_at' => now()->timestamp,
            'mfa_passed_user_id' => $user->user_id,
        ], $extraSession));
    }

    private function createProfile(User $user): MembershipProfile
    {
        return MembershipProfile::query()->create([
            'user_id' => $user->user_id,
            'skill_level' => 'beginner',
            'contact_name' => $user->name,
            'contact_email' => $user->email,
            'contact_phone' => $user->phone_number,
            'joined_at' => now(),
        ]);
    }

    private function createPlan(array $attributes = []): MembershipPlan
    {
        return MembershipPlan::query()->create(array_merge([
            'name' => 'Online Card',
            'description' => 'Card purchase test',
            'price' => 500,
            'type' => 'card',
            'discount_type' => 'percentage',
            'discount_value' => 15,
            'discount_percent' => 15,
            'players' => 1,
            'duration_days' => 30,
            'expiry_date' => null,
            'status' => 'active',
        ], $attributes));
    }

    private function purchasePayload(MembershipPlan $plan, bool $useCredits = true): array
    {
        return [
            'membership_plan_id' => $plan->id,
            'use_credits' => $useCredits,
        ];
    }

    public function test_pending_purchase_holds_credits_and_double_submit_returns_the_same_purchase(): void
    {
        $user = $this->makeUser();
        $this->createProfile($user);
        $plan = $this->createPlan(['price' => 500.50]);
        $wallet = CreditWallet::query()->create([
            'user_id' => $user->user_id,
            'given_balance' => 100,
            'reserved_balance' => 50,
        ]);

        $first = $this->signIn($user)
            ->postJson(route('user.membership.card-purchases.store'), $this->purchasePayload($plan) + [
                'plan_price' => 1,
                'amount_due' => 0,
                'credits_applied' => 999,
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'pending');
        $purchaseId = $first->json('purchase_id');

        $second = $this->postJson(route('user.membership.card-purchases.store'), $this->purchasePayload($plan))
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('existing', true)
            ->assertJsonPath('purchase_id', $purchaseId);

        $purchase = CardPurchase::query()->findOrFail($purchaseId);
        $this->assertSame('500.50', $purchase->plan_price);
        $this->assertSame('350.50', $purchase->amount_due);
        $this->assertSame(150, $purchase->credits_applied);
        $this->assertNull($purchase->expiry_date);
        $this->assertSame(30, $purchase->duration_days);
        $this->assertTrue($purchase->expires_at->between(now()->addMinutes(14), now()->addMinutes(16)));
        $this->assertDatabaseCount('card_purchases', 1);
        $this->assertDatabaseCount('payment_reference', 1);
        $this->assertDatabaseCount('memberships', 0);
        $this->assertSame(0, (int) $wallet->fresh()->given_balance);
        $this->assertSame(0, (int) $wallet->fresh()->reserved_balance);
        $this->assertDatabaseHas('credit_payment_holds', [
            'id' => $purchase->credit_hold_id,
            'payment_reference_id' => $purchase->payment_reference_id,
            'given_held' => 100,
            'reserved_held' => 50,
            'status' => 'held',
        ]);
        $this->assertSame(2, CreditTransaction::query()->count());
        $this->assertSame(2, CreditTransaction::query()->where('reason', 'card_purchase')->count());
    }

    public function test_card_purchase_qr_uses_the_snapshot_remainder_and_existing_paymongo_intent_flow(): void
    {
        Http::fake([
            'https://api.paymongo.com/v1/payment_intents' => Http::response([
                'data' => ['id' => 'pi_card_test', 'attributes' => ['client_key' => 'client_card_test']],
            ]),
            'https://api.paymongo.com/v1/payment_methods' => Http::response([
                'data' => ['id' => 'pm_card_test'],
            ]),
            'https://api.paymongo.com/v1/payment_intents/pi_card_test/attach' => Http::response([
                'data' => [
                    'id' => 'pi_card_test',
                    'attributes' => [
                        'next_action' => [
                            'code' => [
                                'image_url' => 'https://example.test/card-qr.svg',
                                'expires_at' => now()->addMinutes(15)->toIso8601String(),
                            ],
                        ],
                    ],
                ],
            ]),
        ]);
        config(['services.paymongo.secret' => 'sk_test_fake']);

        $user = $this->makeUser();
        $this->createProfile($user);
        $plan = $this->createPlan(['price' => 500.50]);
        CreditWallet::query()->create([
            'user_id' => $user->user_id,
            'given_balance' => 100,
            'reserved_balance' => 50,
        ]);
        $created = $this->signIn($user)
            ->postJson(route('user.membership.card-purchases.store'), $this->purchasePayload($plan))
            ->assertCreated();
        $purchase = CardPurchase::query()->findOrFail($created->json('purchase_id'));

        $this->get(route('user.membership.card-purchases.waiting', ['purchase' => $purchase->id]))
            ->assertOk()
            ->assertSee('₱350.50')
            ->assertSee('Payment hold ends in');

        $this->postJson(route('user.membership.card-purchases.qrph', ['purchase' => $purchase->id]))
            ->assertOk()
            ->assertJsonPath('qr_image_url', 'https://example.test/card-qr.svg');

        $paymentReference = PaymentReference::query()->findOrFail($purchase->payment_reference_id);
        $this->assertSame('pi_card_test', $paymentReference->payment_intent_id);
        $this->assertSame('https://example.test/card-qr.svg', $paymentReference->qr_image_url);
        Http::assertSent(function (ClientRequest $request) use ($purchase): bool {
            $attributes = $request->data()['data']['attributes'] ?? [];

            return str_ends_with($request->url(), '/payment_intents')
                && ($attributes['amount'] ?? null) === 35050
                && ($attributes['metadata']['card_purchase_id'] ?? null) === (string) $purchase->id;
        });
        Http::assertSentCount(3);
    }

    public function test_zero_total_acquire_debits_once_and_creates_active_membership_without_qr(): void
    {
        Http::fake();
        $settings = BusinessSetting::query()->firstOrCreate([], [
            'open_hour' => 8,
            'close_hour' => 22,
            'step_minutes' => 60,
            'min_duration_hours' => 1,
            'max_duration_hours' => 10,
            'closed_weekdays' => [],
        ]);
        $settings->update([
            'open_hour' => 8,
            'close_hour' => 22,
            'step_minutes' => 60,
            'min_duration_hours' => 1,
            'max_duration_hours' => 10,
            'closed_weekdays' => [],
        ]);
        Cache::forget('business_settings.current');
        $user = $this->makeUser();
        $this->createProfile($user);
        $plan = $this->createPlan(['price' => 500]);
        CreditWallet::query()->create([
            'user_id' => $user->user_id,
            'given_balance' => 600,
            'reserved_balance' => 0,
        ]);

        $this->signIn($user)
            ->postJson(route('user.membership.card-purchases.store'), $this->purchasePayload($plan))
            ->assertCreated()
            ->assertJsonPath('status', 'paid')
            ->assertJsonPath('message', 'Discount acquired.');

        $purchase = CardPurchase::query()->firstOrFail();
        $this->assertSame('paid', $purchase->status);
        $this->assertSame(500, $purchase->credits_applied);
        $this->assertSame('0.00', $purchase->amount_due);
        $this->assertSame(now('Asia/Manila')->addDays(30)->toDateString(), $purchase->expiry_date->toDateString());
        $this->assertNotNull($purchase->membership_id);
        $this->assertDatabaseHas('memberships', [
            'id' => $purchase->membership_id,
            'user_id' => $user->user_id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
        ]);
        $this->assertSame('paid', CreditPaymentHold::query()->findOrFail($purchase->credit_hold_id)->status);
        $this->assertSame(1, CreditTransaction::query()->count());
        $this->assertSame(1, CreditTransaction::query()->where('reason', 'card_purchase')->count());
        $this->assertNull($purchase->paymentReference->payment_intent_id);
        Http::assertNothingSent();

        $court = Court::query()->create([
            'name' => 'Paid Card Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 500,
            'status' => 'active',
        ]);
        $date = now()->addDay()->toDateString();
        $bookingResponse = $this->postJson(route('book.store'), [
            'court_id' => $court->id,
            'date' => $date,
            'slots' => [$date.' 09:00'],
            'payment_method' => 'qrph',
            'contact_number' => $user->phone_number,
            'use_credit' => false,
            'idempotency_token' => str_repeat('d', 32),
        ])->assertOk();
        $this->assertSame(425.0, (float) $bookingResponse->json('bookings.0.amount'));

        $this->postJson(route('user.membership.card-purchases.store'), $this->purchasePayload($plan))
            ->assertStatus(409)
            ->assertJsonPath('message', 'You already have an active Card for this plan.');
        $this->assertSame(1, CreditTransaction::query()->count());
        $this->assertDatabaseCount('memberships', 1);
    }

    public function test_deactivated_card_no_longer_applies_its_booking_discount(): void
    {
        $settings = BusinessSetting::query()->firstOrCreate([], [
            'open_hour' => 8,
            'close_hour' => 22,
            'step_minutes' => 60,
            'min_duration_hours' => 1,
            'max_duration_hours' => 10,
            'closed_weekdays' => [],
        ]);
        $settings->update([
            'open_hour' => 8,
            'close_hour' => 22,
            'step_minutes' => 60,
            'min_duration_hours' => 1,
            'max_duration_hours' => 10,
            'closed_weekdays' => [],
        ]);
        Cache::forget('business_settings.current');
        $user = $this->makeUser();
        $this->createProfile($user);
        $plan = $this->createPlan();
        $membership = Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $plan->id,
            'start_date' => now('Asia/Manila')->toDateString(),
            'expiry_date' => now('Asia/Manila')->addDays(30)->toDateString(),
            'status' => 'active',
        ]);
        $this->signIn($user)
            ->postJson(route('user.membership.cards.deactivate', ['membership' => $membership->id]))
            ->assertOk();

        $court = Court::query()->create([
            'name' => 'Deactivated Card Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 500,
            'status' => 'active',
        ]);
        $date = now('Asia/Manila')->addDay()->toDateString();
        $response = $this->postJson(route('book.store'), [
            'court_id' => $court->id,
            'date' => $date,
            'slots' => [$date.' 09:00'],
            'payment_method' => 'qrph',
            'contact_number' => $user->phone_number,
            'use_credit' => false,
            'idempotency_token' => str_repeat('e', 32),
        ]);
        $response->assertOk();

        $this->assertSame('cancelled', $membership->fresh()->status);
        $this->assertSame(500.0, (float) $response->json('bookings.0.amount'));
    }

    public function test_expired_membership_allows_repurchase_and_fixed_plan_expiry_is_snapshotted(): void
    {
        $user = $this->makeUser();
        $this->createProfile($user);
        $planExpiry = now('Asia/Manila')->addDays(10)->toDateString();
        $plan = $this->createPlan(['expiry_date' => $planExpiry]);
        Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $plan->id,
            'start_date' => now()->subMonth()->toDateString(),
            'expiry_date' => now('Asia/Manila')->subDay()->toDateString(),
            'status' => 'active',
        ]);

        $response = $this->signIn($user)
            ->postJson(route('user.membership.card-purchases.store'), $this->purchasePayload($plan, false))
            ->assertCreated()
            ->assertJsonPath('status', 'pending');

        $purchase = CardPurchase::query()->findOrFail($response->json('purchase_id'));
        $this->assertSame($planExpiry, $purchase->expiry_date->toDateString());
    }

    public function test_partial_unique_index_blocks_two_pending_purchases_for_the_same_user_and_plan(): void
    {
        $user = $this->makeUser();
        $plan = $this->createPlan();
        $snapshot = [
            'user_id' => $user->user_id,
            'membership_plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'plan_price' => $plan->price,
            'discount_type' => $plan->discount_type,
            'discount_value' => $plan->discount_value,
            'duration_days' => $plan->duration_days,
            'credits_applied' => 0,
            'amount_due' => $plan->price,
            'status' => 'pending',
        ];
        CardPurchase::query()->create($snapshot);

        $this->expectException(\Illuminate\Database\QueryException::class);
        CardPurchase::query()->create($snapshot);
    }

    public function test_positive_remainder_below_qr_minimum_is_rejected_before_holding_credits(): void
    {
        config(['credit.qr_minimum_php' => 10]);
        $user = $this->makeUser();
        $this->createProfile($user);
        $plan = $this->createPlan(['price' => 500.50]);
        $wallet = CreditWallet::query()->create([
            'user_id' => $user->user_id,
            'given_balance' => 500,
            'reserved_balance' => 0,
        ]);

        $this->signIn($user)
            ->postJson(route('user.membership.card-purchases.store'), $this->purchasePayload($plan))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The remaining amount is below the ₱10.00 minimum for QR payment. Turn off credits or choose another Card plan.');

        $this->assertSame(500, (int) $wallet->fresh()->given_balance);
        $this->assertDatabaseCount('card_purchases', 0);
        $this->assertDatabaseCount('payment_reference', 0);
        $this->assertDatabaseCount('credit_payment_holds', 0);
        $this->assertDatabaseCount('credit_transactions', 0);
    }

    public function test_plan_below_qr_minimum_is_blocked_even_when_credits_cover_it(): void
    {
        config(['credit.qr_minimum_php' => 10]);
        $user = $this->makeUser();
        $this->createProfile($user);
        $plan = $this->createPlan(['price' => 5]);
        $wallet = CreditWallet::query()->create([
            'user_id' => $user->user_id,
            'given_balance' => 5,
            'reserved_balance' => 0,
        ]);
        $this->signIn($user);

        $this->getJson(route('user.membership.card-purchase-preview', ['membershipPlan' => $plan->id]))
            ->assertOk()
            ->assertJsonPath('payment_available', false)
            ->assertJsonPath('payment_warning', "This Card plan's price is below the ₱10.00 minimum for online purchase.");

        $this->postJson(route('user.membership.card-purchases.store'), $this->purchasePayload($plan))
            ->assertUnprocessable()
            ->assertJsonPath('message', "This Card plan's price is below the ₱10.00 minimum for online purchase.");

        $this->assertSame(5, (int) $wallet->fresh()->given_balance);
        $this->assertDatabaseCount('card_purchases', 0);
        $this->assertDatabaseCount('payment_reference', 0);
        $this->assertDatabaseCount('credit_payment_holds', 0);
        $this->assertDatabaseCount('credit_transactions', 0);
    }

    public function test_guests_nonmembers_and_admin_view_as_cannot_purchase_cards(): void
    {
        $plan = $this->createPlan();
        $url = route('user.membership.card-purchases.store');
        $payload = $this->purchasePayload($plan);

        $this->postJson($url, $payload)->assertUnauthorized();

        $user = $this->makeUser();
        $this->signIn($user)
            ->postJson($url, $payload)
            ->assertForbidden()
            ->assertJsonPath('message', 'Join as a member before purchasing a Card.');

        $admin = $this->makeUser('admin');
        $this->signIn($admin, ['view_as' => 'customer'])
            ->postJson($url, $payload)
            ->assertForbidden()
            ->assertJsonPath('message', 'Switch back to your own account to purchase a Card.');

        $this->assertDatabaseCount('card_purchases', 0);
        $this->assertDatabaseCount('payment_reference', 0);
    }

    public function test_only_the_purchase_owner_can_open_waiting_status_or_qr_routes(): void
    {
        Http::fake();
        config(['services.paymongo.secret' => 'sk_test_fake']);

        $owner = $this->makeUser();
        $this->createProfile($owner);
        $plan = $this->createPlan();
        $created = $this->signIn($owner)
            ->postJson(route('user.membership.card-purchases.store'), $this->purchasePayload($plan, false))
            ->assertCreated();
        $purchase = CardPurchase::query()->findOrFail($created->json('purchase_id'));
        $otherUser = $this->makeUser();
        $this->createProfile($otherUser);

        $this->signIn($otherUser)
            ->get(route('user.membership.card-purchases.waiting', ['purchase' => $purchase->id]))
            ->assertForbidden();
        $this->getJson(route('user.membership.card-purchases.status', ['purchase' => $purchase->id]))
            ->assertNotFound();
        $this->postJson(route('user.membership.card-purchases.qrph', ['purchase' => $purchase->id]))
            ->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_expiry_command_releases_only_card_purchase_credit_holds(): void
    {
        $user = $this->makeUser();
        $this->createProfile($user);
        $plan = $this->createPlan();
        $wallet = CreditWallet::query()->create([
            'user_id' => $user->user_id,
            'given_balance' => 100,
            'reserved_balance' => 50,
        ]);
        $created = $this->signIn($user)
            ->postJson(route('user.membership.card-purchases.store'), $this->purchasePayload($plan))
            ->assertCreated();
        $purchase = CardPurchase::query()->findOrFail($created->json('purchase_id'));
        $purchase->update(['expires_at' => now()->subMinute()]);

        Artisan::call('membership:expire-card-purchases');

        $this->assertSame('expired', $purchase->fresh()->status);
        $this->assertSame('released', $purchase->creditHold->fresh()->status);
        $this->assertSame('released', $purchase->paymentReference->fresh()->credit_status);
        $this->assertSame(100, (int) $wallet->fresh()->given_balance);
        $this->assertSame(50, (int) $wallet->fresh()->reserved_balance);
        $this->assertSame(2, CreditTransaction::query()->where('reason', 'card_purchase_expiry')->count());
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_pending_purchase_does_not_apply_the_membership_booking_discount(): void
    {
        Cache::flush();
        $businessSettings = BusinessSetting::query()->firstOrCreate([], [
            'open_hour' => 8,
            'close_hour' => 22,
            'step_minutes' => 60,
            'min_duration_hours' => 1,
            'max_duration_hours' => 10,
            'closed_weekdays' => [],
        ]);
        $businessSettings->update([
            'open_hour' => 8,
            'close_hour' => 22,
            'step_minutes' => 60,
            'min_duration_hours' => 1,
            'max_duration_hours' => 10,
            'closed_weekdays' => [],
        ]);
        Cache::forget('business_settings.current');
        $user = $this->makeUser();
        $this->createProfile($user);
        $plan = $this->createPlan(['discount_percent' => 15]);
        $this->signIn($user)
            ->postJson(route('user.membership.card-purchases.store'), $this->purchasePayload($plan, false))
            ->assertCreated();

        $court = Court::query()->create([
            'name' => 'Card Purchase Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 500,
            'status' => 'active',
        ]);
        $date = now()->addDay()->toDateString();
        $bookingResponse = $this->postJson(route('book.store'), [
            'court_id' => $court->id,
            'date' => $date,
            'slots' => [$date.' 09:00'],
            'payment_method' => 'qrph',
            'contact_number' => $user->phone_number,
            'use_credit' => false,
            'idempotency_token' => str_repeat('c', 32),
        ])->assertOk();

        $this->assertSame(500.0, (float) $bookingResponse->json('bookings.0.amount'));
        $this->assertSame(0, Membership::query()->count());
        $this->assertSame('pending', CardPurchase::query()->firstOrFail()->status);
        $this->assertSame('pending', Booking::query()->firstOrFail()->status);
    }
}
