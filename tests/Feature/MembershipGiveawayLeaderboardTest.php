<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingSlot;
use App\Models\CardPurchase;
use App\Models\Court;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Support\GuardSessionState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MembershipGiveawayLeaderboardTest extends TestCase
{
    use RefreshDatabase;

    private static int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function user(string $role = 'user'): User
    {
        $sequence = ++self::$sequence;

        return User::query()->create([
            'username' => "giveaway-list-{$role}-{$sequence}",
            'name' => ucfirst($role).' Giveaway List '.$sequence,
            'email' => "giveaway-list-{$role}-{$sequence}@example.test",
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

    private function routeFor(User $actor): string
    {
        return route($actor->role === 'owner'
            ? 'owner.memberships.giveaway.list'
            : 'admin.memberships.giveaway.list');
    }

    private function plan(): MembershipPlan
    {
        return MembershipPlan::query()->create([
            'name' => 'Giveaway leaderboard card',
            'description' => 'A card plan for leaderboard fixtures.',
            'price' => 500,
            'discount_percent' => 15,
            'discount_type' => 'percentage',
            'discount_value' => 15,
            'players' => 1,
            'duration_days' => 30,
            'status' => 'active',
            'type' => 'card',
        ]);
    }

    private function purchase(User $user, MembershipPlan $plan, string $status, float $price): CardPurchase
    {
        return CardPurchase::query()->create([
            'user_id' => $user->user_id,
            'membership_plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'plan_price' => $price,
            'discount_type' => 'percentage',
            'discount_value' => 15,
            'duration_days' => 30,
            'credits_applied' => 0,
            'amount_due' => $price,
            'status' => $status,
            'paid_at' => $status === 'paid' ? now() : null,
        ]);
    }

    private function booking(
        User $user,
        Court $court,
        string $date,
        string $start,
        string $end,
        string $status
    ): Booking {
        return Booking::query()->create([
            'user_id' => $user->user_id,
            'customer_name' => $user->name,
            'email' => $user->email,
            'court_id' => $court->id,
            'date' => $date,
            'start_time' => $start,
            'end_time' => $end,
            'amount' => 1000,
            'status' => $status,
        ]);
    }

    private function resultFixture(string $status): int
    {
        return DB::table('open_play_results')->insertGetId([
            'open_play_title' => 'Giveaway leaderboard fixture',
            'open_play_date' => now('Asia/Manila')->subDay()->toDateString(),
            'start_time' => '18:00:00',
            'end_time' => '20:00:00',
            'court_label' => 'Court A',
            'tokens_per_win' => 1,
            'podiums_per_level' => 1,
            'minimum_tokens_for_placement' => 0,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function resultPlayer(int $resultId, ?User $user, int $wins, bool $active = true): void
    {
        DB::table('open_play_result_players')->insert([
            'open_play_result_id' => $resultId,
            'user_id' => $user?->user_id,
            'player_type' => $user ? 'account' : 'guest',
            'display_name' => $user?->name ?? 'Guest winner',
            'is_active' => $active,
            'is_member_at_entry' => false,
            'wins' => $wins,
            'losses' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function categoryRows(array $response, string $key): array
    {
        $category = collect($response['categories'])->firstWhere('key', $key);

        return $category['rows'] ?? [];
    }

    public function test_admin_and_owner_can_read_the_no_store_list_but_staff_customers_and_switched_admins_cannot(): void
    {
        foreach (['admin', 'owner'] as $role) {
            $actor = $this->user($role);
            $response = $this->signIn($actor)
                ->getJson($this->routeFor($actor))
                ->assertOk()
                ->assertJsonCount(4, 'categories');
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }

        foreach (['staff', 'user'] as $role) {
            $actor = $this->user($role);
            $response = $this->signIn($actor)->getJson(route('admin.memberships.giveaway.list'));
            $this->assertContains($response->getStatusCode(), [302, 401, 403, 404]);
        }

        $admin = $this->user('admin');
        $this->signIn($admin, [
            GuardSessionState::key('view_as') => 'customer',
        ])->getJson(route('admin.memberships.giveaway.list'))->assertForbidden();
    }

    public function test_list_aggregates_paid_purchases_completed_booking_dates_slot_hours_and_finalized_customer_wins(): void
    {
        $customer = $this->user();
        $staff = $this->user('staff');
        $plan = $this->plan();
        $this->purchase($customer, $plan, 'paid', 500);
        $this->purchase($customer, $plan, 'paid', 200);
        $this->purchase($customer, $plan, 'pending', 9000);
        $this->purchase($staff, $plan, 'paid', 50000);

        $court = Court::query()->create([
            'name' => 'Giveaway List Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 500,
            'status' => 'active',
        ]);
        $pastDate = now('Asia/Manila')->subDay()->toDateString();
        $completed = $this->booking($customer, $court, $pastDate, '10:00:00', '12:00:00', 'paid');
        BookingSlot::query()->create([
            'booking_id' => $completed->id,
            'court_id' => $court->id,
            'date' => $pastDate,
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'price' => 500,
        ]);
        BookingSlot::query()->create([
            'booking_id' => $completed->id,
            'court_id' => $court->id,
            'date' => $pastDate,
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'price' => 500,
        ]);
        $this->booking($customer, $court, now('Asia/Manila')->addDay()->toDateString(), '10:00:00', '12:00:00', 'paid');
        $this->booking($customer, $court, $pastDate, '13:00:00', '14:00:00', 'pending');
        $this->booking($customer, $court, $pastDate, '15:00:00', '16:00:00', 'cancelled');

        $finalized = $this->resultFixture('finalized');
        $finalizedAgain = $this->resultFixture('finalized');
        $inactiveResult = $this->resultFixture('finalized');
        $draft = $this->resultFixture('draft');
        $this->resultPlayer($finalized, $customer, 2);
        $this->resultPlayer($finalizedAgain, $customer, 3);
        $this->resultPlayer($inactiveResult, $customer, 99, false);
        $this->resultPlayer($finalized, null, 500);
        $this->resultPlayer($draft, $customer, 900);
        $this->resultPlayer($finalized, $staff, 700);

        $admin = $this->user('admin');
        $response = $this->signIn($admin)->getJson(route('admin.memberships.giveaway.list'))->assertOk();
        $payload = $response->json();
        $this->assertArrayHasKey('as_of', $payload);

        $purchase = collect($this->categoryRows($payload, 'purchase'))->firstWhere('id', $customer->user_id);
        $this->assertSame('₱700.00 purchased', $purchase['value']);

        $bookings = collect($this->categoryRows($payload, 'bookings'))->firstWhere('id', $customer->user_id);
        $this->assertSame('1 booking', $bookings['value']);

        $courtTime = collect($this->categoryRows($payload, 'court_time'))->firstWhere('id', $customer->user_id);
        $this->assertSame('2 hours', $courtTime['value']);

        $wins = collect($this->categoryRows($payload, 'wins'))->firstWhere('id', $customer->user_id);
        $this->assertSame('5 wins', $wins['value']);

        foreach ($payload['categories'] as $category) {
            $this->assertLessThanOrEqual(20, count($category['rows']));
            foreach ($category['rows'] as $row) {
                $this->assertSame(['id', 'name', 'email', 'value'], array_keys($row));
                $this->assertNotSame((int) $staff->user_id, $row['id']);
                $this->assertArrayNotHasKey('phone_number', $row);
                $this->assertArrayNotHasKey('payment_details', $row);
            }
        }
    }

    public function test_each_category_is_limited_to_twenty_customers_and_results_are_cached(): void
    {
        $plan = $this->plan();
        $customers = [];
        $court = Court::query()->create([
            'name' => 'Giveaway List Cap Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 500,
            'status' => 'active',
        ]);
        $pastDate = now('Asia/Manila')->subDay()->toDateString();
        $result = $this->resultFixture('finalized');
        for ($index = 1; $index <= 22; $index++) {
            $customer = $this->user();
            $customers[] = $customer;
            $this->purchase($customer, $plan, 'paid', (float) $index);
            $this->booking($customer, $court, $pastDate, '10:00:00', '11:00:00', 'paid');
            $this->resultPlayer($result, $customer, $index);
        }

        $admin = $this->user('admin');
        $first = $this->signIn($admin)->getJson(route('admin.memberships.giveaway.list'))->assertOk();
        foreach ($first->json('categories') as $category) {
            $this->assertCount(20, $category['rows']);
        }
        $this->assertSame($customers[21]->user_id, $first->json('categories.0.rows.0.id'));

        $newCustomer = $this->user();
        $this->purchase($newCustomer, $plan, 'paid', 100000);
        $second = $this->signIn($admin)->getJson(route('admin.memberships.giveaway.list'))->assertOk();
        $this->assertSame($first->json(), $second->json());
    }
}
