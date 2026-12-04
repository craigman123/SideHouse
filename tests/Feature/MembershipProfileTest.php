<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\CardPurchase;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\ActivityLog;
use App\Models\CreditWallet;
use App\Models\CustomerCoupon;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\MembershipProfile;
use App\Models\User;
use App\Support\GuardSessionState;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MembershipProfileTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role = 'user'): User
    {
        static $sequence = 0;
        $sequence++;

        return User::create([
            'username' => "membership-profile-{$role}-{$sequence}",
            'name' => ucfirst($role).' Member',
            'email' => "membership-profile-{$role}-{$sequence}@example.test",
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

    private function validProfile(): array
    {
        return [
            'playing_days' => [1, 6],
            'name' => 'Sample Player',
            'phone_number' => '09123456789',
            'email' => 'sample-player@example.test',
        ];
    }

    private function makeCourt(string $name): Court
    {
        return Court::create([
            'name' => $name,
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 500,
            'status' => 'active',
        ]);
    }

    private function makeOpenPlay(
        User $creator,
        ?int $courtId,
        string $date,
        string $start,
        int $maxPlayers,
        float $price,
        string $title,
    ): CourtBlock {
        return CourtBlock::create([
            'court_id' => $courtId,
            'type' => 'open_play',
            'title' => $title,
            'block_date' => $date,
            'start_time' => $start,
            'end_time' => Carbon::parse($start)->addHour()->format('H:i:s'),
            'created_by' => $creator->user_id,
            'max_players' => $maxPlayers,
            'price_per_player' => $price,
        ]);
    }

    private function addBooking(User $user, Court $court, string $date, string $start): void
    {
        Booking::create([
            'user_id' => $user->user_id,
            'customer_name' => $user->name,
            'email' => $user->email,
            'court_id' => $court->id,
            'date' => $date,
            'start_time' => $start,
            'end_time' => Carbon::parse($start)->addHour()->format('H:i:s'),
            'status' => 'paid',
            'source' => 'online',
        ]);
    }

    private function createProfile(User $user): MembershipProfile
    {
        $profile = MembershipProfile::create([
            'user_id' => $user->user_id,
            'skill_level' => 'beginner',
            'contact_name' => $user->name,
            'contact_email' => $user->email,
            'contact_phone' => $user->phone_number,
            'joined_at' => now(),
        ]);
        $profile->days()->create(['weekday' => 1]);

        return $profile;
    }

    private function createPlan(array $attributes = []): MembershipPlan
    {
        return MembershipPlan::create(array_merge([
            'name' => 'Member Card',
            'description' => 'Plan description',
            'price' => 500,
            'type' => 'card',
            'discount_type' => 'percentage',
            'discount_value' => 15,
            'discount_percent' => 15,
            'players' => 1,
            'expiry_date' => null,
            'status' => 'active',
        ], $attributes));
    }

    public function test_membership_nav_links_and_nonmember_empty_state(): void
    {
        $user = $this->makeUser();

        $this->signIn($user)
            ->get(route('user.membership'))
            ->assertOk()
            ->assertSee('Be a member')
            ->assertSee('Not a member yet')
            ->assertDontSee('Buy perks')
            ->assertDontSee('data-membership-perks-open', false)
            ->assertDontSee('No open plays right now.');
        $this->assertMatchesRegularExpression(
            '/<a href="'.preg_quote(route('user.membership'), '/').'" class="active"\s+aria-current="page"\s+aria-label="Memberships" title="Memberships"/',
            $this->get(route('user.membership'))->getContent(),
        );

        $this->get(route('user.feedback.index'))
            ->assertOk()
            ->assertSee('Feedback and Suggestions')
            ->assertDontSee('href="'.route('user.membership').'" class="active"', false);
        $this->assertMatchesRegularExpression(
            '/<a href="'.preg_quote(route('user.feedback.index'), '/').'" class="active"\s+aria-current="page"\s+aria-label="Feedback and Suggestions" title="Feedback and Suggestions"/',
            $this->get(route('user.feedback.index'))->getContent(),
        );
    }

    public function test_held_coupons_are_available_to_customers_without_a_membership_profile(): void
    {
        config(['coupons.enabled' => true]);
        $user = $this->makeUser();
        $availablePlan = $this->createPlan([
            'name' => 'Profileless Available Coupon',
            'type' => 'coupon',
            'price' => 0,
            'discount_type' => 'percentage',
            'discount_value' => 15,
        ]);
        $reservedPlan = $this->createPlan([
            'name' => 'Profileless Reserved Coupon',
            'type' => 'coupon',
            'price' => 0,
            'discount_type' => 'fixed',
            'discount_value' => 100,
        ]);
        $usedPlan = $this->createPlan([
            'name' => 'Profileless Used Coupon',
            'type' => 'coupon',
            'price' => 0,
        ]);
        $permanentPlan = $this->createPlan([
            'name' => 'Profileless Permanent Coupon',
            'type' => 'coupon',
            'price' => 0,
        ]);

        foreach ([
            [$availablePlan, CustomerCoupon::STATUS_AVAILABLE, now('Asia/Manila')->addDays(10)->toDateString()],
            [$reservedPlan, CustomerCoupon::STATUS_RESERVED, now('Asia/Manila')->addDays(10)->toDateString()],
            [$usedPlan, CustomerCoupon::STATUS_REDEEMED, now('Asia/Manila')->addDays(10)->toDateString()],
            [$permanentPlan, CustomerCoupon::STATUS_AVAILABLE, null],
        ] as [$plan, $status, $expiresAt]) {
            CustomerCoupon::query()->create([
                'user_id' => $user->user_id,
                'membership_plan_id' => $plan->id,
                'discount_type' => $plan->discount_type,
                'discount_value' => $plan->discount_value,
                'expires_at' => $expiresAt,
                'status' => $status,
            ]);
        }

        $this->signIn($user)
            ->get(route('user.membership'))
            ->assertOk()
            ->assertSee('Held coupons')
            ->assertSee('Profileless Available Coupon')
            ->assertSee('15% off')
            ->assertSee('Profileless Reserved Coupon')
            ->assertSee('₱100.00 off')
            ->assertSee('Profileless Used Coupon')
            ->assertSee('Profileless Permanent Coupon')
            ->assertSee('Available')
            ->assertSee('Reserved')
            ->assertSee('Used')
            ->assertSee('No expiry')
            ->assertSee('Not a member yet')
            ->assertDontSee('Buy perks');
    }

    public function test_held_coupon_section_is_hidden_when_coupon_feature_is_disabled(): void
    {
        config(['coupons.enabled' => false]);
        $user = $this->makeUser();

        $this->signIn($user)
            ->get(route('user.membership'))
            ->assertOk()
            ->assertDontSee('Held coupons')
            ->assertDontSee('Apply coupon');
    }

    public function test_guest_is_redirected_and_users_see_member_state_after_signing_up(): void
    {
        $this->get(route('user.membership'))->assertRedirect(route('login'));

        $user = $this->makeUser();
        $this->signIn($user)->get(route('user.membership'))
            ->assertOk()
            ->assertSee('Be a member')
            ->assertSee('data-membership-open', false)
            ->assertDontSee('name="skill_level"', false);

        $this->postJson(route('user.membership.store'), array_merge(
            $this->validProfile(),
            ['skill_level' => 'competitive'],
        ))
            ->assertCreated()
            ->assertJsonPath('message', 'You are now a Side House member.');

        $memberPage = $this->get(route('user.membership'))
            ->assertOk()
            ->assertSee('Current open plays')
            ->assertSee('Member')
            ->assertSee('Beginner')
            ->assertSee('Monday')
            ->assertSee('Saturday')
            ->assertSee('No open plays right now.')
            ->assertSee('Buy perks')
            ->assertSee('data-membership-perks-open', false)
            ->assertDontSee('name="skill_level"', false)
            ->assertDontSee('Be a member');
        $this->assertMatchesRegularExpression(
            '/<div class="membership-perks-row">[\s\S]*?data-membership-perks-open[\s\S]*?<\/div>\s*<section class="membership-summary"/',
            $memberPage->getContent(),
        );

        $this->assertDatabaseHas('membership_profiles', [
            'user_id' => $user->user_id,
            'skill_level' => 'beginner',
            'contact_name' => 'Sample Player',
            'contact_email' => 'sample-player@example.test',
            'rank' => 'member',
        ]);
        $this->assertDatabaseCount('membership_profile_days', 2);
        $this->assertDatabaseCount('memberships', 0);
        $this->assertDatabaseCount('membership_plans', 0);
    }

    public function test_active_discount_list_includes_inactive_and_expired_cards_without_marking_them_owned(): void
    {
        $user = $this->makeUser();
        $otherUser = $this->makeUser();
        $this->createProfile($user);
        $this->createProfile($otherUser);
        $ownedPlan = $this->createPlan(['name' => 'Owned Christmas Gift']);
        $otherPlan = $this->createPlan(['name' => 'Other Player Gift']);
        $expiredPlan = $this->createPlan(['name' => 'Expired Gift']);
        $cancelledPlan = $this->createPlan(['name' => 'Cancelled Gift']);
        $couponPlan = $this->createPlan(['name' => 'Coupon Gift', 'type' => 'coupon']);

        $ownedMembership = Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $ownedPlan->id,
            'start_date' => now()->subDay()->toDateString(),
            'expiry_date' => now('Asia/Manila')->addDays(10)->toDateString(),
            'status' => 'active',
        ]);
        CardPurchase::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $ownedPlan->id,
            'plan_name' => $ownedPlan->name,
            'plan_price' => 650,
            'discount_type' => $ownedPlan->discount_type,
            'discount_value' => $ownedPlan->discount_value,
            'expiry_date' => $ownedMembership->expiry_date->toDateString(),
            'duration_days' => 30,
            'credits_applied' => 0,
            'amount_due' => 650,
            'status' => 'paid',
            'membership_id' => $ownedMembership->id,
        ]);
        $otherMembership = Membership::query()->create([
            'user_id' => $otherUser->user_id,
            'membership_plan_id' => $otherPlan->id,
            'start_date' => now()->subDay()->toDateString(),
            'expiry_date' => now('Asia/Manila')->addDays(10)->toDateString(),
            'status' => 'active',
        ]);
        $expiredMembership = Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $expiredPlan->id,
            'start_date' => now()->subMonth()->toDateString(),
            'expiry_date' => now('Asia/Manila')->subDay()->toDateString(),
            'status' => 'active',
        ]);
        $cancelledMembership = Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $cancelledPlan->id,
            'start_date' => now()->subDay()->toDateString(),
            'expiry_date' => now('Asia/Manila')->addDays(10)->toDateString(),
            'status' => 'cancelled',
        ]);
        Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $couponPlan->id,
            'start_date' => now()->subDay()->toDateString(),
            'expiry_date' => now('Asia/Manila')->addDays(10)->toDateString(),
            'status' => 'active',
        ]);

        $content = $this->signIn($user)->get(route('user.membership'))
            ->assertOk()
            ->assertSee('Active discount')
            ->assertSee('₱650.00')
            ->assertSee('Owned')
            ->assertSee('Inactive')
            ->assertSee('Expired')
            ->assertDontSee('No membership Cards yet. Buy perks to get one.')
            ->getContent();

        $this->assertSame(3, substr_count($content, 'data-active-card-open'));
        $this->assertStringContainsString('data-membership-id="'.$ownedMembership->id.'"', $content);
        $this->assertStringContainsString('data-membership-id="'.$expiredMembership->id.'"', $content);
        $this->assertStringContainsString('data-membership-id="'.$cancelledMembership->id.'"', $content);
        $this->assertStringNotContainsString('data-membership-id="'.$otherMembership->id.'"', $content);
        $this->assertSame(1, substr_count($content, 'data-card-activate'));
        $this->assertSame(1, substr_count($content, 'data-card-deactivate'));
        $this->assertSame(3, substr_count($content, 'data-active-card-neglect'));
        $this->assertSame(3, substr_count($content, 'data-card-plan-acquire'));
        $this->assertSame(3, substr_count($content, 'data-card-plan-acquire'));
    }

    public function test_active_discount_modal_shows_the_empty_state_without_an_active_card(): void
    {
        $user = $this->makeUser();
        $this->createProfile($user);

        $this->signIn($user)->get(route('user.membership'))
            ->assertOk()
            ->assertSee('No membership Cards yet. Buy perks to get one.');
    }

    public function test_members_can_edit_only_their_own_profile_and_posted_rank_is_ignored(): void
    {
        $user = $this->makeUser();
        $otherUser = $this->makeUser();
        $profile = $this->createProfile($user);
        $profile->update(['skill_level' => 'advanced']);
        $otherProfile = $this->createProfile($otherUser);
        $payload = [
            'skill_level' => 'expert',
            'playing_days' => [3, 5],
            'name' => 'Updated Profile Name',
            'phone_number' => '+639171234567',
            'email' => 'updated-profile@example.test',
            'rank' => 'admin',
        ];

        $this->patchJson(route('user.membership.profile.update'), $payload)
            ->assertUnauthorized();
        $admin = $this->makeUser('admin');
        $this->signIn($admin, ['view_as' => 'customer'])
            ->patchJson(route('user.membership.profile.update'), $payload)
            ->assertForbidden();

        $this->signIn($user)
            ->postJson(route('user.membership.store'), array_merge(
                $this->validProfile(),
                ['skill_level' => 'competitive'],
            ))
            ->assertOk();

        $this->patchJson(route('user.membership.profile.update'), $payload)
            ->assertOk()
            ->assertJsonPath('message', 'Membership profile updated.');

        $this->assertDatabaseHas('membership_profiles', [
            'id' => $profile->id,
            'user_id' => $user->user_id,
            'skill_level' => 'advanced',
            'contact_name' => 'Updated Profile Name',
            'contact_email' => 'updated-profile@example.test',
            'contact_phone' => '+639171234567',
            'rank' => 'member',
        ]);
        $this->assertDatabaseHas('membership_profiles', [
            'id' => $otherProfile->id,
            'contact_name' => $otherUser->name,
            'rank' => 'member',
        ]);
        $this->assertDatabaseCount('membership_profile_days', 3);
        $this->assertDatabaseHas('membership_profile_days', ['profile_id' => $profile->id, 'weekday' => 3]);
        $this->assertDatabaseHas('membership_profile_days', ['profile_id' => $profile->id, 'weekday' => 5]);

        $this->get(route('user.membership'))
            ->assertOk()
            ->assertSee('data-http-method="PATCH"', false)
            ->assertSee('Skill level is set by Side House staff.')
            ->assertDontSee('name="skill_level"', false)
            ->assertSee('value="Updated Profile Name"', false)
            ->assertSee('>Advanced</span>', false)
            ->assertSee('>Wednesday</span>', false)
            ->assertSee('>Friday</span>', false);
    }

    public function test_card_deactivation_is_idempotent_and_rejects_nonowners_guests_view_as_and_nonactive_rows(): void
    {
        $user = $this->makeUser();
        $otherUser = $this->makeUser();
        $admin = $this->makeUser('admin');
        $this->createProfile($user);
        $this->createProfile($otherUser);
        $plan = $this->createPlan(['name' => 'Christmas Gift']);
        $activeCard = Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $plan->id,
            'start_date' => now()->toDateString(),
            'expiry_date' => now('Asia/Manila')->addMonth()->toDateString(),
            'status' => 'active',
        ]);
        $otherCard = Membership::query()->create([
            'user_id' => $otherUser->user_id,
            'membership_plan_id' => $plan->id,
            'start_date' => now()->toDateString(),
            'expiry_date' => now('Asia/Manila')->addMonth()->toDateString(),
            'status' => 'active',
        ]);
        $expiredCard = Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $plan->id,
            'start_date' => now()->subMonth()->toDateString(),
            'expiry_date' => now('Asia/Manila')->subDay()->toDateString(),
            'status' => 'expired',
        ]);
        $url = route('user.membership.cards.deactivate', ['membership' => $activeCard->id]);

        $this->postJson($url)->assertUnauthorized();
        $this->signIn($user)->postJson(route('user.membership.cards.deactivate', ['membership' => $otherCard->id]))
            ->assertNotFound();
        $this->postJson(route('user.membership.cards.deactivate', ['membership' => $expiredCard->id]))
            ->assertStatus(409);
        $this->signIn($admin, ['view_as' => 'customer'])->postJson($url)
            ->assertForbidden();

        $this->signIn($user)->postJson($url)
            ->assertOk()
            ->assertJsonPath('message', 'Card deactivated.');
        $this->postJson($url)
            ->assertOk()
            ->assertJsonPath('message', 'Card already deactivated.');

        $this->assertDatabaseHas('memberships', [
            'id' => $activeCard->id,
            'status' => 'cancelled',
        ]);
        $this->assertDatabaseHas('memberships', [
            'id' => $otherCard->id,
            'status' => 'active',
        ]);

        $page = $this->get(route('user.membership'))->assertOk()->getContent();
        $this->assertStringContainsString('data-membership-id="'.$activeCard->id.'"', $page);
        $this->assertStringContainsString('>Inactive</span>', $page);
        $this->assertSame(
            1,
            ActivityLog::query()
                ->where('action', 'membership.card_deactivated')
                ->where('subject_id', $activeCard->id)
                ->count(),
        );
        $log = ActivityLog::query()->where('action', 'membership.card_deactivated')->firstOrFail();
        $this->assertSame($user->user_id, $log->user_id);
        $this->assertSame($plan->id, $log->properties['membership_plan_id']);
        $this->assertSame('deactivate', $log->properties['action']);
        $this->assertArrayNotHasKey('email', $log->properties);
        $this->assertArrayNotHasKey('payment_reference_id', $log->properties);
    }

    public function test_card_activation_requires_an_owned_inactive_unexpired_card_without_same_plan_conflict(): void
    {
        $user = $this->makeUser();
        $otherUser = $this->makeUser();
        $sameDayPlan = $this->createPlan(['name' => 'Same-day Card']);
        $samePlan = $this->createPlan(['name' => 'Conflicting Card']);
        $expiredPlan = $this->createPlan(['name' => 'Expired Card']);
        $removedPlan = $this->createPlan(['name' => 'Removed Card']);
        $otherPlan = $this->createPlan(['name' => 'Other Owner Card']);
        $today = now('Asia/Manila')->toDateString();

        $sameDayCard = Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $sameDayPlan->id,
            'start_date' => $today,
            'expiry_date' => $today,
            'status' => 'cancelled',
        ]);
        Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $samePlan->id,
            'start_date' => $today,
            'expiry_date' => now('Asia/Manila')->addDays(2)->toDateString(),
            'status' => 'active',
        ]);
        $conflictingCard = Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $samePlan->id,
            'start_date' => $today,
            'expiry_date' => now('Asia/Manila')->addDays(2)->toDateString(),
            'status' => 'cancelled',
        ]);
        $expiredCard = Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $expiredPlan->id,
            'start_date' => now('Asia/Manila')->subDays(2)->toDateString(),
            'expiry_date' => now('Asia/Manila')->subDay()->toDateString(),
            'status' => 'cancelled',
        ]);
        $removedCard = Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $removedPlan->id,
            'start_date' => $today,
            'expiry_date' => now('Asia/Manila')->addDays(2)->toDateString(),
            'status' => 'removed',
        ]);
        $otherCard = Membership::query()->create([
            'user_id' => $otherUser->user_id,
            'membership_plan_id' => $otherPlan->id,
            'start_date' => $today,
            'expiry_date' => now('Asia/Manila')->addDays(2)->toDateString(),
            'status' => 'cancelled',
        ]);

        $this->signIn($user)
            ->postJson(route('user.membership.cards.activate', ['membership' => $sameDayCard->id]))
            ->assertOk()
            ->assertJsonPath('message', 'Card activated.');
        $this->postJson(route('user.membership.cards.activate', ['membership' => $conflictingCard->id]))
            ->assertStatus(409)
            ->assertJsonPath('message', 'You already have an active Card for this plan.');
        $this->postJson(route('user.membership.cards.activate', ['membership' => $expiredCard->id]))
            ->assertStatus(409)
            ->assertJsonPath('message', 'Expired Cards cannot be activated.');
        $this->postJson(route('user.membership.cards.activate', ['membership' => $removedCard->id]))
            ->assertStatus(409)
            ->assertJsonPath('message', 'Removed Cards cannot be activated.');
        $this->postJson(route('user.membership.cards.activate', ['membership' => $otherCard->id]))
            ->assertNotFound();

        $this->assertSame('active', $sameDayCard->fresh()->status);
        $this->assertSame('cancelled', $conflictingCard->fresh()->status);
        $this->assertSame(1, ActivityLog::query()->where('action', 'membership.card_activated')->count());
        $log = ActivityLog::query()->where('action', 'membership.card_activated')->firstOrFail();
        $this->assertSame($user->user_id, $log->user_id);
        $this->assertSame($sameDayCard->id, $log->properties['membership_id']);
        $this->assertSame($sameDayPlan->id, $log->properties['membership_plan_id']);
        $this->assertSame('activate', $log->properties['action']);
        $this->assertArrayNotHasKey('email', $log->properties);
        $this->assertArrayNotHasKey('payment_reference_id', $log->properties);
    }

    public function test_neglect_removes_active_inactive_and_expired_cards_without_deleting_or_refunding(): void
    {
        $user = $this->makeUser();
        $otherUser = $this->makeUser();
        $this->createProfile($user);
        $plan = $this->createPlan(['name' => 'Neglected Card']);
        $today = now('Asia/Manila')->toDateString();
        $cards = collect([
            ['status' => 'active', 'expiry_date' => now('Asia/Manila')->addDays(3)->toDateString()],
            ['status' => 'cancelled', 'expiry_date' => now('Asia/Manila')->addDays(3)->toDateString()],
            ['status' => 'expired', 'expiry_date' => now('Asia/Manila')->subDay()->toDateString()],
        ])->map(fn (array $state): Membership => Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $plan->id,
            'start_date' => $today,
            'expiry_date' => $state['expiry_date'],
            'status' => $state['status'],
        ]));
        $purchase = CardPurchase::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'plan_price' => 500,
            'discount_type' => $plan->discount_type,
            'discount_value' => $plan->discount_value,
            'expiry_date' => $cards[0]->expiry_date->toDateString(),
            'duration_days' => 30,
            'credits_applied' => 0,
            'amount_due' => 500,
            'status' => 'paid',
            'membership_id' => $cards[0]->id,
        ]);
        $walletCount = CreditWallet::query()->count();
        $transactionCount = \App\Models\CreditTransaction::query()->count();
        $refundCount = \App\Models\ManualCreditRefund::query()->count();

        $this->signIn($otherUser)
            ->postJson(route('user.membership.cards.neglect', ['membership' => $cards[0]->id]))
            ->assertNotFound();
        $this->signIn($user);
        foreach ($cards as $card) {
            $this->postJson(route('user.membership.cards.neglect', ['membership' => $card->id]))
                ->assertOk()
                ->assertJsonPath('message', 'Card removed from your memberships.');
            $this->assertDatabaseHas('memberships', ['id' => $card->id, 'status' => 'removed']);
        }
        $this->postJson(route('user.membership.cards.neglect', ['membership' => $cards[0]->id]))
            ->assertOk()
            ->assertJsonPath('message', 'Card already removed.');

        $this->assertDatabaseCount('memberships', 3);
        $this->assertSame($cards[0]->id, $purchase->fresh()->membership_id);
        $this->assertSame($walletCount, CreditWallet::query()->count());
        $this->assertSame($transactionCount, \App\Models\CreditTransaction::query()->count());
        $this->assertSame($refundCount, \App\Models\ManualCreditRefund::query()->count());
        $this->assertSame(3, ActivityLog::query()->where('action', 'membership.card_neglected')->count());
        foreach (ActivityLog::query()->where('action', 'membership.card_neglected')->get() as $log) {
            $this->assertSame($user->user_id, $log->user_id);
            $this->assertSame((int) $log->subject_id, (int) $log->properties['membership_id']);
            $this->assertSame((int) $plan->id, (int) $log->properties['membership_plan_id']);
            $this->assertSame('neglect', $log->properties['action']);
            $this->assertArrayNotHasKey('email', $log->properties);
            $this->assertArrayNotHasKey('payment_reference_id', $log->properties);
        }

        $page = $this->get(route('user.membership'))->assertOk()->getContent();
        foreach ($cards as $card) {
            $this->assertStringNotContainsString('data-membership-id="'.$card->id.'"', $page);
        }
        $this->assertStringContainsString('No membership Cards yet. Buy perks to get one.', $page);
    }

    public function test_neglect_confirmation_modal_has_only_cancel_and_confirm_actions(): void
    {
        $user = $this->makeUser();
        $this->createProfile($user);
        $plan = $this->createPlan(['name' => 'Modal Card']);
        Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $plan->id,
            'start_date' => now('Asia/Manila')->toDateString(),
            'expiry_date' => now('Asia/Manila')->addDays(2)->toDateString(),
            'status' => 'active',
        ]);

        $content = $this->signIn($user)->get(route('user.membership'))->assertOk()->getContent();
        preg_match(
            '/<div class="membership-modal-overlay membership-neglect-overlay" id="membershipNeglectModal".*?<\/section>\s*<\/div>/s',
            $content,
            $modal,
        );

        $this->assertNotEmpty($modal);
        $this->assertSame(2, substr_count($modal[0], '<button'));
        $this->assertStringContainsString('>Cancel</button>', $modal[0]);
        $this->assertStringContainsString('>Confirm</button>', $modal[0]);
        $this->assertStringContainsString('Modal Card', $content);
        $this->assertStringContainsString('permanently removed from your memberships', $modal[0]);
        $this->assertStringContainsString('no refund will be given', strtolower($modal[0]));
    }

    public function test_buy_perks_modal_lists_only_purchasable_cards_with_shared_labels(): void
    {
        $user = $this->makeUser();
        $this->createProfile($user);
        $expiryDate = now(config('app.timezone'))->addWeek();
        $unsafeName = '<img src=x onerror=alert(1)>';

        $this->createPlan([
            'name' => $unsafeName,
            'discount_type' => 'percentage',
            'discount_value' => 15,
            'expiry_date' => $expiryDate->toDateString(),
        ]);
        $this->createPlan([
            'name' => 'Fixed amount card',
            'discount_type' => 'fixed',
            'discount_value' => 35.5,
            'discount_percent' => 0,
            'expiry_date' => null,
        ]);
        $this->createPlan([
            'name' => 'Coupon plan',
            'type' => 'coupon',
        ]);
        $this->createPlan([
            'name' => 'Free card',
            'price' => 0,
        ]);
        $this->createPlan([
            'name' => 'Inactive card',
            'status' => 'inactive',
        ]);
        $this->createPlan([
            'name' => 'Expired card',
            'expiry_date' => now(config('app.timezone'))->subDay()->toDateString(),
        ]);

        $response = $this->signIn($user)->get(route('user.membership'))
            ->assertOk()
            ->assertSee('data-membership-perks-open', false)
            ->assertSee('id="membershipPerksModal"', false)
            ->assertSee('data-perks-view="details"', false)
            ->assertSee('data-perks-view="preview"', false)
            ->assertSee('data-preview-field="use-credits"', false)
            ->assertSee('QR code containing plan information only')
            ->assertSee('Equipment and open play prices')
            ->assertSee(e($unsafeName), false)
            ->assertDontSee($unsafeName, false)
            ->assertSee('15% off')
            ->assertSee('Valid through')
            ->assertSee($expiryDate->format('M j, Y'))
            ->assertSee('Applies to')
            ->assertSee('Standard court bookings')
            ->assertSee('₱500.00')
            ->assertDontSee('Not available for online purchase yet.')
            ->assertDontSee('Fixed amount card')
            ->assertDontSee('Free card')
            ->assertDontSee('Inactive card')
            ->assertDontSee('Expired card')
            ->assertDontSee('Coupon plan')
            ->assertDontSee('data-plan-qr', false);

        $this->assertSame(1, substr_count($response->getContent(), 'data-card-plan-acquire'));
    }

    public function test_card_expiring_today_is_still_available_for_purchase_until_end_of_day(): void
    {
        $user = $this->makeUser();
        $this->createProfile($user);
        $this->createPlan([
            'name' => 'Today card',
            'expiry_date' => now('Asia/Manila')->toDateString(),
        ]);

        $response = $this->signIn($user)->get(route('user.membership'))
            ->assertOk()
            ->assertSee('Today card')
            ->assertSee('Valid through '.now('Asia/Manila')->format('M j, Y'));

        $this->assertSame(1, substr_count($response->getContent(), 'data-card-plan-acquire'));
    }

    public function test_card_purchase_preview_uses_profile_name_and_shared_plan_labels(): void
    {
        $user = $this->makeUser();
        $profile = $this->createProfile($user);
        $profile->update(['contact_name' => 'Profile Buyer']);
        $plan = $this->createPlan();

        $response = $this->signIn($user)
            ->getJson(route('user.membership.card-purchase-preview', ['membershipPlan' => $plan->id]));

        $response->assertOk()
            ->assertJsonPath('buyer_name', 'Profile Buyer')
            ->assertJsonPath('card.discount_label', '15% off')
            ->assertJsonPath('card.validity_label', '30 days from payment')
            ->assertJsonPath('card.plan_price_label', '₱500.00')
            ->assertJsonPath('credits.available_balance', 0)
            ->assertJsonPath('credits.applied', 0)
            ->assertJsonPath('amount_due', 500)
            ->assertJsonPath('use_credits', true);

        $qrSvg = base64_decode($response->json('card.qr_svg_base64'), true);
        $this->assertIsString($qrSvg);
        $this->assertStringContainsString('<svg', $qrSvg);
    }

    public function test_card_purchase_preview_quotes_given_and_reserved_credits_without_writing(): void
    {
        $user = $this->makeUser();
        $this->createProfile($user);
        $plan = $this->createPlan();
        $wallet = CreditWallet::create([
            'user_id' => $user->user_id,
            'given_balance' => 100,
            'reserved_balance' => 50,
        ]);

        $this->signIn($user)
            ->getJson(route('user.membership.card-purchase-preview', [
                'membershipPlan' => $plan->id,
                'use_credits' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('credits.available_balance_label', '₱150.00')
            ->assertJsonPath('credits.given_used', 100)
            ->assertJsonPath('credits.reserved_used', 50)
            ->assertJsonPath('credits.applied', 150)
            ->assertJsonPath('amount_due', 350)
            ->assertJsonPath('payment_available', true);

        $this->getJson(route('user.membership.card-purchase-preview', [
            'membershipPlan' => $plan->id,
            'use_credits' => 0,
        ]))
            ->assertOk()
            ->assertJsonPath('credits.available_balance', 150)
            ->assertJsonPath('credits.applied', 0)
            ->assertJsonPath('amount_due', 500)
            ->assertJsonPath('use_credits', false);

        $this->assertSame(100, (int) $wallet->fresh()->given_balance);
        $this->assertSame(50, (int) $wallet->fresh()->reserved_balance);
        $this->assertDatabaseCount('credit_transactions', 0);
        $this->assertDatabaseCount('credit_payment_holds', 0);
        $this->assertDatabaseCount('memberships', 0);
    }

    public function test_card_purchase_preview_supports_a_zero_total_without_creating_a_membership(): void
    {
        $user = $this->makeUser();
        $this->createProfile($user);
        $plan = $this->createPlan(['price' => 500]);
        CreditWallet::create([
            'user_id' => $user->user_id,
            'given_balance' => 600,
            'reserved_balance' => 0,
        ]);

        $this->signIn($user)
            ->getJson(route('user.membership.card-purchase-preview', ['membershipPlan' => $plan->id]))
            ->assertOk()
            ->assertJsonPath('credits.applied', 500)
            ->assertJsonPath('amount_due', 0)
            ->assertJsonPath('payment_available', true);

        $this->assertDatabaseCount('memberships', 0);
        $this->assertDatabaseCount('credit_transactions', 0);
    }

    public function test_card_preview_preserves_centavo_price_and_warns_when_credit_remainder_is_below_qr_minimum(): void
    {
        $user = $this->makeUser();
        $this->createProfile($user);
        $plan = $this->createPlan(['price' => 500.50]);
        CreditWallet::create([
            'user_id' => $user->user_id,
            'given_balance' => 500,
            'reserved_balance' => 0,
        ]);

        $this->signIn($user)
            ->getJson(route('user.membership.card-purchase-preview', ['membershipPlan' => $plan->id]))
            ->assertOk()
            ->assertJsonPath('card.plan_price_label', '₱500.50')
            ->assertJsonPath('card.checkout_price_label', '₱500.50')
            ->assertJsonPath('card.price_rounding_note', 'Credits are applied in whole-peso increments.')
            ->assertJsonPath('credits.applied', 500)
            ->assertJsonPath('amount_due', 0.5)
            ->assertJsonPath('amount_due_label', '₱0.50')
            ->assertJsonPath('payment_available', false);
    }

    public function test_card_purchase_preview_rejects_guests_nonmembers_and_admin_view_as(): void
    {
        $plan = $this->createPlan();
        $previewUrl = route('user.membership.card-purchase-preview', ['membershipPlan' => $plan->id]);

        $this->get($previewUrl)->assertRedirect(route('login'));

        $user = $this->makeUser();
        $this->signIn($user)->getJson($previewUrl)
            ->assertForbidden()
            ->assertJsonPath('message', 'Join as a member before viewing card purchase details.');

        $admin = $this->makeUser('admin');
        $this->signIn($admin, ['view_as' => 'customer'])->getJson($previewUrl)
            ->assertForbidden()
            ->assertJsonPath('message', 'Switch back to your own account to view card purchase details.');
    }

    public function test_admin_view_as_sees_card_details_without_an_acquire_action(): void
    {
        $admin = $this->makeUser('admin');
        $this->createProfile($admin);
        $this->createPlan(['name' => 'View-as card']);

        $this->signIn($admin, ['view_as' => 'customer'])
            ->get(route('user.membership'))
            ->assertOk()
            ->assertSee('View-as card')
            ->assertSee('Purchases are unavailable in Switch access.')
            ->assertDontSee('data-card-plan-acquire', false)
            ->assertDontSee('data-card-plan-confirm', false);
    }

    public function test_card_purchase_preview_rejects_non_sellable_plans(): void
    {
        $user = $this->makeUser();
        $this->createProfile($user);
        $unavailablePlans = [
            ['name' => 'Fixed discount card', 'discount_type' => 'fixed', 'discount_percent' => 0],
            ['name' => 'Free card', 'price' => 0],
            ['name' => 'Inactive card', 'status' => 'inactive'],
            ['name' => 'Expired card', 'expiry_date' => now('Asia/Manila')->subDay()->toDateString()],
            ['name' => 'Coupon plan', 'type' => 'coupon'],
        ];

        foreach ($unavailablePlans as $attributes) {
            $plan = $this->createPlan($attributes);
            $this->signIn($user)
                ->getJson(route('user.membership.card-purchase-preview', ['membershipPlan' => $plan->id]))
                ->assertUnprocessable()
                ->assertJsonPath('message', 'This Card plan is not available for online purchase.');
        }
    }

    public function test_buy_perks_lists_purchasable_cards_and_hides_unavailable_cards(): void
    {
        $user = $this->makeUser();
        $this->createProfile($user);
        $this->createPlan(['name' => 'Purchasable card']);
        $this->createPlan(['name' => 'Inactive card', 'status' => 'inactive']);
        $this->createPlan([
            'name' => 'Expired card',
            'expiry_date' => now('Asia/Manila')->subDay()->toDateString(),
        ]);
        $this->createPlan(['name' => 'Coupon plan', 'type' => 'coupon']);

        $this->signIn($user)->get(route('user.membership'))
            ->assertOk()
            ->assertSee('Explore Card plans and their benefits.')
            ->assertSee('Purchasable card')
            ->assertSee('data-card-plan-acquire', false)
            ->assertDontSee('Inactive card')
            ->assertDontSee('Expired card')
            ->assertDontSee('Coupon plan')
            ->assertDontSee('online purchase availability');
    }

    public function test_buy_perks_keeps_owned_card_even_when_plan_is_no_longer_purchasable(): void
    {
        $user = $this->makeUser();
        $this->createProfile($user);
        $plan = $this->createPlan([
            'name' => 'Owned inactive card',
            'status' => 'inactive',
        ]);
        Membership::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $plan->id,
            'start_date' => now('Asia/Manila')->subDay()->toDateString(),
            'expiry_date' => now('Asia/Manila')->addDays(10)->toDateString(),
            'status' => 'active',
        ]);

        $content = $this->signIn($user)->get(route('user.membership'))
            ->assertOk()
            ->assertSee('Owned inactive card')
            ->assertSee('Owned')
            ->assertDontSee('Not available for online purchase yet.')
            ->getContent();

        $this->assertStringContainsString('class="membership-card-owned-badge">Owned</span>', $content);
    }

    public function test_member_perks_modal_shows_empty_state_when_no_purchasable_cards_remain(): void
    {
        $user = $this->makeUser();
        $this->createProfile($user);
        $this->createPlan(['name' => 'Coupon only', 'type' => 'coupon']);
        $this->createPlan(['name' => 'Inactive only', 'status' => 'inactive']);
        $this->createPlan([
            'name' => 'Expired only',
            'expiry_date' => now('Asia/Manila')->subDay()->toDateString(),
        ]);

        $this->signIn($user)->get(route('user.membership'))
            ->assertOk()
            ->assertSee('Buy perks')
            ->assertSee('No perks are available to buy right now.')
            ->assertDontSee('Coupon only')
            ->assertDontSee('Inactive only')
            ->assertDontSee('Expired only');
    }

    public function test_profile_validation_rejects_invalid_days_and_contacts(): void
    {
        $user = $this->makeUser();
        $invalidProfiles = [
            [['playing_days' => []], 'playing_days'],
            [['phone_number' => '1------'], 'phone_number'],
            [['email' => 'not-an-email'], 'email'],
        ];

        foreach ($invalidProfiles as [$overrides, $field]) {
            $this->signIn($user)
                ->postJson(route('user.membership.store'), array_merge($this->validProfile(), $overrides))
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }

        $this->assertDatabaseCount('membership_profiles', 0);
    }

    public function test_repeated_submission_returns_existing_profile_without_duplicate_days(): void
    {
        $user = $this->makeUser();
        $payload = $this->validProfile();

        $this->signIn($user)->postJson(route('user.membership.store'), $payload)->assertCreated();
        $this->postJson(route('user.membership.store'), $payload)
            ->assertOk()
            ->assertJsonPath('message', 'You are already a member.');

        $this->assertDatabaseCount('membership_profiles', 1);
        $this->assertDatabaseCount('membership_profile_days', 2);
    }

    public function test_request_cannot_choose_another_users_profile_owner(): void
    {
        $user = $this->makeUser();
        $otherUser = $this->makeUser();

        $this->signIn($user)
            ->postJson(route('user.membership.store'), $this->validProfile() + ['user_id' => $otherUser->user_id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_id');

        $this->assertDatabaseCount('membership_profiles', 0);
    }

    public function test_admin_can_view_as_customer_but_cannot_join_as_the_admin(): void
    {
        $admin = $this->makeUser('admin');
        $this->signIn($admin, ['view_as' => 'customer'])
            ->get(route('user.membership'))
            ->assertOk()
            ->assertSee('Be a member');

        $this->postJson(route('user.membership.store'), array_merge(
            $this->validProfile(),
            ['skill_level' => 'not-a-level'],
        ))
            ->assertForbidden()
            ->assertJsonPath('message', 'Switch back to your own account to join.');

        $this->postJson(route('user.membership.store'), $this->validProfile())
            ->assertForbidden()
            ->assertJsonPath('message', 'Switch back to your own account to join.');

        $this->assertDatabaseCount('membership_profiles', 0);
    }

    public function test_admin_in_view_as_sees_open_plays_without_join_links(): void
    {
        $timezone = 'Asia/Manila';
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00', $timezone));
        $admin = $this->makeUser('admin');
        $court = $this->makeCourt('Main Court');
        $date = Carbon::now($timezone)->addDay()->toDateString();

        $this->createProfile($admin);
        $this->makeOpenPlay($admin, $court->id, $date, '18:00:00', 4, 200, 'View-as open play');

        $guard = config('auth.multi_guard') ? 'admin' : 'web';
        $bookingUrl = route('book.index', [
            'date' => $date,
            'time' => '18:00',
            'court' => (string) $court->id,
        ]);
        $this->actingAs($admin, $guard)->withSession([
            GuardSessionState::key('access_version_user_id', $guard) => $admin->user_id,
            GuardSessionState::key('access_version', $guard) => (int) $admin->access_version,
            GuardSessionState::key('mfa_passed_at', $guard) => now()->timestamp,
            GuardSessionState::key('mfa_passed_user_id', $guard) => $admin->user_id,
            GuardSessionState::key('view_as', $guard) => 'customer',
        ])->get(route('user.membership'))
            ->assertOk()
            ->assertSee('Switch back to your own account to join open plays.')
            ->assertSee('aria-disabled="true"', false)
            ->assertDontSee('href="'.e($bookingUrl).'"', false);
    }

    public function test_open_plays_exclude_started_events_and_show_full_and_free_events(): void
    {
        $timezone = 'Asia/Manila';
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00', $timezone));
        $member = $this->makeUser();
        $creator = $this->makeUser('admin');
        $court = $this->makeCourt('Main Court');
        $today = Carbon::now($timezone)->toDateString();
        $tomorrow = Carbon::now($timezone)->addDay()->toDateString();

        $this->createProfile($member);
        $this->makeOpenPlay($creator, $court->id, $today, '13:00:00', 4, 200, 'Already started');
        $this->makeOpenPlay($creator, $court->id, $tomorrow, '18:00:00', 4, 0, 'Free game');
        $this->makeOpenPlay($creator, $court->id, $tomorrow, '20:00:00', 1, 500, 'Full game');
        $this->addBooking($member, $court, $tomorrow, '20:00:00');

        $freePlayUrl = route('book.index', [
            'date' => $tomorrow,
            'time' => '18:00',
            'court' => (string) $court->id,
        ]);
        $fullPlayUrl = route('book.index', [
            'date' => $tomorrow,
            'time' => '20:00',
            'court' => (string) $court->id,
        ]);
        $response = $this->signIn($member)->get(route('user.membership'))
            ->assertOk()
            ->assertSee('Free game')
            ->assertSee('Free')
            ->assertSee('4 of 4 left')
            ->assertSee('Full game')
            ->assertSee('0 of 1 left')
            ->assertSee('Full')
            ->assertDontSee('Already started');

        $response->assertSee('href="'.e($freePlayUrl).'"', false)
            ->assertDontSee('href="'.e($fullPlayUrl).'"', false)
            ->assertSee('aria-disabled="true"', false)
            ->assertSee('This open play is full.', false);

        $this->get($freePlayUrl)
            ->assertOk()
            ->assertSee('data-deep-link-date="'.$tomorrow.'"', false)
            ->assertSee('data-deep-link-time="18:00"', false)
            ->assertSee('data-deep-link-court="'.$court->id.'"', false);
    }

    public function test_any_court_open_play_uses_the_best_per_court_remaining_count(): void
    {
        $timezone = 'Asia/Manila';
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00', $timezone));
        $member = $this->makeUser();
        $creator = $this->makeUser('admin');
        $courtOne = $this->makeCourt('Court One');
        $courtTwo = $this->makeCourt('Court Two');
        $date = Carbon::now($timezone)->addDay()->toDateString();

        $this->createProfile($member);
        $this->makeOpenPlay($creator, null, $date, '18:00:00', 4, 0, 'All-court event');
        $this->addBooking($member, $courtOne, $date, '18:00:00');
        $this->addBooking($member, $courtOne, $date, '18:00:00');
        $this->addBooking($member, $courtOne, $date, '18:00:00');
        $this->addBooking($member, $courtOne, $date, '18:00:00');
        $this->addBooking($member, $courtTwo, $date, '18:00:00');

        $bookingUrl = route('book.index', [
            'date' => $date,
            'time' => '18:00',
            'court' => (string) $courtTwo->id,
        ]);
        $response = $this->signIn($member)->get(route('user.membership'))
            ->assertOk()
            ->assertSee('All-court event')
            ->assertSee('Any court')
            ->assertSee('3 of 4 left');

        $response->assertSee('href="'.e($bookingUrl).'"', false);
        $this->get($bookingUrl)
            ->assertOk()
            ->assertSee('data-deep-link-date="'.$date.'"', false)
            ->assertSee('data-deep-link-time="18:00"', false)
            ->assertSee('data-deep-link-court="'.$courtTwo->id.'"', false);
    }

    public function test_open_play_list_is_capped_at_twenty_entries(): void
    {
        $timezone = 'Asia/Manila';
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00', $timezone));
        $member = $this->makeUser();
        $creator = $this->makeUser('admin');
        $court = $this->makeCourt('Main Court');
        $this->createProfile($member);

        for ($day = 1; $day <= 21; $day++) {
            $date = Carbon::now($timezone)->addDays($day)->toDateString();
            $this->makeOpenPlay($creator, $court->id, $date, '18:00:00', 4, 0, "Open play {$day}");
        }

        $response = $this->signIn($member)->get(route('user.membership'))->assertOk();
        $this->assertSame(20, substr_count($response->getContent(), 'class="open-play-item'));
        $response->assertSee('Open play 20')->assertDontSee('Open play 21');
    }

    public function test_membership_page_escapes_account_and_event_text(): void
    {
        $timezone = 'Asia/Manila';
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00', $timezone));
        $member = $this->makeUser();
        $member->update(['name' => '<img src=x onerror=alert(1)>']);
        $creator = $this->makeUser('admin');
        $court = $this->makeCourt('Main Court');
        $date = Carbon::now($timezone)->addDay()->toDateString();

        $this->signIn($member)
            ->get(route('user.membership'))
            ->assertOk()
            ->assertSee('value="&lt;img src=x onerror=alert(1)&gt;"', false)
            ->assertDontSee('<img src=x onerror=alert(1)>', false);

        $this->createProfile($member);
        $this->makeOpenPlay($creator, $court->id, $date, '18:00:00', 4, 0, '<script>alert(1)</script>');

        $this->get(route('user.membership'))
            ->assertOk()
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_profile_badge_uses_membership_profile_and_links_to_membership_page(): void
    {
        $user = $this->makeUser();

        $this->signIn($user)->get(route('user.profile'))
            ->assertOk()
            ->assertSee('Not a member')
            ->assertSee('href="'.route('user.membership').'" class="verify-badge membership-badge-no membership-badge-link"', false);

        $this->createProfile($user);

        $this->get(route('user.profile'))
            ->assertOk()
            ->assertSee('href="'.route('user.membership').'" class="verify-badge membership-badge-yes membership-badge-link"', false)
            ->assertSee('>Member</a>', false)
            ->assertDontSee('membership_verified_at');
    }
}
