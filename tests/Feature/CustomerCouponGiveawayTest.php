<?php

namespace Tests\Feature;

use App\Jobs\SendMembershipCardGiveawayEmail;
use App\Mail\MembershipCardGiveawayMail;
use App\Models\ActivityLog;
use App\Models\CustomerCoupon;
use App\Models\MembershipGiveaway;
use App\Models\MembershipGiveawayBatch;
use App\Models\MembershipPlan;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CustomerCouponGiveawayTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'user'): User
    {
        static $sequence = 0;
        $sequence++;

        return User::create([
            'username' => "coupon-giveaway-{$role}-{$sequence}",
            'name' => ucfirst($role).' Coupon Recipient '.$sequence,
            'email' => "coupon-giveaway-{$role}-{$sequence}@example.test",
            'phone_number' => '09123456789',
            'password' => 'password',
            'role' => $role,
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

    private function couponPlan(array $attributes = []): MembershipPlan
    {
        static $sequence = 0;
        $sequence++;

        return MembershipPlan::query()->create(array_merge([
            'name' => "Court Coupon {$sequence}",
            'description' => 'A one-time court discount.',
            'price' => 0,
            'discount_percent' => 0,
            'discount_type' => 'fixed',
            'discount_value' => 100,
            'players' => 1,
            'duration_days' => 30,
            'expiry_date' => now('Asia/Manila')->addDays(30)->toDateString(),
            'status' => 'active',
            'type' => 'coupon',
        ], $attributes));
    }

    private function giveawayUrls(User $actor, MembershipPlan $plan): array
    {
        $lane = $actor->role === 'owner' ? 'owner' : 'admin';

        return [
            route("{$lane}.memberships.giveaway.preview", ['membershipPlan' => $plan->id]),
            route("{$lane}.memberships.giveaway", ['membershipPlan' => $plan->id]),
        ];
    }

    private function preview(
        User $actor,
        MembershipPlan $plan,
        string $email,
        ?string $expiresAt = null,
    ): TestResponse
    {
        [$previewUrl] = $this->giveawayUrls($actor, $plan);

        return $this->signIn($actor)->postJson($previewUrl, [
            'mode' => 'selected',
            'emails' => [$email],
            'expires_at' => $expiresAt,
        ]);
    }

    private function give(User $actor, MembershipPlan $plan, string $token): TestResponse
    {
        [, $giveUrl] = $this->giveawayUrls($actor, $plan);

        return $this->signIn($actor)->postJson($giveUrl, [
            'confirmation_token' => $token,
        ]);
    }

    public function test_enabled_coupon_plans_are_given_only_and_use_the_existing_giveaway_system(): void
    {
        config(['coupons.enabled' => true]);
        Queue::fake();
        $admin = $this->user('admin');
        $recipient = $this->user();
        $plan = $this->couponPlan();

        $this->signIn($admin)
            ->get(route('admin.memberships.index'))
            ->assertOk()
            ->assertSee('Give '.$plan->name.' coupon');

        $preview = $this->preview($admin, $plan, $recipient->email)
            ->assertOk()
            ->assertJsonPath('plan_type', 'coupon');

        $this->give($admin, $plan, $preview->json('confirmation_token'))
            ->assertOk()
            ->assertJsonPath('given', 1);

        $coupon = CustomerCoupon::query()->firstOrFail();
        $giveaway = MembershipGiveaway::query()->firstOrFail();
        $batch = MembershipGiveawayBatch::query()->firstOrFail();

        $this->assertSame($recipient->user_id, $coupon->user_id);
        $this->assertSame($plan->id, $coupon->membership_plan_id);
        $this->assertSame($giveaway->id, $coupon->membership_giveaway_id);
        $this->assertSame('100.00', $coupon->discount_value);
        $this->assertSame(now('Asia/Manila')->addDays(30)->toDateString(), $coupon->expires_at->toDateString());
        $this->assertSame(CustomerCoupon::STATUS_AVAILABLE, $coupon->status);
        $this->assertNull($giveaway->membership_id);
        $this->assertSame(1, $batch->given_count);
        $this->assertDatabaseCount('memberships', 0);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame(1, Notification::query()->where('type', Notification::TYPE_MEMBERSHIP_GIVEAWAY)->count());
        Queue::assertPushed(SendMembershipCardGiveawayEmail::class, function (SendMembershipCardGiveawayEmail $job): bool {
            return $job->planType === 'coupon';
        });

        $log = ActivityLog::query()
            ->where('action', 'membership.giveaway')
            ->firstOrFail();
        $this->assertSame($admin->user_id, $log->user_id);
        $this->assertSame($recipient->user_id, (int) $log->subject_id);
        $this->assertSame($coupon->id, $log->properties['customer_coupon_id']);
        $this->assertStringNotContainsString($recipient->email, $log->description);
        $this->assertStringNotContainsString($recipient->email, json_encode($log->properties));
    }

    public function test_available_coupon_duplicate_is_skipped_and_plan_expiry_is_checked_server_side(): void
    {
        config(['coupons.enabled' => true]);
        $admin = $this->user('admin');
        $recipient = $this->user();
        $plan = $this->couponPlan();

        $firstPreview = $this->preview($admin, $plan, $recipient->email)->assertOk();
        $this->give($admin, $plan, $firstPreview->json('confirmation_token'))
            ->assertOk()
            ->assertJsonPath('given', 1);

        $secondPreview = $this->preview($admin, $plan, $recipient->email)->assertOk();
        $this->give($admin, $plan, $secondPreview->json('confirmation_token'))
            ->assertOk()
            ->assertJsonPath('given', 0)
            ->assertJsonPath('skip_reasons.held_coupon', 1);
        $this->assertDatabaseCount('customer_coupons', 1);

        $expired = $this->couponPlan(['expiry_date' => now('Asia/Manila')->subDay()->toDateString()]);
        $this->preview($admin, $expired, $recipient->email)->assertUnprocessable();
    }

    public function test_no_expiry_coupon_giveaway_binds_null_and_replay_does_not_duplicate(): void
    {
        config(['coupons.enabled' => true]);
        Queue::fake();
        $admin = $this->user('admin');
        $recipient = $this->user();
        $plan = $this->couponPlan(['expiry_date' => null]);

        $this->signIn($admin)
            ->get(route('admin.memberships.index'))
            ->assertOk()
            ->assertSee('Give '.$plan->name.' coupon')
            ->assertSee('No expiry');

        $preview = $this->preview($admin, $plan, $recipient->email)
            ->assertOk()
            ->assertJsonPath('expires_at', null);
        $token = $preview->json('confirmation_token');
        $payload = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('expires_at', $payload);
        $this->assertNull($payload['expires_at']);
        $this->assertNull($payload['term_expiry']);

        $this->give($admin, $plan, $token)
            ->assertOk()
            ->assertJsonPath('given', 1);
        $this->give($admin, $plan, $token)
            ->assertOk()
            ->assertJsonPath('given', 1);

        $coupon = CustomerCoupon::query()->sole();
        $giveaway = MembershipGiveaway::query()->sole();
        $this->assertNull($coupon->expires_at);
        $this->assertNull($giveaway->expires_at);
        $this->assertSame(CustomerCoupon::STATUS_AVAILABLE, $coupon->status);
        $this->assertStringContainsString('with no expiry', Notification::query()->sole()->body);
        Queue::assertPushed(SendMembershipCardGiveawayEmail::class, function (SendMembershipCardGiveawayEmail $job): bool {
            return $job->planType === 'coupon' && $job->expiresAt === null;
        });
        $this->assertStringContainsString(
            'Your coupon has no expiry.',
            (new MembershipCardGiveawayMail($recipient->name, $plan->name, null, 'coupon'))->render(),
        );

        $duplicatePreview = $this->preview($admin, $plan, $recipient->email)->assertOk();
        $this->give($admin, $plan, $duplicatePreview->json('confirmation_token'))
            ->assertOk()
            ->assertJsonPath('given', 0)
            ->assertJsonPath('skip_reasons.held_coupon', 1);
        $this->assertDatabaseCount('customer_coupons', 1);
    }

    public function test_no_expiry_giveaway_fails_clearly_if_database_migration_is_missing(): void
    {
        config(['coupons.enabled' => true]);
        Schema::table('customer_coupons', function (Blueprint $table): void {
            $table->date('expires_at')->nullable(false)->change();
        });

        $admin = $this->user('admin');
        $recipient = $this->user();
        $plan = $this->couponPlan(['expiry_date' => null]);

        $this->preview($admin, $plan, $recipient->email)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expires_at')
            ->assertJsonPath(
                'errors.expires_at.0',
                'No-expiry coupons require the customer coupon expiry migration. Apply database migrations and try again.',
            );
        $this->assertDatabaseCount('customer_coupons', 0);
    }

    public function test_giver_expiry_after_plan_expiry_is_rejected(): void
    {
        config(['coupons.enabled' => true]);
        $admin = $this->user('admin');
        $recipient = $this->user();
        $planExpiry = now('Asia/Manila')->addDays(10)->toDateString();
        $plan = $this->couponPlan(['expiry_date' => $planExpiry]);

        $this->preview(
            $admin,
            $plan,
            $recipient->email,
            now('Asia/Manila')->addDays(11)->toDateString(),
        )->assertUnprocessable()
            ->assertJsonValidationErrors('expires_at');
    }

    public function test_coupon_feature_flag_hides_and_refuses_coupon_giveaways(): void
    {
        config(['coupons.enabled' => false]);
        $admin = $this->user('admin');
        $recipient = $this->user();
        $plan = $this->couponPlan();

        $this->signIn($admin)
            ->get(route('admin.memberships.index'))
            ->assertOk()
            ->assertDontSee($plan->name);

        $this->preview($admin, $plan, $recipient->email)->assertNotFound();
        $this->assertDatabaseCount('customer_coupons', 0);
    }

    public function test_crafted_card_purchase_request_cannot_buy_a_coupon_plan(): void
    {
        config(['coupons.enabled' => true]);
        $customer = $this->user();
        $plan = $this->couponPlan();

        $this->signIn($customer)
            ->postJson(route('user.membership.card-purchases.store'), [
                'membership_plan_id' => $plan->id,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Coupon plans can only be given and cannot be purchased.');

        $this->assertDatabaseCount('customer_coupons', 0);
        $this->assertDatabaseCount('card_purchases', 0);
    }
}
