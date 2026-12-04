<?php

namespace Tests\Feature;

use App\Jobs\SendMembershipCardGiveawayEmail;
use App\Models\ActivityLog;
use App\Models\CustomerCoupon;
use App\Models\Membership;
use App\Models\MembershipGiveaway;
use App\Models\MembershipGiveawayBatch;
use App\Models\MembershipPlan;
use App\Models\Notification;
use App\Models\User;
use App\Support\GuardSessionState;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class MembershipMultiPlanGiveawayTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'user'): User
    {
        static $sequence = 0;
        $sequence++;

        return User::query()->create([
            'username' => "multi-giveaway-{$role}-{$sequence}",
            'name' => ucfirst($role).' Multi Giveaway '.$sequence,
            'email' => "multi-giveaway-{$role}-{$sequence}@example.test",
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

    private function plan(array $attributes = []): MembershipPlan
    {
        static $sequence = 0;
        $sequence++;

        return MembershipPlan::query()->create(array_merge([
            'name' => "Multi Giveaway Plan {$sequence}",
            'description' => 'A membership plan for multi-plan giveaway tests.',
            'price' => 500,
            'discount_percent' => 15,
            'discount_type' => 'percentage',
            'discount_value' => 15,
            'players' => 1,
            'duration_days' => 30,
            'expiry_date' => null,
            'status' => 'active',
            'type' => 'card',
        ], $attributes));
    }

    private function previewUrl(User $actor): string
    {
        return route($actor->role === 'owner'
            ? 'owner.memberships.giveaway.multi.preview'
            : 'admin.memberships.giveaway.multi.preview');
    }

    private function giveUrl(User $actor): string
    {
        return route($actor->role === 'owner'
            ? 'owner.memberships.giveaway.multi'
            : 'admin.memberships.giveaway.multi');
    }

    private function preview(User $actor, array $plans, array $emails): TestResponse
    {
        return $this->signIn($actor)->postJson($this->previewUrl($actor), [
            'plan_ids' => array_map(static fn (MembershipPlan $plan): int => (int) $plan->id, $plans),
            'mode' => 'selected',
            'emails' => $emails,
        ]);
    }

    private function give(User $actor, string $token): TestResponse
    {
        return $this->signIn($actor)->postJson($this->giveUrl($actor), [
            'confirmation_token' => $token,
        ]);
    }

    public function test_admin_and_owner_pages_render_multi_plan_controls_and_endpoints_are_private(): void
    {
        Queue::fake();
        $admin = $this->user('admin');
        $owner = $this->user('owner');
        $recipient = $this->user();
        $plan = $this->plan();

        $this->signIn($admin)
            ->get(route('admin.memberships.index'))
            ->assertOk()
            ->assertSee('id="membershipGiveawayModeToggle"', false)
            ->assertSee('Giveaway Coupons')
            ->assertSee('data-multi-preview-url="'.route('admin.memberships.giveaway.multi.preview').'"', false)
            ->assertSee('data-multi-give-url="'.route('admin.memberships.giveaway.multi').'"', false);

        $this->signIn($owner)
            ->get(route('owner.memberships.index'))
            ->assertOk()
            ->assertSee('id="membershipGiveawayModeToggle"', false)
            ->assertSee('data-multi-preview-url="'.route('owner.memberships.giveaway.multi.preview').'"', false)
            ->assertSee('data-multi-give-url="'.route('owner.memberships.giveaway.multi').'"', false);

        $adminPreview = $this->preview($admin, [$plan], [$recipient->email])
            ->assertOk();
        $this->assertStringContainsString('private', $adminPreview->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $adminPreview->headers->get('Cache-Control'));
        $adminGive = $this->give($admin, $adminPreview->json('confirmation_token'))
            ->assertOk()
            ->assertJsonPath('given', 1);
        $this->assertStringContainsString('private', $adminGive->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $adminGive->headers->get('Cache-Control'));

        $ownerPlan = $this->plan();
        $ownerPreview = $this->preview($owner, [$ownerPlan], [$this->user()->email])
            ->assertOk();
        $this->assertStringContainsString('private', $ownerPreview->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $ownerPreview->headers->get('Cache-Control'));
        $ownerGive = $this->give($owner, $ownerPreview->json('confirmation_token'))
            ->assertOk()
            ->assertJsonPath('given', 1);
        $this->assertStringContainsString('private', $ownerGive->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $ownerGive->headers->get('Cache-Control'));

        foreach (['staff', 'user'] as $role) {
            $unauthorized = $this->user($role);
            foreach (['admin', 'owner'] as $lane) {
                $previewResponse = $this->signIn($unauthorized)->postJson(
                    route("{$lane}.memberships.giveaway.multi.preview"),
                    [
                        'plan_ids' => [$plan->id],
                        'mode' => 'selected',
                        'emails' => [$recipient->email],
                    ],
                );
                $giveResponse = $this->signIn($unauthorized)->postJson(
                    route("{$lane}.memberships.giveaway.multi"),
                    ['confirmation_token' => 'invalid'],
                );
                $this->assertFalse($previewResponse->isSuccessful());
                $this->assertFalse($giveResponse->isSuccessful());
            }
        }

        $guard = config('auth.multi_guard') ? 'admin' : null;
        $switchAdmin = $this->user('admin');
        $switched = $this->actingAs($switchAdmin, $guard)->withSession([
            GuardSessionState::key('access_version_user_id', $guard) => $switchAdmin->user_id,
            GuardSessionState::key('access_version', $guard) => (int) $switchAdmin->access_version,
            GuardSessionState::key('mfa_passed_at', $guard) => now()->timestamp,
            GuardSessionState::key('mfa_passed_user_id', $guard) => $switchAdmin->user_id,
            GuardSessionState::key('view_as', $guard) => 'customer',
        ])->postJson($this->previewUrl($admin), [
            'plan_ids' => [$plan->id],
            'mode' => 'selected',
            'emails' => [$recipient->email],
        ]);
        $this->assertFalse($switched->isSuccessful());

        foreach ([
            'admin.memberships.giveaway.multi.preview',
            'admin.memberships.giveaway.multi',
            'owner.memberships.giveaway.multi.preview',
            'owner.memberships.giveaway.multi',
        ] as $routeName) {
            $this->assertContains(
                'admin.mfa',
                Route::getRoutes()->getByName($routeName)->gatherMiddleware(),
            );
            $this->assertContains(
                'throttle:5,1,membership-card-giveaway-multi',
                Route::getRoutes()->getByName($routeName)->gatherMiddleware(),
            );
        }
    }

    public function test_multiple_card_and_coupon_plans_create_the_eligible_grants_and_replay_once(): void
    {
        config(['coupons.enabled' => true]);
        Queue::fake();
        $admin = $this->user('admin');
        $otherAdmin = $this->user('admin');
        $recipient = $this->user();
        $firstCard = $this->plan(['name' => 'First card']);
        $secondCard = $this->plan(['name' => 'Second card']);
        $coupon = $this->plan([
            'name' => 'Court coupon',
            'type' => 'coupon',
            'price' => 0,
            'discount_percent' => 0,
            'discount_type' => 'fixed',
            'discount_value' => 100,
            'expiry_date' => CarbonImmutable::now('Asia/Manila')->addDays(30)->toDateString(),
        ]);

        $preview = $this->preview($admin, [$firstCard, $secondCard, $coupon], [$recipient->email])
            ->assertOk()
            ->assertJsonPath('requested_grants', 3)
            ->assertJsonPath('total_grants', 2)
            ->assertJsonPath('review_items.0.status', 'grant')
            ->assertJsonPath('review_items.1.status', 'skipped')
            ->assertJsonPath('review_items.1.reason', 'already_active_card')
            ->assertJsonPath('review_items.2.status', 'grant');
        $token = $preview->json('confirmation_token');

        $this->give($otherAdmin, $token)->assertUnprocessable();
        $this->give($admin, $token.'tampered')->assertUnprocessable();

        $this->give($admin, $token)
            ->assertOk()
            ->assertJsonPath('idempotent', false)
            ->assertJsonPath('given', 2)
            ->assertJsonPath('skipped', 1)
            ->assertJsonPath('skip_reasons.already_active_card', 1);
        $this->give($admin, $token)
            ->assertOk()
            ->assertJsonPath('idempotent', true)
            ->assertJsonPath('given', 2);

        $this->assertDatabaseCount('memberships', 1);
        $this->assertDatabaseCount('customer_coupons', 1);
        $this->assertDatabaseCount('membership_giveaways', 2);
        $this->assertDatabaseCount('membership_giveaway_batches', 3);
        $this->assertDatabaseCount('notifications', 2);
        $this->assertSame(3, ActivityLog::query()->where('action', 'membership.giveaway_batch')->count());
        Queue::assertPushed(SendMembershipCardGiveawayEmail::class, 2);
        $membership = Membership::query()->sole();
        $startDate = CarbonImmutable::now('Asia/Manila')->startOfDay();
        $this->assertSame($firstCard->id, (int) $membership->membership_plan_id);
        $this->assertSame($startDate->toDateString(), $membership->start_date->toDateString());
        $this->assertSame($startDate->addDays(30)->toDateString(), $membership->expiry_date->toDateString());
        $this->assertSame($coupon->id, (int) CustomerCoupon::query()->sole()->membership_plan_id);
        $this->assertSame($admin->user_id, (int) MembershipGiveawayBatch::query()->firstOrFail()->given_by_user_id);
        $skippedCardBatch = MembershipGiveawayBatch::query()
            ->where('membership_plan_id', $secondCard->id)
            ->firstOrFail();
        $this->assertSame(0, $skippedCardBatch->given_count);
        $this->assertSame(1, $skippedCardBatch->skipped_count);
    }

    public function test_multi_plan_giveaway_caps_plan_customer_combinations_at_one_hundred(): void
    {
        $admin = $this->user('admin');
        $plans = [$this->plan(), $this->plan()];
        $emails = [];
        for ($index = 0; $index < 51; $index++) {
            $emails[] = $this->user()->email;
        }

        $this->preview($admin, $plans, $emails)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('plan_ids');
        $this->assertDatabaseCount('membership_giveaway_batches', 0);
        $this->assertDatabaseCount('memberships', 0);
    }

    public function test_expired_plans_are_refused_and_expiry_is_rechecked_after_preview(): void
    {
        $admin = $this->user('admin');
        $recipient = $this->user();
        $today = CarbonImmutable::now('Asia/Manila')->toDateString();
        $todayPlan = $this->plan(['name' => 'Expires today', 'expiry_date' => $today]);
        $preview = $this->preview($admin, [$todayPlan], [$recipient->email])->assertOk();

        $todayPlan->update([
            'expiry_date' => CarbonImmutable::parse($today, 'Asia/Manila')->subDay()->toDateString(),
        ]);
        $this->give($admin, $preview->json('confirmation_token'))->assertUnprocessable();
        $this->assertDatabaseCount('memberships', 0);
        $this->assertDatabaseCount('membership_giveaway_batches', 0);

        $expiredPlan = $this->plan([
            'expiry_date' => CarbonImmutable::parse($today, 'Asia/Manila')->subDay()->toDateString(),
        ]);
        $this->preview($admin, [$expiredPlan], [$recipient->email])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expires_at');
    }

    public function test_inactive_cards_remain_giveable_but_inactive_coupon_plans_do_not(): void
    {
        config(['coupons.enabled' => true]);
        $admin = $this->user('admin');
        $recipient = $this->user();
        $inactiveCard = $this->plan(['status' => 'inactive']);
        $preview = $this->preview($admin, [$inactiveCard], [$recipient->email])->assertOk();
        $this->give($admin, $preview->json('confirmation_token'))
            ->assertOk()
            ->assertJsonPath('given', 1);

        $inactiveCoupon = $this->plan([
            'type' => 'coupon',
            'status' => 'inactive',
            'price' => 0,
            'discount_percent' => 0,
            'discount_type' => 'fixed',
            'discount_value' => 100,
        ]);
        $this->preview($admin, [$inactiveCoupon], [$this->user()->email])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('membership_plan');
        $this->assertDatabaseCount('memberships', 1);
        $this->assertDatabaseCount('customer_coupons', 0);
    }

    public function test_multi_plan_giveaway_transaction_rolls_back_all_rows_on_a_late_insert_failure(): void
    {
        $admin = $this->user('admin');
        $recipient = $this->user();
        $plans = [$this->plan(), $this->plan()];
        $preview = $this->preview($admin, $plans, [$recipient->email])->assertOk();
        DB::statement(
            "CREATE TRIGGER reject_test_giveaway BEFORE INSERT ON membership_giveaways "
            ."BEGIN SELECT RAISE(ABORT, 'intentional giveaway test failure'); END"
        );
        $this->withoutExceptionHandling();

        try {
            $this->give($admin, $preview->json('confirmation_token'));
            $this->fail('The SQLite trigger should abort the multi-plan giveaway.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('intentional giveaway test failure', $exception->getMessage());
        }

        $this->assertDatabaseCount('memberships', 0);
        $this->assertDatabaseCount('membership_giveaways', 0);
        $this->assertDatabaseCount('membership_giveaway_batches', 0);
        $this->assertDatabaseCount('activity_logs', 0);
        $this->assertDatabaseCount('notifications', 0);
    }
}
