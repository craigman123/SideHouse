<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Court;
use App\Models\PaymentReference;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BookingQrGenerationTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_load_qr_for_their_own_booking(): void
    {
        $customer = $this->makeUser('qr-customer');
        $booking = $this->makeBooking($customer);
        $this->fakePaymongo();

        $this->signIn($customer)
            ->postJson(route('book.payment.qrph'), ['booking_id' => $booking->id])
            ->assertOk()
            ->assertJsonPath('qr_image_url', 'https://paymongo.example/qr.png');
    }

    public function test_guest_can_load_qr_for_their_own_booking_with_poll_token(): void
    {
        $booking = $this->makeBooking(null, 'guest-qr-token');
        $this->fakePaymongo();

        $this->postJson(route('guest.book.payment.qrph'), [
            'booking_id' => $booking->id,
            'token' => 'guest-qr-token',
        ])->assertOk()
            ->assertJsonPath('qr_image_url', 'https://paymongo.example/qr.png');
    }

    public function test_different_customer_cannot_load_another_customers_qr(): void
    {
        $owner = $this->makeUser('qr-owner');
        $otherCustomer = $this->makeUser('qr-other');
        $booking = $this->makeBooking($owner);

        $this->signIn($otherCustomer)
            ->postJson(route('book.payment.qrph'), ['booking_id' => $booking->id])
            ->assertForbidden();
    }

    public function test_customer_waiting_page_uses_customer_qr_route(): void
    {
        $customer = $this->makeUser('qr-page');
        $booking = $this->makeBooking($customer);

        $this->signIn($customer)
            ->get(route('book.waiting', ['booking' => $booking->id]))
            ->assertOk()
            ->assertSee('data-create-qr-url="'.route('book.payment.qrph').'"', false)
            ->assertDontSee('data-create-qr-url="'.route('guest.book.payment.qrph').'"', false);
    }

    public function test_test_key_shows_and_caches_qr_simulation_link_until_expiry(): void
    {
        Cache::flush();
        $booking = $this->makeBooking(null, 'test-qr-token');
        $testUrl = 'https://test.paymongo.com/test-payment';
        $this->fakePaymongo($testUrl);

        $this->postJson(route('guest.book.payment.qrph'), [
            'booking_id' => $booking->id,
            'token' => 'test-qr-token',
        ])->assertOk()
            ->assertJsonPath('test_url', $testUrl);

        $cacheKey = 'paymongo:qrph:test-url:'.$booking->id.':'.hash('sha256', 'pi_qr_test');
        $this->assertSame($testUrl, Cache::get($cacheKey));

        $this->get(route('guest.book.waiting', [
            'booking' => $booking->id,
            'token' => 'test-qr-token',
        ]))->assertOk()
            ->assertSee('data-paymongo-test-mode="true"', false)
            ->assertSee('id="qrTestPaymentLink"', false)
            ->assertSee('Simulate payment (test mode)');

        $this->postJson(route('guest.book.payment.qrph'), [
            'booking_id' => $booking->id,
            'token' => 'test-qr-token',
        ])->assertOk()
            ->assertJsonPath('test_url', $testUrl);

        Http::assertSentCount(3);

        $this->travel(61)->minutes();
        $this->assertFalse(Cache::has($cacheKey));
        $this->travelBack();
    }

    public function test_live_key_never_exposes_the_qr_simulation_link(): void
    {
        Cache::flush();
        $booking = $this->makeBooking(null, 'live-qr-token');
        $testUrl = 'https://test.paymongo.com/test-payment';
        $this->fakePaymongo($testUrl, 'sk_live_fake');

        $this->postJson(route('guest.book.payment.qrph'), [
            'booking_id' => $booking->id,
            'token' => 'live-qr-token',
        ])->assertOk()
            ->assertJsonMissingPath('test_url');

        $this->get(route('guest.book.waiting', [
            'booking' => $booking->id,
            'token' => 'live-qr-token',
        ]))->assertOk()
            ->assertSee('data-paymongo-test-mode="false"', false)
            ->assertSee('id="qrTestPaymentLink"', false)
            ->assertDontSee($testUrl)
            ->assertDontSee('sk_live_fake');

        $this->assertFalse(Cache::has(
            'paymongo:qrph:test-url:'.$booking->id.':'.hash('sha256', 'pi_qr_test'),
        ));
    }

    public function test_missing_test_url_keeps_the_simulation_link_hidden(): void
    {
        Cache::flush();
        $booking = $this->makeBooking(null, 'missing-qr-token');
        $this->fakePaymongo();

        $this->postJson(route('guest.book.payment.qrph'), [
            'booking_id' => $booking->id,
            'token' => 'missing-qr-token',
        ])->assertOk()
            ->assertJsonMissingPath('test_url');

        $this->get(route('guest.book.waiting', [
            'booking' => $booking->id,
            'token' => 'missing-qr-token',
        ]))->assertOk()
            ->assertSee('data-paymongo-test-mode="true"', false)
            ->assertSee('id="qrTestPaymentLink"', false)
            ->assertDontSee('href="https://test.paymongo.com/test-payment"', false);
    }

    private function fakePaymongo(?string $testUrl = null, string $secretKey = 'sk_test_qr'): void
    {
        config(['services.paymongo.secret' => $secretKey]);

        Http::fake([
            'api.paymongo.com/v1/payment_intents' => Http::response([
                'data' => [
                    'id' => 'pi_qr_test',
                    'attributes' => ['client_key' => 'client_qr_test'],
                ],
            ]),
            'api.paymongo.com/v1/payment_methods' => Http::response([
                'data' => ['id' => 'pm_qr_test'],
            ]),
            'api.paymongo.com/v1/payment_intents/pi_qr_test/attach' => Http::response([
                'data' => [
                    'id' => 'pi_qr_test',
                    'attributes' => [
                        'next_action' => [
                            'code' => [
                                'image_url' => 'https://paymongo.example/qr.png',
                                'expires_at' => now()->addHour()->timestamp,
                                ...($testUrl === null ? [] : ['test_url' => $testUrl]),
                            ],
                        ],
                    ],
                ],
            ]),
        ]);
    }

    private function makeBooking(?User $user, ?string $pollToken = null): Booking
    {
        static $sequence = 0;
        $sequence++;

        $court = Court::create([
            'name' => 'QR Court '.$sequence,
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 100,
            'status' => 'active',
        ]);
        $reference = PaymentReference::create([
            'payment_method' => 'qrph',
            'amount' => 100,
            'cash_due' => 100,
        ]);

        return Booking::create([
            'user_id' => $user?->user_id,
            'customer_name' => $user?->name ?? 'Guest QR Customer',
            'contact_number' => '09123456789',
            'court_id' => $court->id,
            'payment_reference_id' => $reference->id,
            'date' => now()->addDay()->toDateString(),
            'start_time' => '18:00',
            'end_time' => '19:00',
            'amount' => 100,
            'cash_due' => 100,
            'payment_method' => 'qrph',
            'poll_token' => $pollToken ?? str_repeat('t', 40),
            'expires_at' => now()->addMinutes(15),
            'status' => 'pending',
        ]);
    }

    private function makeUser(string $username): User
    {
        return User::create([
            'name' => $username,
            'username' => $username,
            'email' => $username.'@example.test',
            'password' => 'password',
            'role' => 'user',
            'access_version' => 1,
        ]);
    }

    private function signIn(User $user): self
    {
        return $this->actingAs($user)->withSession([
            'access_version_user_id' => $user->user_id,
            'access_version' => (int) $user->access_version,
            'mfa_passed_at' => now()->timestamp,
            'mfa_passed_user_id' => $user->user_id,
        ]);
    }
}
