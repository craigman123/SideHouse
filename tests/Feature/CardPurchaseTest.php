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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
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

    private function createPendingPurchase(User $user, MembershipPlan $plan, bool $useCredits = false): CardPurchase
    {
        $this->createProfile($user);
        $created = $this->signIn($user)
            ->postJson(route('user.membership.card-purchases.store'), $this->purchasePayload($plan, $useCredits))
            ->assertCreated();

        return CardPurchase::query()->findOrFail($created->json('purchase_id'));
    }

    private function fakeSuccessfulCardQr(?string $testUrl = null): void
    {
        Http::fake([
            'https://api.paymongo.com/v1/payment_intents' => Http::response([
                'data' => ['id' => 'pi_card_test', 'attributes' => ['client_key' => 'client_card_test']],
            ]),
            'https://api.paymongo.com/v1/payment_methods' => Http::response([
                'data' => ['id' => 'pm_card_test'],
            ]),
            'https://api.paymongo.com/v1/payment_intents/*/attach' => Http::response([
                'data' => [
                    'id' => 'pi_card_test',
                    'attributes' => [
                        'next_action' => [
                            'code' => [
                                'image_url' => 'https://example.test/card-qr.svg',
                                'expires_at' => now()->addMinutes(15)->toIso8601String(),
                                ...($testUrl === null ? [] : ['test_url' => $testUrl]),
                            ],
                        ],
                    ],
                ],
            ]),
        ]);
    }

    private function captureQrLogs(): TestHandler
    {
        $handler = new TestHandler();
        Log::swap(new MonologLogger('card-purchase-test', [$handler]));

        return $handler;
    }

    private function assertQrFailureWasLogged(
        TestHandler $handler,
        string $phase,
        PaymentReference $paymentReference,
        ?int $httpStatus,
        ?string $errorCode,
        ?string $exceptionClass = null,
    ): void {
        $context = [
            'phase' => $phase,
            'http_status' => $httpStatus,
            'paymongo_error_code' => $errorCode,
            'payment_reference_id' => $paymentReference->id,
            'payment_type' => 'card_purchase',
        ];
        if ($exceptionClass !== null) {
            $context['exception_class'] = $exceptionClass;
        }

        $matchingRecords = array_values(array_filter(
            $handler->getRecords(),
            static fn ($record): bool => $record->message === 'PayMongo QR generation failed'
                && $record->context === $context,
        ));

        $this->assertCount(
            1,
            $matchingRecords,
            json_encode(array_map(
                static fn ($record): array => ['message' => $record->message, 'context' => $record->context],
                $handler->getRecords(),
            )),
        );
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

    public function test_card_purchase_qr_exposes_a_valid_test_authorization_url(): void
    {
        Cache::flush();
        config(['services.paymongo.secret' => 'sk_test_fake']);
        $testUrl = 'https://test.paymongo.com/qrph/authorize';
        $this->fakeSuccessfulCardQr($testUrl);

        $user = $this->makeUser();
        $purchase = $this->createPendingPurchase($user, $this->createPlan());
        $qrRoute = route('user.membership.card-purchases.qrph', ['purchase' => $purchase->id]);

        $this->signIn($user)
            ->postJson($qrRoute)
            ->assertOk()
            ->assertJsonPath('test_url', $testUrl);

        $cacheKey = 'paymongo:qrph:test-url:card-purchase:'.$purchase->id.':'.hash('sha256', 'pi_card_test');
        $this->assertSame($testUrl, Cache::get($cacheKey));

        $this->signIn($user)
            ->postJson($qrRoute)
            ->assertOk()
            ->assertJsonPath('test_url', $testUrl);

        $this->signIn($user)
            ->get(route('user.membership.card-purchases.waiting', ['purchase' => $purchase->id]))
            ->assertOk()
            ->assertSee('data-paymongo-test-mode="true"', false)
            ->assertSee('id="qrTestPaymentLink"', false)
            ->assertSee('Authorize payment (test mode)')
            ->assertSee('rel="noopener noreferrer"', false)
            ->assertSee('aria-label="Authorize this Card purchase in PayMongo test mode"', false);
    }

    public function test_card_purchase_live_mode_never_returns_or_caches_the_test_url(): void
    {
        Cache::flush();
        config(['services.paymongo.secret' => 'sk_live_fake']);
        $testUrl = 'https://test.paymongo.com/qrph/authorize';
        $this->fakeSuccessfulCardQr($testUrl);

        $user = $this->makeUser();
        $purchase = $this->createPendingPurchase($user, $this->createPlan());

        $this->signIn($user)
            ->postJson(route('user.membership.card-purchases.qrph', ['purchase' => $purchase->id]))
            ->assertOk()
            ->assertJsonMissingPath('test_url')
            ->assertDontSee($testUrl);

        $cacheKey = 'paymongo:qrph:test-url:card-purchase:'.$purchase->id.':'.hash('sha256', 'pi_card_test');
        $this->assertFalse(Cache::has($cacheKey));

        $this->signIn($user)
            ->get(route('user.membership.card-purchases.waiting', ['purchase' => $purchase->id]))
            ->assertOk()
            ->assertSee('data-paymongo-test-mode="false"', false)
            ->assertDontSee($testUrl)
            ->assertDontSee('sk_live_fake');
    }

    public function test_card_purchase_qr_rejects_non_paymongo_test_urls(): void
    {
        Cache::flush();
        config(['services.paymongo.secret' => 'sk_test_fake']);
        $this->fakeSuccessfulCardQr('https://paymongo.com.evil.example/authorize');

        $user = $this->makeUser();
        $purchase = $this->createPendingPurchase($user, $this->createPlan());

        $this->signIn($user)
            ->postJson(route('user.membership.card-purchases.qrph', ['purchase' => $purchase->id]))
            ->assertOk()
            ->assertJsonMissingPath('test_url');

        $cacheKey = 'paymongo:qrph:test-url:card-purchase:'.$purchase->id.':'.hash('sha256', 'pi_card_test');
        $this->assertFalse(Cache::has($cacheKey));
    }

    public function test_card_purchase_qr_provider_failures_log_only_safe_phase_and_error_fields(): void
    {
        $logHandler = $this->captureQrLogs();
        config(['services.paymongo.secret' => 'sk_test_secret_marker']);

        $intentSuccess = [
            'data' => ['id' => 'pi_failure_test', 'attributes' => ['client_key' => 'client_failure_test']],
        ];
        $methodSuccess = ['data' => ['id' => 'pm_failure_test']];
        $attachSuccess = [
            'data' => [
                'id' => 'pi_failure_test',
                'attributes' => [
                    'next_action' => [
                        'code' => [
                            'image_url' => 'https://example.test/unused-qr.svg',
                            'expires_at' => now()->addMinutes(15)->toIso8601String(),
                        ],
                    ],
                ],
            ],
        ];
        $currentFailurePhase = null;
        Http::fake(function (ClientRequest $request) use (
            &$currentFailurePhase,
            $intentSuccess,
            $methodSuccess,
            $attachSuccess,
        ) {
            $phase = str_ends_with($request->url(), '/payment_intents')
                ? 'intent'
                : (str_ends_with($request->url(), '/payment_methods')
                    ? 'method'
                    : (str_ends_with($request->url(), '/attach') ? 'attach' : null));

            if ($phase === $currentFailurePhase) {
                return Http::response([
                    'errors' => [[
                        'code' => $phase.'_rejected',
                        'detail' => 'response-body-must-not-be-logged',
                    ]],
                ], 422);
            }

            return match ($phase) {
                'intent' => Http::response($intentSuccess),
                'method' => Http::response($methodSuccess),
                'attach' => Http::response($attachSuccess),
                default => Http::response([], 500),
            };
        });

        foreach ([
            'intent' => 'intent_rejected',
            'method' => 'method_rejected',
            'attach' => 'attach_rejected',
        ] as $phase => $errorCode) {
            $currentFailurePhase = $phase;
            $user = $this->makeUser();
            $plan = $this->createPlan();
            $purchase = $this->createPendingPurchase($user, $plan);

            $this->signIn($user)
                ->postJson(route('user.membership.card-purchases.qrph', ['purchase' => $purchase->id]))
                ->assertStatus(502)
                ->assertJsonPath('message', 'Could not start payment. Please try again.');

            $paymentReference = PaymentReference::query()->findOrFail($purchase->payment_reference_id);
            $this->assertNull($paymentReference->payment_intent_id);
            $this->assertQrFailureWasLogged($logHandler, $phase, $paymentReference, 422, $errorCode);
        }
    }

    public function test_card_purchase_qr_connection_failure_releases_claim_and_retry_reuses_intent_key(): void
    {
        $logHandler = $this->captureQrLogs();
        config(['services.paymongo.secret' => 'sk_test_secret_marker']);

        $user = $this->makeUser();
        $plan = $this->createPlan();
        $purchase = $this->createPendingPurchase($user, $plan);
        $paymentReference = PaymentReference::query()->findOrFail($purchase->payment_reference_id);
        $intentAttempts = 0;
        $idempotencyKeys = [];

        Http::fake(function (ClientRequest $request) use (&$intentAttempts, &$idempotencyKeys) {
            if ($request->url() === 'https://api.paymongo.com/v1/payment_intents') {
                $intentAttempts++;
                $idempotencyKeys[] = $request->header('Idempotency-Key')[0] ?? null;
                if ($intentAttempts === 1) {
                    throw new ConnectionException('sk_live_secret_marker must not be logged');
                }

                return Http::response([
                    'data' => ['id' => 'pi_retry_test', 'attributes' => ['client_key' => 'client_retry_test']],
                ]);
            }

            if ($request->url() === 'https://api.paymongo.com/v1/payment_methods') {
                return Http::response(['data' => ['id' => 'pm_retry_test']]);
            }

            if (str_ends_with($request->url(), '/attach')) {
                return Http::response([
                    'data' => [
                        'id' => 'pi_retry_test',
                        'attributes' => [
                            'next_action' => [
                                'code' => [
                                    'image_url' => 'https://example.test/retry-qr.svg',
                                    'expires_at' => now()->addMinutes(15)->toIso8601String(),
                                ],
                            ],
                        ],
                    ],
                ]);
            }

            return Http::response([], 500);
        });

        $this->signIn($user)
            ->postJson(route('user.membership.card-purchases.qrph', ['purchase' => $purchase->id]))
            ->assertStatus(502)
            ->assertJsonPath('message', 'Payment provider did not respond. Please try again.');

        $this->assertNull($paymentReference->fresh()->payment_intent_id);
        $this->assertQrFailureWasLogged(
            $logHandler,
            'intent',
            $paymentReference,
            null,
            null,
            ConnectionException::class,
        );

        $this->postJson(route('user.membership.card-purchases.qrph', ['purchase' => $purchase->id]))
            ->assertOk()
            ->assertJsonPath('qr_image_url', 'https://example.test/retry-qr.svg');

        $this->assertSame(2, $intentAttempts);
        $this->assertSame([
            'qrph-intent-'.$paymentReference->id,
            'qrph-intent-'.$paymentReference->id,
        ], $idempotencyKeys);
        $this->assertSame('pi_retry_test', $paymentReference->fresh()->payment_intent_id);
    }

    public function test_card_purchase_qr_attach_without_an_image_is_logged_and_returns_json_message(): void
    {
        $logHandler = $this->captureQrLogs();
        config(['services.paymongo.secret' => 'sk_test_fake']);

        $user = $this->makeUser();
        $plan = $this->createPlan();
        $purchase = $this->createPendingPurchase($user, $plan);
        $paymentReference = PaymentReference::query()->findOrFail($purchase->payment_reference_id);

        Http::fake([
            'https://api.paymongo.com/v1/payment_intents' => Http::response([
                'data' => ['id' => 'pi_no_qr_test', 'attributes' => ['client_key' => 'client_no_qr_test']],
            ]),
            'https://api.paymongo.com/v1/payment_methods' => Http::response([
                'data' => ['id' => 'pm_no_qr_test'],
            ]),
            'https://api.paymongo.com/v1/payment_intents/*/attach' => Http::response([
                'data' => ['id' => 'pi_no_qr_test', 'attributes' => ['next_action' => []]],
            ]),
        ]);

        $this->signIn($user)
            ->postJson(route('user.membership.card-purchases.qrph', ['purchase' => $purchase->id]))
            ->assertStatus(502)
            ->assertJsonPath('message', 'Could not generate QR. Please try again.');

        $this->assertNull($paymentReference->fresh()->payment_intent_id);
        $this->assertQrFailureWasLogged($logHandler, 'no-qr-image', $paymentReference, 200, null);
    }

    public function test_unexpected_card_qr_error_returns_json_and_releases_claim(): void
    {
        $logHandler = $this->captureQrLogs();
        config(['services.paymongo.secret' => 'sk_test_fake']);

        $user = $this->makeUser();
        $plan = $this->createPlan();
        $purchase = $this->createPendingPurchase($user, $plan);
        $paymentReference = PaymentReference::query()->findOrFail($purchase->payment_reference_id);

        Http::fake([
            'https://api.paymongo.com/v1/payment_intents' => Http::response([
                'data' => ['id' => 'pi_malformed_test', 'attributes' => []],
            ]),
        ]);

        $this->signIn($user)
            ->postJson(route('user.membership.card-purchases.qrph', ['purchase' => $purchase->id]))
            ->assertStatus(500)
            ->assertJsonPath('message', 'Could not generate the payment QR. Please try again.');

        $this->assertNull($paymentReference->fresh()->payment_intent_id);
        $this->assertQrFailureWasLogged(
            $logHandler,
            'intent',
            $paymentReference,
            200,
            null,
            \ErrorException::class,
        );
    }

    public function test_card_purchase_without_credits_sends_five_hundred_pesos_in_centavos(): void
    {
        config(['services.paymongo.secret' => 'sk_test_fake']);
        $this->fakeSuccessfulCardQr();

        $user = $this->makeUser();
        $plan = $this->createPlan(['price' => 500]);
        $purchase = $this->createPendingPurchase($user, $plan);

        $this->postJson(route('user.membership.card-purchases.qrph', ['purchase' => $purchase->id]))
            ->assertOk();

        Http::assertSent(static function (ClientRequest $request): bool {
            if (!str_ends_with($request->url(), '/payment_intents')) {
                return false;
            }

            return ($request->data()['data']['attributes']['amount'] ?? null) === 50000;
        });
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

    public function test_crafted_purchase_request_is_refused_when_card_plan_is_inactive(): void
    {
        $user = $this->makeUser();
        $this->createProfile($user);
        $plan = $this->createPlan(['status' => 'inactive']);

        $this->signIn($user)
            ->postJson(
                route('user.membership.card-purchases.store'),
                $this->purchasePayload($plan, false),
            )
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This Card plan is not available for online purchase.');

        $this->assertDatabaseCount('card_purchases', 0);
        $this->assertDatabaseCount('payment_reference', 0);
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
