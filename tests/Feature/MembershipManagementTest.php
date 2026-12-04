<?php

namespace Tests\Feature;

use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class MembershipManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['coupons.enabled' => true]);
    }

    private function user(string $role): User
    {
        static $sequence = 0;
        $sequence++;

        return User::create([
            'username' => "membership-{$role}-{$sequence}",
            'name' => ucfirst($role).' Membership User',
            'email' => "membership-{$role}-{$sequence}@example.test",
            'password' => 'password',
            'role' => $role,
        ]);
    }

    private function signIn(User $user): self
    {
        return $this->actingAs($user)->withSession([
            'access_version_user_id' => $user->user_id,
            'access_version' => 1,
            'mfa_passed_at' => now()->timestamp,
            'mfa_passed_user_id' => $user->user_id,
        ]);
    }

    private function validPlan(string $title = 'Weekend Membership', string $type = 'coupon'): array
    {
        return [
            'title' => $title,
            'type' => $type,
            'description' => 'A membership plan for weekend play.',
            'price' => '1250.00',
            'discount_type' => 'percentage',
            'discount_value' => '15',
            'players' => '4',
            'expiry_date' => $type === 'coupon' ? now()->addMonth()->toDateString() : '',
            'status' => 'active',
        ];
    }

    private function assertBlocked(TestResponse $response): void
    {
        $this->assertContains($response->getStatusCode(), [302, 401, 403, 404]);
    }

    private function assertMembershipCardExpiryStatus(
        TestResponse $response,
        string $title,
        string $status
    ): void {
        $card = $this->membershipCardMarkup($response, $title);
        $this->assertStringContainsString('data-expiry-status="'.$status.'"', $card);
        $this->assertStringContainsString('membership-status-dot--'.$status, $card);
        $labels = [
            'active' => 'Active',
            'expiring-soon' => 'Expiring soon',
            'expired' => 'Expired',
        ];
        $this->assertStringContainsString('data-status-label="'.$labels[$status].'"', $card);
        $this->assertStringContainsString('role="img"', $card);
        $this->assertStringContainsString('aria-label="'.$labels[$status].'"', $card);
        $this->assertStringContainsString('title="'.$labels[$status].'"', $card);
    }

    private function membershipCardMarkup(TestResponse $response, string $title): string
    {
        $content = $response->getContent();
        $titlePosition = strpos($content, '<h2 class="membership-card-title">'.e($title).'</h2>');
        $this->assertNotFalse($titlePosition, "Membership card for {$title} was not rendered.");

        $cardStart = strrpos(substr($content, 0, $titlePosition), '<article');
        $cardEnd = strpos($content, '</article>', $titlePosition);
        $this->assertNotFalse($cardStart);
        $this->assertNotFalse($cardEnd);

        return substr($content, $cardStart, $cardEnd - $cardStart);
    }

    private function assertMembershipModalIsClosedAndAssetsAreIncluded(
        TestResponse $response,
        string $baseStylesheet
    ): void {
        $response
            ->assertSee(asset($baseStylesheet).'?v='.filemtime(public_path($baseStylesheet)), false)
            ->assertSee(
                asset('css/admin/memberships.css').'?v='.filemtime(public_path('css/admin/memberships.css')),
                false
            )
            ->assertSee(
                asset('js/admin/memberships.js').'?v='.filemtime(public_path('js/admin/memberships.js')),
                false
            )
            ->assertSee('id="membershipSummaryModal"', false)
            ->assertSee('id="membershipSummaryQr"', false)
            ->assertSee('id="membershipDetailsModal"', false)
            ->assertSee('id="membershipDetailsStatusDot"', false)
            ->assertSee('id="membershipDetailsQr"', false)
            ->assertSee('id="membershipDetailsMembers"', false)
            ->assertDontSee('<table', false)
            ->assertSee('Summary')
            ->assertSee('id="membershipSummaryExpiry">No expiry</dd>', false)
            ->assertSee('Date created')
            ->assertDontSee('<h2 id="membershipsHeading">Memberships</h2>', false);

        $this->assertMatchesRegularExpression(
            '/<div\b(?=[^>]*\bid="membershipModal")(?=[^>]*\baria-hidden="true")(?=[^>]*\shidden(?:\s|>))[^>]*>/',
            $response->getContent()
        );
        $this->assertMatchesRegularExpression(
            '/<div\b(?=[^>]*\bid="membershipSummaryModal")(?=[^>]*\baria-hidden="true")(?=[^>]*\shidden(?:\s|>))[^>]*>/',
            $response->getContent()
        );
    }

    public function test_admin_and_owner_can_view_and_create_membership_plans(): void
    {
        $admin = $this->user('admin');
        $adminPage = $this->signIn($admin)
            ->get(route('admin.memberships.index'))
            ->assertOk()
            ->assertSee('Memberships')
            ->assertSee('Add membership')
            ->assertSee('id="membershipFiltersToggle"', false)
            ->assertSee('aria-expanded="false"', false)
            ->assertSee('id="membershipSort"', false)
            ->assertSee('id="membershipFilterType"', false)
            ->assertSee('id="membershipFilterStatus"', false)
            ->assertSee('id="membershipFilterTitle"', false)
            ->assertSee('Create Coupon and Card plans.')
            ->assertSee('membershipModal')
            ->assertSee('role="dialog" aria-modal="true"', false)
            ->assertSee(route('admin.memberships.index'));
        $adminPage->assertSee('href="'.route('admin.memberships.index').'"', false);
        $this->assertMembershipModalIsClosedAndAssetsAreIncluded(
            $adminPage,
            'css/shared/dashboard-base.css'
        );

        $this->post(route('admin.memberships.store'), $this->validPlan('Admin Plan'))
            ->assertRedirect(route('admin.memberships.index'))
            ->assertSessionHas('success', 'Membership plan created.');

        $adminPlan = MembershipPlan::query()->where('name', 'Admin Plan')->firstOrFail();
        $this->assertSame('0.00', $adminPlan->price);
        $this->assertSame('coupon', $adminPlan->type);
        $this->assertSame('percentage', $adminPlan->discount_type);
        $this->assertSame('15.00', $adminPlan->discount_value);
        $this->assertSame(15, $adminPlan->discount_percent);
        $this->assertSame(4, $adminPlan->players);

        $adminCards = $this->get(route('admin.memberships.index'))
            ->assertOk()
            ->assertSee('membership-card--coupon', false)
            ->assertSee('class="membership-card-qr"', false)
            ->assertSee('data:image/svg+xml;base64,', false)
            ->assertSee('id="membershipFilterResultsCount" aria-live="polite"', false)
            ->assertSee('Admin Plan')
            ->assertSee('15% off')
            ->assertSee($adminPlan->expiry_date->format('M j, Y'));
        $adminCard = $this->membershipCardMarkup($adminCards, 'Admin Plan');
        $this->assertStringNotContainsString('role="button"', $adminCard);
        $this->assertStringNotContainsString('tabindex="0"', $adminCard);
        $this->assertStringNotContainsString('₱1,250.00', $adminCard);
        $this->assertStringContainsString('data-type="coupon"', $adminCard);
        $this->assertStringContainsString('data-name="Admin Plan"', $adminCard);
        $this->assertStringContainsString('data-status="active"', $adminCard);
        $this->assertStringContainsString('data-discount-type="percentage"', $adminCard);
        $this->assertStringContainsString('data-expiry-date="'.$adminPlan->expiry_date->toDateString().'"', $adminCard);
        $this->assertMatchesRegularExpression(
            '/\bdata-created="\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}"/',
            $adminCard,
        );
        $this->assertStringContainsString('membership-card-details-trigger', $adminCard);
        $this->assertStringNotContainsString('membership-card-members', $adminCard);
        $this->assertStringNotContainsString('membership-status-badge', $adminCard);
        $this->assertStringNotContainsString('membership-type-badge', $adminCard);
        $adminCards->assertSee('membershipDetailsReactivate', false)
            ->assertSee('membershipDetailsDeactivateForm', false)
            ->assertSee('membershipDetailsEdit', false);
        $adminCards->assertDontSee('<table', false);

        $owner = $this->user('owner');
        $ownerPage = $this->signIn($owner)
            ->get(route('owner.memberships.index'))
            ->assertOk()
            ->assertSee('Memberships')
            ->assertSee('Add membership')
            ->assertSee('id="membershipFiltersToggle"', false)
            ->assertSee('id="membershipSort"', false)
            ->assertSee('id="membershipFilterType"', false)
            ->assertSee('id="membershipFilterStatus"', false)
            ->assertSee('id="membershipFilterTitle"', false)
            ->assertSee('Create Coupon and Card plans.')
            ->assertSee('href="'.route('owner.memberships.index').'"', false);
        $this->assertMembershipModalIsClosedAndAssetsAreIncluded(
            $ownerPage,
            'css/owner/owner-base.css'
        );

        $this->post(route('owner.memberships.store'), $this->validPlan('Owner Plan'))
            ->assertRedirect(route('owner.memberships.index'))
            ->assertSessionHas('success', 'Membership plan created.');

        $ownerPlan = MembershipPlan::query()->where('name', 'Owner Plan')->firstOrFail();
        $ownerPage->assertSee('Admin Plan');
        $this->assertSame('Owner Plan', $ownerPlan->name);

        $ownerCards = $this->get(route('owner.memberships.index'))
            ->assertOk()
            ->assertSee('membership-card--coupon', false)
            ->assertSee('class="membership-card-qr"', false)
            ->assertSee('data:image/svg+xml;base64,', false)
            ->assertSee('id="membershipFilterResultsCount" aria-live="polite"', false)
            ->assertSee('id="membershipFiltersToggle"', false)
            ->assertSee('id="membershipSort"', false)
            ->assertSee('id="membershipFilterType"', false)
            ->assertSee('id="membershipFilterStatus"', false)
            ->assertSee('id="membershipFilterTitle"', false)
            ->assertSee('Owner Plan')
            ->assertSee('15% off')
            ->assertSee($ownerPlan->expiry_date->format('M j, Y'))
            ->assertDontSee('<table', false);
        $ownerCard = $this->membershipCardMarkup(
            $ownerCards,
            'Owner Plan',
        );
        $this->assertStringContainsString('data-type="coupon"', $ownerCard);
        $this->assertStringContainsString('data-name="Owner Plan"', $ownerCard);
        $this->assertStringContainsString('data-status="active"', $ownerCard);
    }

    public function test_staff_and_customers_cannot_view_or_create_membership_plans(): void
    {
        foreach (['staff', 'user'] as $role) {
            $user = $this->user($role);
            $this->assertBlocked($this->signIn($user)->get(route('admin.memberships.index')));
            $this->assertBlocked($this->get(route('owner.memberships.index')));
            $this->assertBlocked($this->post(route('admin.memberships.store'), $this->validPlan()));
            $this->assertBlocked($this->post(route('owner.memberships.store'), $this->validPlan()));
            $this->assertBlocked($this->postJson(route('admin.memberships.summary'), $this->validPlan()));
            $this->assertBlocked($this->postJson(route('owner.memberships.summary'), $this->validPlan()));
        }

        $staffPage = $this->signIn($this->user('staff'))->get('/staff/profile')->assertOk();
        $staffPage->assertDontSee('href="'.route('admin.memberships.index').'"', false)
            ->assertDontSee('href="'.route('owner.memberships.index').'"', false);

        $customerPage = $this->signIn($this->user('user'))->get('/profile')->assertOk();
        $customerPage->assertDontSee('href="'.route('admin.memberships.index').'"', false)
            ->assertDontSee('href="'.route('owner.memberships.index').'"', false);
    }

    public function test_membership_validation_rejects_invalid_plan_fields(): void
    {
        $invalidPlans = [
            [['discount_type' => 'percentage', 'discount_value' => '101'], ['discount_value']],
            [['expiry_date' => now('Asia/Manila')->subDay()->toDateString()], ['expiry_date']],
            [['type' => 'card', 'players' => ''], ['players']],
            [['type' => 'card', 'players' => 'four'], ['players']],
            [['type' => 'unknown'], ['type']],
            [['title' => ''], ['title']],
            [['type' => 'card', 'price' => ''], ['price']],
            [['discount_type' => 'fixed', 'discount_value' => '0'], ['discount_value']],
        ];

        foreach ($invalidPlans as [$overrides, $expectedErrors]) {
            $admin = $this->user('admin');
            $response = $this->signIn($admin)
                ->from(route('admin.memberships.index'))
                ->post(route('admin.memberships.store'), array_merge($this->validPlan(), $overrides));

            $response->assertRedirect(route('admin.memberships.index'));
            foreach ($expectedErrors as $field) {
                $response->assertSessionHasErrors($field);
            }

            $errorPage = $this->get(route('admin.memberships.index'))->assertOk();
            $errorPage
                ->assertSee('class="modal-overlay memberships-modal open"', false)
                ->assertSee('aria-hidden="false"', false)
                ->assertSee('role="alert"', false);
        }

        $this->assertSame(0, MembershipPlan::query()->count());
    }

    public function test_card_expiry_is_optional_and_coupon_member_limit_is_optional(): void
    {
        $plan = $this->validPlan('No Expiry Plan', 'card');
        unset($plan['expiry_date']);

        $this->signIn($this->user('admin'))
            ->post(route('admin.memberships.store'), $plan)
            ->assertRedirect(route('admin.memberships.index'))
            ->assertSessionHas('success', 'Membership plan created.');

        $membership = MembershipPlan::query()->where('name', 'No Expiry Plan')->firstOrFail();
        $this->assertNull($membership->expiry_date);

        $this->get(route('admin.memberships.index'))
            ->assertOk()
            ->assertSee('membership-card--card', false)
            ->assertSee('No expiry')
            ->assertSee('No members yet');

        $coupon = $this->validPlan('Coupon Without Limit');
        unset($coupon['players']);
        $this->post(route('admin.memberships.store'), $coupon)
            ->assertRedirect(route('admin.memberships.index'));
        $couponPlan = MembershipPlan::query()->where('name', 'Coupon Without Limit')->firstOrFail();
        $this->assertSame(1, $couponPlan->players);
    }

    public function test_coupon_expiry_is_optional_and_accepts_today_but_rejects_yesterday(): void
    {
        $admin = $this->user('admin');
        $permanentPlanData = $this->validPlan('Permanent Coupon');
        unset($permanentPlanData['expiry_date']);

        $this->signIn($admin)
            ->post(route('admin.memberships.store'), $permanentPlanData)
            ->assertRedirect(route('admin.memberships.index'))
            ->assertSessionHas('success', 'Membership plan created.');

        $permanentPlan = MembershipPlan::query()
            ->where('name', 'Permanent Coupon')
            ->firstOrFail();
        $this->assertNull($permanentPlan->expiry_date);

        $editData = $this->validPlan('Edited Permanent Coupon');
        unset($editData['expiry_date']);
        $this->put(route('admin.memberships.update', $permanentPlan), $editData)
            ->assertRedirect(route('admin.memberships.index'))
            ->assertSessionHas('success', 'Membership plan updated.');
        $this->assertSame('Edited Permanent Coupon', $permanentPlan->fresh()->name);
        $this->assertNull($permanentPlan->fresh()->expiry_date);

        $todayData = $this->validPlan('Coupon Expiring Today');
        $todayData['expiry_date'] = now('Asia/Manila')->toDateString();
        $this->post(route('admin.memberships.store'), $todayData)
            ->assertRedirect(route('admin.memberships.index'))
            ->assertSessionHas('success', 'Membership plan created.');
        $this->assertSame(
            now('Asia/Manila')->toDateString(),
            MembershipPlan::query()->where('name', 'Coupon Expiring Today')->firstOrFail()->expiry_date->toDateString(),
        );

        $yesterdayData = $this->validPlan('Expired Coupon Date');
        $yesterdayData['expiry_date'] = now('Asia/Manila')->subDay()->toDateString();
        $this->from(route('admin.memberships.index'))
            ->post(route('admin.memberships.store'), $yesterdayData)
            ->assertRedirect(route('admin.memberships.index'))
            ->assertSessionHasErrors('expiry_date');
    }

    public function test_membership_cards_show_expiry_statuses_in_the_app_timezone(): void
    {
        $timezone = 'Asia/Manila';
        config(['app.timezone' => $timezone]);
        $this->travelTo(Carbon::parse('2026-11-27 00:30:00', $timezone));
        $today = now($timezone)->startOfDay();
        $plans = [
            ['No expiry status', null, 'active'],
            ['Far future status', $today->copy()->addYear()->toDateString(), 'active'],
            ['Seven days status', $today->copy()->addDays(7)->toDateString(), 'expiring-soon'],
            ['One day status', $today->copy()->addDay()->toDateString(), 'expiring-soon'],
            ['Today status', $today->toDateString(), 'expiring-soon'],
            ['Past status', $today->copy()->subDay()->toDateString(), 'expired'],
        ];

        foreach ($plans as [$title, $expiryDate]) {
            MembershipPlan::create([
                'name' => $title,
                'type' => null,
                'description' => 'Expiry status test plan.',
                'price' => '1250.00',
                'discount_type' => 'percentage',
                'discount_value' => '15.00',
                'players' => 4,
                'expiry_date' => $expiryDate,
            ]);
        }

        $response = $this->signIn($this->user('admin'))
            ->get(route('admin.memberships.index'))
            ->assertOk();

        foreach ($plans as [$title, $expiryDate, $status]) {
            $this->assertMembershipCardExpiryStatus($response, $title, $status);
        }
    }

    public function test_admin_and_owner_can_prepare_a_receipt_summary_without_saving(): void
    {
        foreach ([
            ['admin', 'admin.memberships.summary', 'admin.memberships.store', 'admin.memberships.index'],
            ['owner', 'owner.memberships.summary', 'owner.memberships.store', 'owner.memberships.index'],
        ] as [$role, $summaryRoute, $storeRoute, $indexRoute]) {
            $plan = $this->validPlan(ucfirst($role).' Receipt Plan', 'card');
            unset($plan['expiry_date']);
            $existingPlanCount = MembershipPlan::query()->count();

            $response = $this->signIn($this->user($role))
                ->postJson(route($summaryRoute), $plan)
                ->assertOk()
                ->assertJsonPath('membership.title', ucfirst($role).' Receipt Plan')
                ->assertJsonPath('membership.description', $plan['description'])
                ->assertJsonPath('membership.type', 'card')
                ->assertJsonPath('membership.price', '1250.00')
                ->assertJsonPath('membership.discount_type', 'percentage')
                ->assertJsonPath('membership.discount_value', '15.00')
                ->assertJsonPath('membership.players', 4)
                ->assertJsonPath('membership.expiry_date', null)
                ->assertJsonPath('membership.created_at', now()->format('M j, Y'));

            $this->assertStringContainsString('<svg', $response->json('qr_svg'));
            $this->assertSame($existingPlanCount, MembershipPlan::query()->count());

            $this->post(route($storeRoute), $plan)
                ->assertRedirect(route($indexRoute));
            $cardResponse = $this->get(route($indexRoute))->assertOk();
            $this->assertSame(1, preg_match(
                '/<img\s+src="data:image\/svg\+xml;base64,([^"]+)"/',
                $cardResponse->getContent(),
                $matches
            ));
            $this->assertSame($response->json('qr_svg'), base64_decode($matches[1], true));
        }
    }

    public function test_membership_cards_show_current_members_with_a_capped_name_list(): void
    {
        $plan = $this->validPlan('Members Plan', 'card');
        unset($plan['expiry_date']);
        $this->signIn($this->user('owner'))
            ->post(route('owner.memberships.store'), $plan)
            ->assertRedirect(route('owner.memberships.index'));
        $membershipPlan = MembershipPlan::query()->where('name', 'Members Plan')->firstOrFail();

        for ($index = 1; $index <= 6; $index++) {
            $member = $this->user('user');
            $member->update([
                'name' => "Holder {$index}",
                'email' => "holder{$index}@example.test",
                'phone_number' => "555000{$index}",
            ]);

            Membership::create([
                'user_id' => $member->user_id,
                'membership_plan_id' => $membershipPlan->id,
                'start_date' => today()->subDays($index)->toDateString(),
                'expiry_date' => today()->addMonth()->toDateString(),
                'status' => 'active',
            ]);
        }

        $expiredMember = $this->user('user');
        $expiredMember->update(['name' => 'Expired Holder']);
        Membership::create([
            'user_id' => $expiredMember->user_id,
            'membership_plan_id' => $membershipPlan->id,
            'start_date' => today()->subMonths(2)->toDateString(),
            'expiry_date' => today()->subDay()->toDateString(),
            'status' => 'expired',
        ]);

        $page = $this->get(route('owner.memberships.index'))
            ->assertOk()
            ->assertSee('Members')
            ->assertSee('data-members-count="6"', false)
            ->assertSee('Holder 1')
            ->assertSee('Holder 2')
            ->assertSee('Holder 3')
            ->assertSee('Holder 4')
            ->assertDontSee('+2 more')
            ->assertDontSee('Holder 5')
            ->assertDontSee('Holder 6')
            ->assertDontSee('Expired Holder')
            ->assertDontSee($member->email);

        $page->assertDontSee('phone_number');

        $this->signIn($this->user('admin'))
            ->get(route('admin.memberships.index'))
            ->assertOk()
            ->assertSee('Holder 1')
            ->assertSee('data-members-count="6"', false)
            ->assertDontSee('+2 more')
            ->assertDontSee('Holder 5')
            ->assertDontSee($member->email);
    }

    public function test_membership_summary_validates_before_generating_a_receipt(): void
    {
        $plan = $this->validPlan();
        $plan['discount_value'] = '101';

        $this->signIn($this->user('admin'))
            ->postJson(route('admin.memberships.summary'), $plan)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('discount_value');

        $this->assertSame(0, MembershipPlan::query()->count());
    }

    public function test_coupon_and_card_plans_keep_legacy_discount_percent_in_sync(): void
    {
        $coupon = $this->validPlan('Coupon Plan');
        unset($coupon['players']);

        $this->signIn($this->user('admin'))
            ->post(route('admin.memberships.store'), $coupon)
            ->assertRedirect(route('admin.memberships.index'));

        $couponPlan = MembershipPlan::query()->where('name', 'Coupon Plan')->firstOrFail();
        $this->assertSame('coupon', $couponPlan->type);
        $this->assertSame(15, $couponPlan->discount_percent);

        $card = $this->validPlan('Card Plan', 'card');
        $card['discount_type'] = 'fixed';
        $card['discount_value'] = '250.50';

        $this->signIn($this->user('owner'))
            ->post(route('owner.memberships.store'), $card)
            ->assertRedirect(route('owner.memberships.index'));

        $cardPlan = MembershipPlan::query()->where('name', 'Card Plan')->firstOrFail();
        $this->assertSame('card', $cardPlan->type);
        $this->assertNull($cardPlan->expiry_date);
        $this->assertSame(4, $cardPlan->players);
        $this->assertSame(0, $cardPlan->discount_percent);
        $this->assertSame('250.50', $cardPlan->discount_value);
    }

    public function test_untyped_existing_plan_is_not_guessed_and_can_be_classified_on_edit(): void
    {
        $plan = MembershipPlan::create([
            'name' => 'Legacy Plan',
            'description' => 'Existing record with no type.',
            'price' => '0.00',
            'discount_type' => 'percentage',
            'discount_value' => '10.00',
            'discount_percent' => 10,
            'players' => 1,
            'expiry_date' => now()->addMonth()->toDateString(),
        ]);

        $this->signIn($this->user('owner'))
            ->get(route('owner.memberships.index'))
            ->assertOk()
            ->assertSee('data-type=""', false)
            ->assertSee('Set type');

        $card = $this->validPlan('Legacy Plan', 'card');
        $card['editing_plan_id'] = $plan->id;

        $this->put(route('owner.memberships.update', $plan), $card)
            ->assertRedirect(route('owner.memberships.index'));

        $this->assertSame('card', $plan->fresh()->type);
        $this->assertSame(15, $plan->fresh()->discount_percent);
    }

    public function test_edit_and_deactivate_preserve_member_records(): void
    {
        $plan = MembershipPlan::create([
            'name' => 'Plan With Members',
            'type' => 'coupon',
            'description' => 'A coupon.',
            'price' => '100.00',
            'discount_type' => 'percentage',
            'discount_value' => '10.00',
            'discount_percent' => 10,
            'players' => 1,
            'expiry_date' => now()->addMonth()->toDateString(),
        ]);
        $member = $this->user('user');
        $membership = Membership::create([
            'user_id' => $member->user_id,
            'membership_plan_id' => $plan->id,
            'start_date' => today()->toDateString(),
            'expiry_date' => today()->addMonth()->toDateString(),
            'status' => 'active',
        ]);

        $update = $this->validPlan('Updated Coupon');
        $update['price'] = '200.00';
        $update['discount_value'] = '20';
        $update['editing_plan_id'] = $plan->id;

        $this->signIn($this->user('admin'))
            ->put(route('admin.memberships.update', $plan), $update)
            ->assertRedirect(route('admin.memberships.index'));

        $this->assertSame('Updated Coupon', $plan->fresh()->name);
        $this->assertSame(20, $plan->fresh()->discount_percent);
        $this->assertDatabaseHas('memberships', [
            'id' => $membership->id,
            'membership_plan_id' => $plan->id,
        ]);

        $this->patch(route('admin.memberships.deactivate', $plan))
            ->assertRedirect(route('admin.memberships.index'))
            ->assertSessionHas('success', 'Membership plan deactivated.');

        $this->assertSame('inactive', $plan->fresh()->status);
        $this->assertDatabaseHas('memberships', [
            'id' => $membership->id,
            'membership_plan_id' => $plan->id,
        ]);
    }

    public function test_staff_and_customers_cannot_update_or_deactivate_plans(): void
    {
        $plan = MembershipPlan::create([
            'name' => 'Protected Plan',
            'type' => 'card',
            'description' => null,
            'price' => '0.00',
            'discount_type' => 'percentage',
            'discount_value' => '10.00',
            'discount_percent' => 10,
            'players' => 3,
            'expiry_date' => null,
        ]);

        foreach (['staff', 'user'] as $role) {
            $this->assertBlocked(
                $this->signIn($this->user($role))
                    ->put(route('admin.memberships.update', $plan), $this->validPlan('Updated'))
            );
            $this->assertBlocked(
                $this->patch(route('owner.memberships.deactivate', $plan))
            );
        }
    }

    public function test_membership_styles_include_responsive_ticket_and_card_layouts(): void
    {
        $css = file_get_contents(public_path('css/admin/memberships.css'));

        $this->assertIsString($css);
        $this->assertStringContainsString('display: flex;', $css);
        $this->assertStringContainsString('.membership-card--coupon', $css);
        $this->assertStringContainsString('--coupon-shape-mask:', $css);
        $this->assertStringContainsString('.membership-card--card', $css);
        $this->assertStringContainsString('flex-wrap: wrap;', $css);
        $this->assertStringContainsString('@media (max-width: 420px)', $css);
    }

    public function test_membership_store_is_throttled_to_five_requests_per_minute(): void
    {
        $admin = $this->user('admin');

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $response = $attempt === 0
                ? $this->signIn($admin)->post(route('admin.memberships.store'), $this->validPlan("Plan {$attempt}"))
                : $this->post(route('admin.memberships.store'), $this->validPlan("Plan {$attempt}"));
            $response->assertRedirect(route('admin.memberships.index'));
        }

        $this->post(route('admin.memberships.store'), $this->validPlan('Plan six'))
            ->assertTooManyRequests();
        $this->assertSame(5, MembershipPlan::query()->count());
    }
}
