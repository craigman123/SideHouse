<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\PaymentReference;
use App\Models\Receipt;
use App\Models\User;
use App\Support\GuardSessionState;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class ReceiptVerificationTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Mail::fake();
        Queue::fake();
    }

    public function test_admin_owner_and_staff_can_check_receipts_by_number_or_scanned_token(): void
    {
        $fixture = $this->receiptFixture();

        foreach (['admin', 'owner', 'staff'] as $role) {
            $user = $this->user($role);
            foreach ([$fixture['receipt']->receipt_number, $fixture['receipt']->receipt_token] as $code) {
                Auth::forgetGuards();
                $response = $this->signIn($user)->postJson($this->verifyPath($role), ['code' => " {$code} "]);

                $response->assertOk()
                    ->assertJsonPath('state', 'valid')
                    ->assertJsonPath('receipt_number', $fixture['receipt']->receipt_number)
                    ->assertJsonPath('amount_paid', '250.00')
                    ->assertJsonPath('credits_applied', '50.00')
                    ->assertJsonPath('given_credits', '40.00')
                    ->assertJsonPath('reserved_credits', '10.00')
                    ->assertJsonPath('payment_method', 'QR Ph')
                    ->assertJsonPath('customer_name', 'Jordan Example')
                    ->assertJsonPath('bookings.0.type', 'court_booking')
                    ->assertJsonPath('customer_email', 'j***@gmail.com')
                    ->assertJsonPath('customer_phone', '***-***-4567');
                $this->assertStringNotContainsString($fixture['receipt']->receipt_token, $response->getContent());
                $this->assertStringNotContainsString($fixture['payment']->payment_intent_id, $response->getContent());
                $this->assertStringNotContainsString('jordan@gmail.com', $response->getContent());
                $this->assertStringNotContainsString('09171234567', $response->getContent());
            }
        }
    }

    public function test_receipt_response_identifies_open_play_joins_and_renders_the_event_title(): void
    {
        $fixture = $this->receiptFixture(openPlay: true);

        $response = $this->signIn($this->user('admin'))
            ->postJson($this->verifyPath('admin'), ['code' => $fixture['receipt']->receipt_number]);

        $response->assertOk()
            ->assertJsonPath('state', 'valid')
            ->assertJsonPath('bookings.0.type', 'open_play_join')
            ->assertJsonPath('bookings.0.type_label', 'Open play join')
            ->assertJsonPath('bookings.0.schedules.0.open_play_title', 'Thursday Open Play');
    }

    public function test_unknown_cancelled_expired_and_unpaid_receipts_return_the_expected_states(): void
    {
        $admin = $this->user('admin');
        $this->signIn($admin)
            ->postJson($this->verifyPath('admin'), ['code' => 'SH-UNKNOWN'])
            ->assertOk()
            ->assertJsonPath('state', 'not_found')
            ->assertJsonPath('label', 'Not found');

        foreach ([
            ['status' => 'cancelled', 'confirmed' => true, 'expired' => false],
            ['status' => 'pending', 'confirmed' => false, 'expired' => true],
            ['status' => 'pending', 'confirmed' => false, 'expired' => false],
        ] as $case) {
            $fixture = $this->receiptFixture(
                bookingStatus: $case['status'],
                confirmed: $case['confirmed'],
                expired: $case['expired'],
            );
            Auth::forgetGuards();
            $this->signIn($admin)
                ->postJson($this->verifyPath('admin'), ['code' => $fixture['receipt']->receipt_number])
                ->assertOk()
                ->assertJsonPath('state', 'not_valid')
                ->assertJsonPath('label', 'Not valid');
        }
    }

    public function test_valid_receipt_for_a_past_booking_is_flagged_as_already_past(): void
    {
        $fixture = $this->receiptFixture(date: '2026-12-01');

        $this->signIn($this->user('admin'))
            ->postJson($this->verifyPath('admin'), ['code' => $fixture['receipt']->receipt_number])
            ->assertOk()
            ->assertJsonPath('state', 'already_past')
            ->assertJsonPath('bookings.0.schedules.0.is_past', true);
    }

    public function test_customers_guests_and_admin_view_as_are_rejected(): void
    {
        $customer = $this->user('user');
        Auth::forgetGuards();
        $customerResponse = $this->signIn($customer)
            ->postJson($this->verifyPath('admin'), ['code' => 'SH-UNKNOWN']);
        $this->assertContains($customerResponse->status(), [401, 403]);

        Auth::forgetGuards();
        $guestResponse = $this->postJson($this->verifyPath('admin'), ['code' => 'SH-UNKNOWN']);
        $this->assertContains($guestResponse->status(), [401, 403]);

        $admin = $this->user('admin');
        Auth::forgetGuards();
        $this->signIn($admin, 'owner')
            ->postJson($this->verifyPath('owner'), ['code' => 'SH-UNKNOWN'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Receipt checks are unavailable while Switch access is active. Switch back to your admin view.');

        Auth::forgetGuards();
        $this->signIn($admin, 'admin')
            ->postJson($this->verifyPath('admin'), ['code' => 'SH-UNKNOWN'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Receipt checks are unavailable while Switch access is active. Switch back to your admin view.');
    }

    public function test_customer_cannot_verify_and_only_privileged_booking_pages_render_the_button(): void
    {
        foreach (['list', 'board', 'month', 'week'] as $view) {
            Auth::forgetGuards();
            $this->signIn($this->user('admin'))
                ->get(route('bookings.index', ['view' => $view]))
                ->assertOk()
                ->assertSee('Check receipt');
        }

        foreach (['admin', 'owner', 'staff'] as $role) {
            Auth::forgetGuards();
            $path = match ($role) {
                'admin' => route('bookings.index'),
                'owner' => route('owner.bookings'),
                default => route('staff.bookings'),
            };
            $this->signIn($this->user($role))
                ->get($path)
                ->assertOk()
                ->assertSee('Check receipt');
        }

        Auth::forgetGuards();
        $this->signIn($this->user('user'))
            ->get(route('user.bookings.index'))
            ->assertOk()
            ->assertDontSee('Check receipt');
    }

    public function test_open_play_only_staff_cannot_check_booking_receipts(): void
    {
        $staff = $this->user('staff');
        $staff->forceFill(['permissions' => ['calendar_events.open_play']])->save();

        $this->signIn($staff)
            ->postJson($this->verifyPath('staff'), ['code' => 'SH-UNKNOWN'])
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to view booking receipts.');
    }

    public function test_verification_does_not_write_to_booking_payment_or_receipt_tables(): void
    {
        $fixture = $this->receiptFixture();
        $admin = $this->user('admin');
        $writes = [];
        DB::listen(static function (QueryExecuted $query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        $response = $this->signIn($admin)
            ->postJson($this->verifyPath('admin'), ['code' => $fixture['receipt']->receipt_number]);

        $response->assertOk();
        $this->assertSame([], $writes);
    }

    public function test_repeated_not_found_results_are_throttled(): void
    {
        $admin = $this->user('admin');
        RateLimiter::clear('receipt-check:not-found:'.$admin->user_id);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            Auth::forgetGuards();
            $this->signIn($admin)
                ->postJson($this->verifyPath('admin'), ['code' => 'SH-UNKNOWN-'.$attempt])
                ->assertOk()
                ->assertJsonPath('state', 'not_found');
        }

        Auth::forgetGuards();
        $this->signIn($admin)
            ->postJson($this->verifyPath('admin'), ['code' => 'SH-UNKNOWN-6'])
            ->assertTooManyRequests();
    }

    public function test_standard_per_user_rate_limit_is_enforced(): void
    {
        $fixture = $this->receiptFixture();
        $admin = $this->user('admin');
        $lastResponse = null;

        for ($attempt = 1; $attempt <= 31; $attempt++) {
            Auth::forgetGuards();
            $lastResponse = $this->signIn($admin)
                ->postJson($this->verifyPath('admin'), ['code' => $fixture['receipt']->receipt_number]);
        }

        $this->assertSame(429, $lastResponse->status());
    }

    private function receiptFixture(
        string $bookingStatus = 'paid',
        bool $confirmed = true,
        bool $expired = false,
        string $date = '2026-12-10',
        bool $openPlay = false,
    ): array {
        $this->sequence++;
        $court = Court::query()->create([
            'name' => 'Receipt Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 500,
            'status' => 'active',
        ]);
        if ($openPlay) {
            $creator = $this->user('admin');
            CourtBlock::query()->create([
                'court_id' => $court->id,
                'created_by' => $creator->user_id,
                'type' => 'open_play',
                'title' => 'Thursday Open Play',
                'block_date' => $date,
                'start_time' => '18:00:00',
                'end_time' => '20:00:00',
                'max_players' => 8,
                'price_per_player' => 200,
            ]);
        }

        $paymentIntentId = 'provider-test-'.$this->sequence;
        $payment = PaymentReference::withoutEvents(static fn (): PaymentReference => PaymentReference::query()->create([
            'payment_method' => 'qrph',
            'amount' => 250,
            'given_used' => 40,
            'reserved_used' => 10,
            'cash_due' => 250,
            'cash_paid' => 250,
            'payment_intent_id' => $paymentIntentId,
            'confirmed_at' => $confirmed ? now() : null,
            'qr_code_expires_at' => $expired ? now()->subMinute() : now()->addHour(),
        ]));
        $booking = Booking::query()->create([
            'customer_name' => 'Jordan Example',
            'email' => 'jordan@gmail.com',
            'contact_number' => '09171234567',
            'court_id' => $court->id,
            'payment_reference_id' => $payment->id,
            'date' => $date,
            'start_time' => '18:00:00',
            'end_time' => '20:00:00',
            'amount' => 300,
            'payment_method' => 'qrph',
            'status' => $bookingStatus,
            'expires_at' => $expired ? now()->subMinute() : now()->addHour(),
        ]);
        $receipt = Receipt::query()->create([
            'payment_reference_id' => $payment->id,
            'receipt_number' => 'SH-TEST-'.str_pad((string) $this->sequence, 4, '0', STR_PAD_LEFT),
            'receipt_token' => str_repeat(chr(96 + $this->sequence), 64),
        ]);

        return compact('court', 'payment', 'booking', 'receipt');
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role]);
    }

    private function signIn(User $user, ?string $viewAs = null): self
    {
        $guard = config('auth.multi_guard')
            ? ($user->role === 'user' ? 'customer' : $user->role)
            : 'web';
        $this->actingAs($user, $guard);

        $session = [
            GuardSessionState::key('mfa_passed_at', $guard) => now()->timestamp,
            GuardSessionState::key('mfa_passed_user_id', $guard) => $user->user_id,
            GuardSessionState::key('access_version_user_id', $guard) => $user->user_id,
            GuardSessionState::key('access_version', $guard) => (int) $user->fresh()->access_version,
        ];
        if ($viewAs !== null) {
            $session[GuardSessionState::key('view_as', config('auth.multi_guard') ? 'admin' : null)] = $viewAs;
        }

        return $this->withSession($session);
    }

    private function verifyPath(string $role): string
    {
        if (! config('auth.multi_guard')) {
            return route('admin.receipts.verify');
        }

        return route($role.'.receipts.verify');
    }
}
