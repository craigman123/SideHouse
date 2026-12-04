<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\CardPurchase;
use App\Models\CustomerCoupon;
use App\Models\Membership;
use App\Models\MembershipGiveaway;
use App\Models\MembershipGiveawayBatch;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Support\GuardSessionState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Str;
use Tests\TestCase;

class MembershipPlanDeletionTest extends TestCase
{
    use RefreshDatabase;

    private static int $sequence = 0;

    private function user(string $role): User
    {
        $sequence = ++self::$sequence;

        return User::query()->create([
            'username' => "plan-delete-{$role}-{$sequence}",
            'name' => ucfirst($role).' Plan Delete '.$sequence,
            'email' => "plan-delete-{$role}-{$sequence}@example.test",
            'password' => 'password',
            'role' => $role,
            'access_version' => 1,
        ]);
    }

    private function signIn(User $user, array $extraSession = []): self
    {
        $guard = config('auth.multi_guard')
            ? ($user->role === 'user' ? 'customer' : $user->role)
            : null;

        return $this->actingAs($user, $guard)->withSession(array_merge([
            GuardSessionState::key('access_version_user_id', $guard) => $user->user_id,
            GuardSessionState::key('access_version', $guard) => (int) $user->access_version,
            GuardSessionState::key('mfa_passed_at', $guard) => now()->timestamp,
            GuardSessionState::key('mfa_passed_user_id', $guard) => $user->user_id,
        ], $extraSession));
    }

    private function plan(string $name, string $type = 'card'): MembershipPlan
    {
        return MembershipPlan::query()->create([
            'name' => $name,
            'description' => 'Plan deletion test fixture.',
            'price' => $type === 'coupon' ? 0 : 500,
            'type' => $type,
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'discount_percent' => 10,
            'players' => 1,
            'duration_days' => 30,
            'status' => 'active',
        ]);
    }

    private function adminDeleteRoute(MembershipPlan $plan): string
    {
        return route('admin.memberships.destroy', ['membershipPlan' => $plan->id]);
    }

    private function addHistory(string $history, MembershipPlan $plan, User $admin, User $customer): void
    {
        if ($history === 'member') {
            Membership::query()->create([
                'user_id' => $customer->user_id,
                'membership_plan_id' => $plan->id,
                'start_date' => now()->toDateString(),
                'expiry_date' => now()->addMonth()->toDateString(),
                'status' => 'active',
            ]);

            return;
        }

        if ($history === 'purchase') {
            CardPurchase::query()->create([
                'user_id' => $customer->user_id,
                'membership_plan_id' => $plan->id,
                'plan_name' => $plan->name,
                'plan_price' => 500,
                'discount_type' => 'percentage',
                'discount_value' => 10,
                'duration_days' => 30,
                'credits_applied' => 0,
                'amount_due' => 500,
                'status' => 'cancelled',
            ]);

            return;
        }

        if ($history === 'batch' || $history === 'giveaway') {
            $batch = MembershipGiveawayBatch::query()->create([
                'idempotency_key' => (string) Str::uuid(),
                'given_by_user_id' => $admin->user_id,
                'membership_plan_id' => $plan->id,
                'recipient_mode' => 'selected',
                'requested_count' => 1,
                'given_count' => $history === 'giveaway' ? 1 : 0,
                'skipped_count' => 0,
            ]);

            if ($history === 'giveaway') {
                MembershipGiveaway::query()->create([
                    'batch_id' => $batch->id,
                    'recipient_user_id' => $customer->user_id,
                    'membership_plan_id' => $plan->id,
                    'status' => 'active',
                ]);
            }

            return;
        }

        if ($history === 'coupon') {
            CustomerCoupon::query()->create([
                'user_id' => $customer->user_id,
                'membership_plan_id' => $plan->id,
                'discount_type' => 'fixed',
                'discount_value' => 100,
                'expires_at' => now('Asia/Manila')->toDateString(),
                'status' => CustomerCoupon::STATUS_AVAILABLE,
            ]);
        }
    }

    private function assertPlanHistoryResponse(TestResponse $response): void
    {
        $response
            ->assertUnprocessable()
            ->assertJsonPath(
                'message',
                "This plan has history and can't be deleted. Deactivate it instead."
            );
    }

    public function test_admin_and_owner_can_delete_plans_without_history_and_deletion_is_logged(): void
    {
        foreach (['admin', 'owner'] as $role) {
            $actor = $this->user($role);
            $plan = $this->plan("Empty {$role} plan");
            $route = $role === 'owner'
                ? route('owner.memberships.destroy', ['membershipPlan' => $plan->id])
                : $this->adminDeleteRoute($plan);

            $this->signIn($actor)
                ->deleteJson($route)
                ->assertOk()
                ->assertJsonPath('message', 'Membership plan deleted.')
                ->assertSessionHas('success', 'Membership plan deleted.');

            $this->assertDatabaseMissing('membership_plans', ['id' => $plan->id]);
            $log = ActivityLog::query()
                ->where('action', 'membership_plan.deleted')
                ->where('subject_id', (string) $plan->id)
                ->firstOrFail();
            $this->assertSame($actor->user_id, $log->user_id);
            $this->assertSame($plan->name, $log->properties['plan_name']);
            $this->assertSame($plan->type, $log->properties['plan_type']);
            $this->assertSame($plan->id, $log->properties['membership_plan_id']);
        }
    }

    public function test_admin_and_owner_pages_render_delete_controls_and_both_confirmation_dialogs(): void
    {
        config(['coupons.enabled' => true]);

        foreach (['admin', 'owner'] as $role) {
            $actor = $this->user($role);
            $card = $this->plan("{$role} card");
            $coupon = $this->plan("{$role} coupon", 'coupon');
            $indexRoute = $role === 'owner'
                ? 'owner.memberships.index'
                : 'admin.memberships.index';
            $deleteRoute = $role === 'owner'
                ? 'owner.memberships.destroy'
                : 'admin.memberships.destroy';

            $response = $this->signIn($actor)
                ->get(route($indexRoute))
                ->assertOk()
                ->assertSee(
                    'data-delete-url="'.route($deleteRoute, ['membershipPlan' => $card->id]).'"',
                    false,
                )
                ->assertSee(
                    'data-delete-url="'.route($deleteRoute, ['membershipPlan' => $coupon->id]).'"',
                    false,
                )
                ->assertSeeInOrder([
                    'id="membershipDetailsEdit">Edit',
                    'id="membershipDetailsDelete">Delete',
                ], false)
                ->assertSee('id="membershipDeactivateConfirmModal"', false)
                ->assertSee('id="membershipDeleteConfirmModal"', false)
                ->assertSee('role="alertdialog"', false)
                ->assertSee('Deactivate plan?')
                ->assertSee('Delete plan permanently?')
                ->assertSee('Existing member records will be kept.')
                ->assertSee('This cannot be undone.');
        }
    }

    public function test_plan_with_any_member_purchase_giveaway_or_coupon_history_is_preserved(): void
    {
        $admin = $this->user('admin');
        $customer = $this->user('user');

        foreach (['member', 'purchase', 'batch', 'giveaway', 'coupon'] as $history) {
            $plan = $this->plan("Plan with {$history} history", $history === 'coupon' ? 'coupon' : 'card');
            $this->addHistory($history, $plan, $admin, $customer);

            $this->assertPlanHistoryResponse(
                $this->signIn($admin)->deleteJson($this->adminDeleteRoute($plan))
            );
            $this->assertDatabaseHas('membership_plans', ['id' => $plan->id]);
            $this->assertSame(0, ActivityLog::query()
                ->where('action', 'membership_plan.deleted')
                ->where('subject_id', (string) $plan->id)
                ->count());
        }
    }

    public function test_staff_customers_and_admins_using_switch_access_cannot_delete_plans(): void
    {
        $plan = $this->plan('Protected plan');

        foreach (['staff', 'user'] as $role) {
            $this->signIn($this->user($role))
                ->deleteJson($this->adminDeleteRoute($plan))
                ->assertStatus(config('auth.multi_guard') ? 401 : 403);
        }

        $admin = $this->user('admin');
        $viewAsKey = GuardSessionState::key(
            'view_as',
            config('auth.multi_guard') ? 'admin' : null,
        );
        $this->signIn($admin, [$viewAsKey => 'admin'])
            ->deleteJson($this->adminDeleteRoute($plan))
            ->assertForbidden();

        $this->assertDatabaseHas('membership_plans', ['id' => $plan->id]);
    }
}
