<?php

namespace Tests\Feature;

use App\Jobs\SendMembershipCardGiveawayEmail;
use App\Models\ActivityLog;
use App\Models\BusinessSetting;
use App\Models\CardPurchase;
use App\Models\Court;
use App\Models\Membership;
use App\Models\MembershipGiveaway;
use App\Models\MembershipGiveawayBatch;
use App\Models\MembershipPlan;
use App\Models\MembershipProfile;
use App\Models\Notification;
use App\Models\User;
use App\Support\GuardSessionState;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

class MembershipCardGiveawayTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'user', ?string $email = null): User
    {
        static $sequence = 0;
        $sequence++;

        return User::create([
            'username' => "giveaway-{$role}-{$sequence}",
            'name' => ucfirst($role).' Giveaway User '.$sequence,
            'email' => $email ?? "giveaway-{$role}-{$sequence}@example.test",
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
            'name' => "Giveaway Card {$sequence}",
            'description' => 'A card available for customer giveaways.',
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

    private function previewUrl(User $actor, MembershipPlan $plan): string
    {
        $route = $actor->role === 'owner'
            ? 'owner.memberships.giveaway.preview'
            : 'admin.memberships.giveaway.preview';

        return route($route, ['membershipPlan' => $plan->id]);
    }

    private function giveUrl(User $actor, MembershipPlan $plan): string
    {
        $route = $actor->role === 'owner'
            ? 'owner.memberships.giveaway'
            : 'admin.memberships.giveaway';

        return route($route, ['membershipPlan' => $plan->id]);
    }

    private function preview(
        User $actor,
        MembershipPlan $plan,
        string $mode = 'selected',
        string|array $emails = [],
        ?string $expiry = null
    ): TestResponse {
        $emailRows = is_array($emails)
            ? $emails
            : (preg_split('/[,\\r\\n]+/u', $emails, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $payload = ['mode' => $mode, 'emails' => $emailRows];
        if ($expiry !== null) {
            $payload['expires_at'] = $expiry;
        }

        return $this->signIn($actor)->postJson($this->previewUrl($actor, $plan), $payload);
    }

    private function give(User $actor, MembershipPlan $plan, string $token): TestResponse
    {
        return $this->signIn($actor)->postJson($this->giveUrl($actor, $plan), [
            'confirmation_token' => $token,
        ]);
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

    private function pendingPurchase(User $user, MembershipPlan $plan): CardPurchase
    {
        return CardPurchase::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'plan_price' => $plan->price,
            'discount_type' => $plan->discount_type,
            'discount_value' => $plan->discount_value,
            'expiry_date' => $plan->expiry_date,
            'duration_days' => $plan->duration_days,
            'credits_applied' => 0,
            'amount_due' => $plan->price,
            'status' => 'pending',
            'expires_at' => now()->addMinutes(15),
        ]);
    }

    public function test_admin_and_owner_can_give_cards_in_their_route_lanes_and_other_roles_are_denied(): void
    {
        $admin = $this->user('admin');
        $owner = $this->user('owner');
        $customerOne = $this->user();
        $customerTwo = $this->user();
        $plan = $this->plan();

        $adminPage = $this->signIn($admin)
            ->get(route('admin.memberships.index'))
            ->assertOk()
            ->assertSee('Give card')
            ->assertSee('data-giveaway-preview-url="'.route('admin.memberships.giveaway.preview', ['membershipPlan' => $plan->id]).'"', false)
            ->assertSee('data-giveaway-suggestions-url="'.route('admin.memberships.giveaway.suggestions').'"', false)
            ->assertSee('data-list-url="'.route('admin.memberships.giveaway.list').'"', false)
            ->assertSee('id="membershipGiveawayListToggle"', false)
            ->assertSee('id="membershipGiveawayListPanel"', false)
            ->assertSee('id="membershipGiveawayModeToggle"', false)
            ->assertSee('Giveaway Coupons')
            ->assertSee('data-multi-preview-url="'.route('admin.memberships.giveaway.multi.preview').'"', false)
            ->assertSee('data-multi-give-url="'.route('admin.memberships.giveaway.multi').'"', false)
            ->assertSee('id="membershipGiveawayModal"', false)
            ->assertSee('Review giveaway')
            ->assertSee('id="membershipGiveawayConfirm" hidden', false)
            ->assertSee('name="emails[]"', false)
            ->assertSee('role="combobox"', false)
            ->assertSee('role="listbox"', false)
            ->assertDontSee('<textarea id="membershipGiveawayEmails"', false);
        $this->assertStringContainsString('data-giveaway-preview-url', $adminPage->getContent());
        $giveawayScript = file_get_contents(public_path('js/admin/memberships.js'));
        $this->assertStringContainsString('giveawayCancelButton.hidden = true', $giveawayScript);
        $this->assertStringContainsString('giveawayReviewButton.hidden = true', $giveawayScript);
        $this->assertStringContainsString('This email is already listed.', $giveawayScript);
        $this->assertStringContainsString('length >= 100', $giveawayScript);

        $adminPreview = $this->preview($admin, $plan, 'selected', $customerOne->email)->assertOk();
        $this->give($admin, $plan, $adminPreview->json('confirmation_token'))
            ->assertOk()
            ->assertJsonPath('given', 1);

        $ownerPage = $this->signIn($owner)
            ->get(route('owner.memberships.index'))
            ->assertOk()
            ->assertSee('Give card')
            ->assertSee('data-giveaway-preview-url="'.route('owner.memberships.giveaway.preview', ['membershipPlan' => $plan->id]).'"', false)
            ->assertSee('data-giveaway-suggestions-url="'.route('owner.memberships.giveaway.suggestions').'"', false)
            ->assertSee('data-list-url="'.route('owner.memberships.giveaway.list').'"', false)
            ->assertSee('id="membershipGiveawayModeToggle"', false)
            ->assertSee('data-multi-preview-url="'.route('owner.memberships.giveaway.multi.preview').'"', false)
            ->assertSee('data-multi-give-url="'.route('owner.memberships.giveaway.multi').'"', false)
            ->assertSee('id="membershipGiveawayListToggle"', false)
            ->assertSee('id="membershipGiveawayListPanel"', false);
        $this->assertStringContainsString('data-giveaway-url', $ownerPage->getContent());

        $ownerPreview = $this->preview($owner, $plan, 'selected', $customerTwo->email)->assertOk();
        $this->give($owner, $plan, $ownerPreview->json('confirmation_token'))
            ->assertOk()
            ->assertJsonPath('given', 1);

        foreach (['staff', 'user'] as $role) {
            $unauthorized = $this->user($role);
            foreach ([
                route('admin.memberships.giveaway.preview', ['membershipPlan' => $plan->id]),
                route('admin.memberships.giveaway', ['membershipPlan' => $plan->id]),
                route('owner.memberships.giveaway.preview', ['membershipPlan' => $plan->id]),
                route('owner.memberships.giveaway', ['membershipPlan' => $plan->id]),
            ] as $url) {
                $payload = str_contains($url, '/preview')
                    ? ['mode' => 'selected', 'emails' => [$customerOne->email]]
                    : ['confirmation_token' => 'invalid'];
                $response = $this->signIn($unauthorized)->postJson($url, $payload);
                $this->assertContains($response->getStatusCode(), [302, 401, 403, 404]);
            }
        }

        foreach ([
            route('admin.memberships.giveaway.preview', ['membershipPlan' => $plan->id]),
            route('admin.memberships.giveaway', ['membershipPlan' => $plan->id]),
            route('owner.memberships.giveaway.preview', ['membershipPlan' => $plan->id]),
            route('owner.memberships.giveaway', ['membershipPlan' => $plan->id]),
        ] as $url) {
            $payload = str_contains($url, '/preview')
                ? ['mode' => 'all']
                : ['confirmation_token' => 'invalid'];
            $response = $this->postJson($url, $payload);
            $this->assertContains($response->getStatusCode(), [302, 401, 403, 429]);
        }

        $this->assertContains(
            'admin.mfa',
            Route::getRoutes()->getByName('admin.memberships.giveaway.preview')->gatherMiddleware(),
        );
        $this->assertContains(
            'admin.mfa',
            Route::getRoutes()->getByName('owner.memberships.giveaway.preview')->gatherMiddleware(),
        );
        foreach ([
            'admin.memberships.giveaway.preview',
            'admin.memberships.giveaway',
            'owner.memberships.giveaway.preview',
            'owner.memberships.giveaway',
        ] as $routeName) {
            $this->assertContains(
                'throttle:5,1,membership-card-giveaway',
                Route::getRoutes()->getByName($routeName)->gatherMiddleware(),
            );
        }
    }

    public function test_recipient_lookup_normalizes_email_and_reports_unknown_privileged_and_ambiguous_addresses(): void
    {
        $admin = $this->user('admin');
        $customer = $this->user('user', 'gift-target@example.test');
        $this->user('staff', 'staff-recipient@example.test');
        $this->user('owner', 'owner-recipient@example.test');
        $this->user('user', 'Ambiguous-Recipient@example.test');
        $this->user('user', 'ambiguous-recipient@example.test');
        $plan = $this->plan();

        $response = $this->preview(
            $admin,
            $plan,
            'selected',
            "  GIFT-TARGET@EXAMPLE.TEST \n unknown-recipient@example.test, STAFF-RECIPIENT@EXAMPLE.TEST, {$admin->email}, OWNER-RECIPIENT@EXAMPLE.TEST, ambiguous-recipient@example.test",
        )->assertOk();

        $this->assertSame(6, $response->json('recipient_count'));
        $this->assertSame([
            'unknown_email' => 1,
            'not_customer' => 3,
            'ambiguous_email' => 1,
        ], $response->json('preflight_skipped'));

        $result = $this->give($admin, $plan, $response->json('confirmation_token'))
            ->assertOk()
            ->assertJsonPath('given', 1)
            ->assertJsonPath('skipped', 5)
            ->assertJsonPath('skip_reasons.unknown_email', 1)
            ->assertJsonPath('skip_reasons.not_customer', 3)
            ->assertJsonPath('skip_reasons.ambiguous_email', 1);

        $this->assertDatabaseHas('memberships', [
            'user_id' => $customer->user_id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
        ]);
        $this->assertSame(1, $result->json('given'));

        $this->preview($admin, $plan, 'selected', 'not-a-customer')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('recipients');
    }

    public function test_customer_suggestions_are_private_limited_escaped_and_protected_in_both_route_lanes(): void
    {
        $admin = $this->user('admin', 'lookup-admin@example.test');
        $owner = $this->user('owner', 'lookup-owner@example.test');
        $staff = $this->user('staff', 'lookup-staff@example.test');
        $customer = $this->user('user', 'lookup-customer@example.test');
        $customer->update(['name' => 'Lookup Match Customer']);
        for ($index = 0; $index < 10; $index++) {
            $this->user('user', "lookup-{$index}@example.test");
        }
        $literalMatch = $this->user('user', 'wildcard-literal@example.test');
        $literalMatch->update(['name' => 'literal%_pair']);
        $wildcardLookalike = $this->user('user', 'wildcard-lookalike@example.test');
        $wildcardLookalike->update(['name' => 'literalXXpair']);

        $adminSuggestionsRoute = route('admin.memberships.giveaway.suggestions');
        $ownerSuggestionsRoute = route('owner.memberships.giveaway.suggestions');
        $adminResponse = $this->signIn($admin)->postJson($adminSuggestionsRoute, ['term' => 'LOOKUP'])
            ->assertOk()
            ->assertJsonCount(8, 'suggestions');
        $ownerResponse = $this->signIn($owner)->postJson($ownerSuggestionsRoute, ['term' => 'LOOKUP'])
            ->assertOk()
            ->assertJsonCount(8, 'suggestions');
        $this->assertStringContainsString('no-store', $adminResponse->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $ownerResponse->headers->get('Cache-Control'));

        foreach (array_merge($adminResponse->json('suggestions'), $ownerResponse->json('suggestions')) as $suggestion) {
            $this->assertSame(['name', 'email'], array_keys($suggestion));
            $this->assertStringNotContainsString('admin@example.test', $suggestion['email']);
            $this->assertStringNotContainsString('owner@example.test', $suggestion['email']);
            $this->assertStringNotContainsString('staff@example.test', $suggestion['email']);
        }

        $this->signIn($admin)
            ->postJson($adminSuggestionsRoute, ['term' => 'L'])
            ->assertOk()
            ->assertJsonPath('suggestions', []);
        $this->signIn($admin)
            ->postJson($adminSuggestionsRoute, ['term' => '%_'])
            ->assertOk()
            ->assertJsonCount(1, 'suggestions')
            ->assertJsonPath('suggestions.0.email', $literalMatch->email);
        $this->assertNotSame($literalMatch->email, $wildcardLookalike->email);

        foreach ([$staff, $this->user()] as $unauthorized) {
            foreach ([$adminSuggestionsRoute, $ownerSuggestionsRoute] as $url) {
                $response = $this->signIn($unauthorized)->postJson($url, ['term' => 'lookup']);
                $this->assertContains($response->getStatusCode(), [302, 401, 403, 404]);
            }
        }
        foreach ([$adminSuggestionsRoute, $ownerSuggestionsRoute] as $url) {
            $response = $this->postJson($url, ['term' => 'lookup']);
            $this->assertContains($response->getStatusCode(), [302, 401, 403]);
        }

        foreach ([
            'admin.memberships.giveaway.suggestions',
            'owner.memberships.giveaway.suggestions',
        ] as $routeName) {
            $middleware = Route::getRoutes()->getByName($routeName)->gatherMiddleware();
            $this->assertContains('admin.mfa', $middleware);
            $this->assertContains('throttle:30,1,membership-card-giveaway-suggestions', $middleware);
        }
    }

    public function test_email_array_ignores_blank_rows_and_deduplicates_case_insensitively(): void
    {
        $admin = $this->user('admin');
        $customer = $this->user('user', 'array-target@example.test');
        $plan = $this->plan();

        $preview = $this->preview($admin, $plan, 'selected', [
            '',
            '  ',
            'ARRAY-TARGET@EXAMPLE.TEST',
            $customer->email,
        ])->assertOk();

        $this->assertSame(1, $preview->json('recipient_count'));
        $this->give($admin, $plan, $preview->json('confirmation_token'))
            ->assertOk()
            ->assertJsonPath('given', 1);
        $this->assertDatabaseCount('memberships', 1);
    }

    public function test_give_button_is_available_for_active_inactive_and_valid_today_plans_but_not_expired_plans(): void
    {
        $admin = $this->user('admin');
        $customer = $this->user();
        $today = CarbonImmutable::now('Asia/Manila')->toDateString();
        $activePlan = $this->plan(['name' => 'Visible Active Card']);
        $inactivePlan = $this->plan(['name' => 'Visible Inactive Card', 'status' => 'inactive']);
        $todayPlan = $this->plan(['name' => 'Valid Through Today Card', 'expiry_date' => $today]);
        $expiredPlan = $this->plan([
            'name' => 'Expired Card',
            'expiry_date' => CarbonImmutable::parse($today, 'Asia/Manila')->subDay()->toDateString(),
        ]);

        $page = $this->signIn($admin)->get(route('admin.memberships.index'))->assertOk();
        foreach ([$activePlan, $inactivePlan, $todayPlan] as $availablePlan) {
            $page->assertSee('data-card-name="'.$availablePlan->name.'"', false);
        }
        $page->assertDontSee('data-card-name="'.$expiredPlan->name.'"', false);

        $this->preview($admin, $todayPlan, 'selected', [$customer->email])->assertOk();
        $this->preview($admin, $expiredPlan, 'selected', [$customer->email])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expires_at');

        $lateNight = CarbonImmutable::parse($today.' 23:59:00', 'Asia/Manila');
        Carbon::setTestNow($lateNight);
        $lastMinutePreview = $this->preview($admin, $todayPlan, 'selected', [$customer->email])->assertOk();
        Carbon::setTestNow($lateNight->addMinutes(2));
        $this->give($admin, $todayPlan, $lastMinutePreview->json('confirmation_token'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expires_at');
        $this->assertDatabaseCount('memberships', 0);
    }

    public function test_all_customers_counts_only_customer_accounts_and_caps_every_mode_at_one_hundred(): void
    {
        $admin = $this->user('admin');
        $customerOne = $this->user();
        $customerTwo = $this->user();
        $this->user('staff');
        $this->user('owner');
        $plan = $this->plan();

        $allPreview = $this->preview($admin, $plan, 'all')->assertOk();
        $this->assertSame(2, $allPreview->json('recipient_count'));
        $this->give($admin, $plan, $allPreview->json('confirmation_token'))
            ->assertOk()
            ->assertJsonPath('given', 2);
        $this->assertDatabaseHas('memberships', ['user_id' => $customerOne->user_id, 'membership_plan_id' => $plan->id]);
        $this->assertDatabaseHas('memberships', ['user_id' => $customerTwo->user_id, 'membership_plan_id' => $plan->id]);

        $this->assertStringContainsString('${data.recipient_count} customers', file_get_contents(public_path('js/admin/memberships.js')));

        $capAdmin = $this->user('admin');
        $addresses = [];
        for ($index = 0; $index < 101; $index++) {
            $addresses[] = $this->user()->email;
        }
        $capPlan = $this->plan();

        $this->preview($capAdmin, $capPlan, 'selected', $addresses)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('emails');
        $this->preview($capAdmin, $capPlan, 'all')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('recipients');
    }

    public function test_confirmation_token_is_bound_short_lived_and_idempotent(): void
    {
        $admin = $this->user('admin');
        $otherAdmin = $this->user('admin');
        $customer = $this->user();
        $plan = $this->plan();
        $otherPlan = $this->plan();

        $preview = $this->preview($admin, $plan, 'selected', $customer->email)->assertOk();
        $token = $preview->json('confirmation_token');

        $this->give($otherAdmin, $plan, $token)->assertUnprocessable();
        $this->give($admin, $otherPlan, $token)->assertUnprocessable();

        $this->give($admin, $plan, $token)
            ->assertOk()
            ->assertJsonPath('given', 1)
            ->assertJsonPath('idempotent', false);
        $otherCustomer = $this->user();
        $this->postJson($this->giveUrl($admin, $plan), [
            'confirmation_token' => $token,
            'emails' => [$otherCustomer->email],
        ])->assertOk()->assertJsonPath('given', 1);
        $this->assertDatabaseMissing('memberships', [
            'user_id' => $otherCustomer->user_id,
            'membership_plan_id' => $plan->id,
        ]);
        $this->give($admin, $plan, $token)
            ->assertOk()
            ->assertJsonPath('given', 1)
            ->assertJsonPath('idempotent', true);
        $this->assertDatabaseCount('memberships', 1);
        $this->assertDatabaseCount('membership_giveaway_batches', 1);
    }

    public function test_confirmation_token_expires_after_ten_minutes(): void
    {
        $admin = $this->user('admin');
        $customer = $this->user();
        $plan = $this->plan();
        $time = CarbonImmutable::now();
        Carbon::setTestNow($time);
        $expiredPreview = $this->preview($admin, $plan, 'selected', $customer->email)->assertOk();
        Carbon::setTestNow($time->addMinutes(11));
        $this->give($admin, $plan, $expiredPreview->json('confirmation_token'))->assertUnprocessable();
        Carbon::setTestNow();
    }

    public function test_plan_terms_calculate_fixed_and_duration_expiry_and_reject_a_later_date(): void
    {
        $admin = $this->user('admin');
        $customer = $this->user();
        $today = CarbonImmutable::now('Asia/Manila')->startOfDay();
        $plan = $this->plan(['expiry_date' => $today->addDays(20)->toDateString()]);
        $earlierExpiry = $today->addDays(10)->toDateString();

        $preview = $this->preview($admin, $plan, 'selected', $customer->email, $earlierExpiry)->assertOk();
        $this->assertSame($earlierExpiry, $preview->json('expires_at'));
        $this->give($admin, $plan, $preview->json('confirmation_token'))->assertOk();

        $membership = Membership::query()->where('user_id', $customer->user_id)->firstOrFail();
        $this->assertSame($today->toDateString(), $membership->start_date->toDateString());
        $this->assertSame($earlierExpiry, $membership->expiry_date->toDateString());
        $giveaway = MembershipGiveaway::query()->where('membership_id', $membership->id)->firstOrFail();
        $this->assertSame($earlierExpiry, $giveaway->expires_at->toDateString());
        $this->assertSame('active', $giveaway->status);

        $this->preview($admin, $plan, 'selected', $this->user()->email, $today->addDays(21)->toDateString())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expires_at');

        $durationCustomer = $this->user();
        $durationPlan = $this->plan(['duration_days' => 12]);
        $durationPreview = $this->preview($admin, $durationPlan, 'selected', $durationCustomer->email)->assertOk();
        $this->assertSame($today->addDays(12)->toDateString(), $durationPreview->json('expires_at'));
    }

    public function test_any_active_card_and_pending_purchase_are_skipped_and_expired_cards_allow_regifting(): void
    {
        $admin = $this->user('admin');
        $activeCardCustomer = $this->user();
        $pendingPurchaseCustomer = $this->user();
        $removedCardCustomer = $this->user();
        $newCustomer = $this->user();
        $plan = $this->plan();
        $otherPlan = $this->plan();

        $oldCard = Membership::query()->create([
            'user_id' => $activeCardCustomer->user_id,
            'membership_plan_id' => $otherPlan->id,
            'start_date' => now('Asia/Manila')->toDateString(),
            'expiry_date' => now('Asia/Manila')->addDays(5)->toDateString(),
            'status' => 'active',
        ]);
        Membership::query()->create([
            'user_id' => $removedCardCustomer->user_id,
            'membership_plan_id' => $plan->id,
            'start_date' => now('Asia/Manila')->toDateString(),
            'expiry_date' => now('Asia/Manila')->addDays(5)->toDateString(),
            'status' => 'removed',
        ]);
        $this->pendingPurchase($pendingPurchaseCustomer, $plan);

        $preview = $this->preview(
            $admin,
            $plan,
            'selected',
            implode(',', [
                $activeCardCustomer->email,
                $pendingPurchaseCustomer->email,
                $removedCardCustomer->email,
                $newCustomer->email,
            ]),
        )->assertOk();
        $this->give($admin, $plan, $preview->json('confirmation_token'))
            ->assertOk()
            ->assertJsonPath('given', 2)
            ->assertJsonPath('skipped', 2)
            ->assertJsonPath('skip_reasons.already_active_card', 1)
            ->assertJsonPath('skip_reasons.pending_purchase', 1);
        $this->assertSame(2, Membership::query()->where('user_id', $removedCardCustomer->user_id)->count());

        $oldCard->update(['expiry_date' => now('Asia/Manila')->subDay()->toDateString()]);
        $regiftPreview = $this->preview($admin, $plan, 'selected', $activeCardCustomer->email)->assertOk();
        $this->give($admin, $plan, $regiftPreview->json('confirmation_token'))
            ->assertOk()
            ->assertJsonPath('given', 1);
        $this->assertSame(2, Membership::query()->where('user_id', $activeCardCustomer->user_id)->count());
    }

    public function test_gifted_card_discounts_booking_and_profileless_recipient_can_see_it(): void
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

        $admin = $this->user('admin');
        $customer = $this->user();
        $plan = $this->plan(['status' => 'inactive']);
        $preview = $this->preview($admin, $plan, 'selected', $customer->email)->assertOk();
        $this->give($admin, $plan, $preview->json('confirmation_token'))->assertOk();

        $membershipPage = $this->signIn($customer)
            ->get(route('user.membership'))
            ->assertOk()
            ->assertSee('Your gifted membership card')
            ->assertSee('Complete your member profile')
            ->assertSee('Gifted card')
            ->assertSee($plan->name)
            ->assertSee('data:image/svg+xml;base64,', false);

        $this->assertStringNotContainsString($admin->email, $membershipPage->getContent());
        $this->assertDatabaseMissing('membership_profiles', ['user_id' => $customer->user_id]);

        $switchAdmin = $this->user('admin');
        $switchPlan = $this->plan(['name' => 'Admin-only switch card']);
        Membership::query()->create([
            'user_id' => $switchAdmin->user_id,
            'membership_plan_id' => $switchPlan->id,
            'start_date' => now('Asia/Manila')->toDateString(),
            'expiry_date' => now('Asia/Manila')->addDays(10)->toDateString(),
            'status' => 'active',
        ]);
        $guard = config('auth.multi_guard') ? 'admin' : null;
        $this->actingAs($switchAdmin, $guard)->withSession([
            GuardSessionState::key('access_version_user_id', $guard) => $switchAdmin->user_id,
            GuardSessionState::key('access_version', $guard) => (int) $switchAdmin->access_version,
            GuardSessionState::key('mfa_passed_at', $guard) => now()->timestamp,
            GuardSessionState::key('mfa_passed_user_id', $guard) => $switchAdmin->user_id,
            GuardSessionState::key('view_as', $guard) => 'customer',
        ])->get(route('user.membership'))
            ->assertOk()
            ->assertDontSee('Admin-only switch card')
            ->assertDontSee('data-active-card-open', false);

        $court = Court::query()->create([
            'name' => 'Gifted Card Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 500,
            'status' => 'active',
        ]);
        $date = now('Asia/Manila')->addDay()->toDateString();
        $bookingResponse = $this->postJson(route('book.store'), [
            'court_id' => $court->id,
            'date' => $date,
            'slots' => [$date.' 09:00'],
            'payment_method' => 'qrph',
            'contact_number' => $customer->phone_number,
            'use_credit' => false,
            'idempotency_token' => str_repeat('g', 32),
        ])->assertOk();

        $this->assertSame(425.0, (float) $bookingResponse->json('bookings.0.amount'));
    }

    public function test_activity_notifications_and_queued_email_are_created_without_recipient_emails_in_logs(): void
    {
        Queue::fake();
        $admin = $this->user('admin');
        $customerOne = $this->user();
        $customerTwo = $this->user();
        $plan = $this->plan();

        $preview = $this->preview(
            $admin,
            $plan,
            'selected',
            $customerOne->email."\n".$customerTwo->email,
        )->assertOk();
        $this->give($admin, $plan, $preview->json('confirmation_token'))
            ->assertOk()
            ->assertJsonPath('given', 2);

        $batch = MembershipGiveawayBatch::query()->firstOrFail();
        $this->assertSame($admin->user_id, $batch->given_by_user_id);
        $this->assertSame(2, $batch->given_count);
        $this->assertSame(0, $batch->skipped_count);
        $this->assertDatabaseCount('membership_giveaways', 2);
        $this->assertDatabaseCount('notifications', 2);
        $this->assertSame(2, Notification::query()->where('type', Notification::TYPE_MEMBERSHIP_GIVEAWAY)->count());
        Queue::assertPushed(SendMembershipCardGiveawayEmail::class, 2);

        $this->assertSame(2, ActivityLog::query()->where('action', 'membership.giveaway')->count());
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'membership.giveaway_batch',
            'subject_id' => (string) $batch->id,
        ]);

        foreach ([$customerOne, $customerTwo] as $recipient) {
            $log = ActivityLog::query()
                ->where('action', 'membership.giveaway')
                ->where('subject_id', (string) $recipient->user_id)
                ->firstOrFail();
            $this->assertSame($admin->user_id, $log->user_id);
            $this->assertStringNotContainsString($recipient->email, $log->description);
            $this->assertStringNotContainsString($recipient->email, json_encode($log->properties));
            $giveaway = MembershipGiveaway::query()->where('recipient_user_id', $recipient->user_id)->firstOrFail();
            $this->assertSame($batch->id, $giveaway->batch_id);
        }

        $this->assertStringNotContainsString($customerOne->email, json_encode($batch->toArray()));
    }

    public function test_coupon_plans_are_not_offered_or_accepted_for_giveaways(): void
    {
        $admin = $this->user('admin');
        $coupon = $this->plan(['type' => 'coupon', 'name' => 'Coupon Not Giftable']);

        $this->signIn($admin)
            ->get(route('admin.memberships.index'))
            ->assertOk()
            ->assertDontSee('Give Coupon Not Giftable membership card');

        $this->preview($admin, $coupon, 'all')->assertNotFound();
    }

    public function test_failed_brevo_delivery_does_not_remove_the_gifted_card(): void
    {
        $admin = $this->user('admin');
        $recipient = $this->user();
        $plan = $this->plan();
        $preview = $this->preview($admin, $plan, 'selected', $recipient->email)->assertOk();
        $this->give($admin, $plan, $preview->json('confirmation_token'))->assertOk();

        config(['services.brevo.key' => 'test-key']);
        Http::fake([
            'https://api.brevo.com/v3/smtp/email' => Http::response(['message' => 'unavailable'], 500),
        ]);
        $giveaway = MembershipGiveaway::query()->where('recipient_user_id', $recipient->user_id)->firstOrFail();
        $job = new SendMembershipCardGiveawayEmail(
            $recipient->email,
            $recipient->name,
            $plan->name,
            $giveaway->expires_at->toDateString(),
            $giveaway->id,
        );

        try {
            $job->handle();
            $this->fail('A failed Brevo response should be surfaced to the queue worker.');
        } catch (RuntimeException $exception) {
            $this->assertDatabaseHas('memberships', ['id' => $giveaway->membership_id]);
            Log::spy();
            $job->failed($exception);
            Log::shouldHaveReceived('error')->once();
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }
}
