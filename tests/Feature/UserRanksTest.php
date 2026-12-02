<?php

namespace Tests\Feature;

use App\Models\MembershipProfile;
use App\Models\MembershipSkillLevelHistory;
use App\Models\OpenPlayResult;
use App\Models\OpenPlayResultPlayer;
use App\Models\OpenPlayResultTokenAdjustment;
use App\Models\User;
use App\Support\GuardSessionState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Feature\Concerns\UsesMultiGuardEnvironment;
use Tests\TestCase;

class UserRanksTest extends TestCase
{
    use RefreshDatabase;
    use UsesMultiGuardEnvironment;

    private static int $sequence = 0;

    protected function setUp(): void
    {
        $this->setMultiGuardEnvironment(true);
        parent::setUp();
        $this->assertTrue((bool) config('auth.multi_guard'));
    }

    protected function tearDown(): void
    {
        Auth::shouldUse('web');
        parent::tearDown();
        $this->restoreMultiGuardEnvironment();
    }

    public function test_admin_owner_and_staff_can_open_the_shared_user_ranks_page(): void
    {
        foreach (['admin', 'owner', 'staff'] as $role) {
            $actor = $this->user($role);
            $this->signIn($actor, $role);

            $this->get(route($role.'.user-ranks.index'))
                ->assertOk()
                ->assertSee('User Ranks')
                ->assertSee('Open play standings');
        }
    }

    public function test_admin_viewing_as_admin_sees_user_ranks_read_only(): void
    {
        $admin = $this->user('admin');
        $this->signIn($admin, 'admin', [
            GuardSessionState::key('view_as', 'admin') => 'admin',
        ]);

        $this->get(route('admin.user-ranks.index'))
            ->assertOk()
            ->assertSee('data-write-disabled="true"', false)
            ->assertSee('Admin view-as is read-only.', false);
    }

    public function test_customers_guests_and_admins_using_switch_access_cannot_open_user_ranks(): void
    {
        $customer = $this->user('user');
        $this->signIn($customer, 'staff');
        $this->get(route('staff.user-ranks.index'))->assertForbidden();

        Auth::forgetGuards();
        $this->get(route('staff.user-ranks.index'))->assertRedirect();

        $admin = $this->user('admin');
        $this->signIn($admin, 'staff', [
            GuardSessionState::key('view_as', 'staff') => 'staff',
        ]);
        $this->get(route('staff.user-ranks.index'))->assertForbidden();
        $this->getJson(route('staff.user-ranks.data'))->assertForbidden();
    }

    public function test_leaderboard_aggregates_finalized_member_rows_and_shares_rank_only_on_tokens_and_wins(): void
    {
        $members = [
            ['name' => 'Ari Able', 'level' => 'beginner', 'tokens' => 10, 'wins' => 5, 'losses' => 1],
            ['name' => 'Bea Baker', 'level' => 'intermediate', 'tokens' => 10, 'wins' => 5, 'losses' => 0],
            ['name' => 'Cal Cruz', 'level' => 'advanced', 'tokens' => 10, 'wins' => 4, 'losses' => 0],
        ];
        $result = $this->finalizedResult('Friday Open Play');

        foreach ($members as $memberData) {
            $user = $this->user('user', $memberData['name']);
            $profile = $this->profile($user, $memberData['level']);
            $this->resultPlayer($result, $user, $profile, $memberData);
        }

        $notMemberAtEntry = $this->user('user', 'Not Eligible');
        $notMemberProfile = $this->profile($notMemberAtEntry);
        $this->resultPlayer($result, $notMemberAtEntry, $notMemberProfile, [
            'name' => 'Not Eligible',
            'tokens' => 99,
            'wins' => 99,
            'losses' => 0,
            'is_member_at_entry' => false,
        ]);
        $this->resultPlayer($result, null, null, [
            'name' => 'Guest Winner',
            'tokens' => 100,
            'wins' => 100,
            'losses' => 0,
            'player_type' => 'guest',
        ]);

        $admin = $this->user('admin');
        $this->signIn($admin, 'admin');
        $response = $this->getJson(route('admin.user-ranks.data'));

        $response->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.position', 1)
            ->assertJsonPath('data.0.name', 'Ari Able')
            ->assertJsonPath('data.1.position', 1)
            ->assertJsonPath('data.1.name', 'Bea Baker')
            ->assertJsonPath('data.2.position', 3)
            ->assertJsonPath('data.2.name', 'Cal Cruz')
            ->assertJsonPath('data.0.open_plays_played', 1);
        $response->assertJsonMissing(['name' => 'Not Eligible']);

        $filtered = $this->getJson(route('admin.user-ranks.data', [
            'q' => 'Cal',
            'level' => 'advanced',
        ]));
        $filtered->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.position', 3);
    }

    public function test_leaderboard_paginates_without_restarting_positions_on_each_page(): void
    {
        $result = $this->finalizedResult('Twenty-one Players');
        for ($index = 1; $index <= 21; $index++) {
            $user = $this->user('user', sprintf('Player %02d', $index));
            $profile = $this->profile($user);
            $this->resultPlayer($result, $user, $profile, [
                'name' => $user->name,
                'tokens' => 20,
                'wins' => 10,
                'losses' => 1,
            ]);
        }

        $admin = $this->user('admin');
        $this->signIn($admin, 'admin');
        $response = $this->getJson(route('admin.user-ranks.data', ['page' => 2]));

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.position', 1)
            ->assertJsonPath('pagination.total', 21)
            ->assertJsonPath('pagination.current_page', 2);
    }

    public function test_standings_keep_guests_and_deleted_accounts_but_exclude_deleted_users_from_the_leaderboard(): void
    {
        $result = $this->finalizedResult('Guests Included');
        $member = $this->user('user', 'Current Member');
        $profile = $this->profile($member);
        $this->resultPlayer($result, $member, $profile, [
            'name' => 'Current Member',
            'tokens' => 5,
            'wins' => 5,
            'losses' => 1,
            'placement' => 1,
        ]);

        $guest = $this->resultPlayer($result, null, null, [
            'name' => 'Guest Name',
            'tokens' => 4,
            'wins' => 4,
            'losses' => 2,
            'player_type' => 'guest',
            'placement' => 2,
        ]);
        $deleted = $this->user('user', 'Deleted Member');
        $deletedProfile = $this->profile($deleted);
        $deletedPlayer = $this->resultPlayer($result, $deleted, $deletedProfile, [
            'name' => 'Deleted Member Snapshot',
            'tokens' => 3,
            'wins' => 3,
            'losses' => 3,
            'placement' => 3,
        ]);
        $deleted->delete();

        $owner = $this->user('owner');
        $this->signIn($owner, 'owner');
        $standings = $this->getJson(route('owner.user-ranks.standings', [
            'openPlayResult' => $result->id,
        ]));
        $standings->assertOk()
            ->assertJsonCount(3, 'players')
            ->assertJsonPath('players.0.type', 'Member')
            ->assertJsonPath('players.1.type', 'Guest')
            ->assertJsonPath('players.1.name', $guest->display_name)
            ->assertJsonPath('players.2.type', 'Deleted account')
            ->assertJsonPath('players.2.name', $deletedPlayer->display_name);

        $leaderboard = $this->getJson(route('owner.user-ranks.data'));
        $leaderboard->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Current Member');
    }

    public function test_player_detail_includes_level_history_played_results_and_adjustment_reasons(): void
    {
        $member = $this->user('user', 'History Member');
        $profile = $this->profile($member, 'intermediate');
        $result = $this->finalizedResult('History Open Play');
        $player = $this->resultPlayer($result, $member, $profile, [
            'name' => 'History Member',
            'tokens' => 7,
            'wins' => 6,
            'losses' => 2,
        ]);
        OpenPlayResultTokenAdjustment::query()->create([
            'open_play_result_player_id' => $player->id,
            'delta' => 1,
            'reason' => 'Staff verified the score',
        ]);
        MembershipSkillLevelHistory::query()->create([
            'membership_profile_id' => $profile->id,
            'user_id' => $member->user_id,
            'open_play_result_id' => $result->id,
            'effect_key' => 'user-ranks-history-test',
            'change_type' => 'promotion',
            'level_before' => 'beginner',
            'level_after' => 'intermediate',
            'reason' => 'Open play podium',
        ]);

        $staff = $this->user('staff');
        $this->signIn($staff, 'staff');
        $response = $this->getJson(route('staff.user-ranks.player', [
            'user' => $member->user_id,
        ]));

        $response->assertOk()
            ->assertJsonPath('player.name', 'History Member')
            ->assertJsonPath('level_history.data.0.level_before', 'beginner')
            ->assertJsonPath('level_history.data.0.level_after', 'intermediate')
            ->assertJsonPath('open_plays.data.0.title', 'History Open Play')
            ->assertJsonPath('open_plays.data.0.adjustments.0.reason', 'Staff verified the score');
    }

    public function test_staff_level_change_endpoint_allows_one_step_raises_and_rejects_other_changes(): void
    {
        $staff = $this->user('staff');
        $member = $this->user('user', 'Level Change Member');
        $profile = $this->profile($member, 'beginner');
        $this->signIn($staff, 'staff');
        $url = route('staff.membership-profiles.skill-level.update', [
            'membershipProfile' => $profile->id,
        ]);

        $this->patchJson($url, [
            'skill_level' => 'intermediate',
            'reason' => 'Staff assessment.',
        ])->assertOk()
            ->assertJsonPath('profile.skill_level', 'intermediate');

        $this->patchJson($url, [
            'skill_level' => 'competitive',
            'reason' => 'Skip levels.',
        ])->assertForbidden();
        $this->patchJson($url, [
            'skill_level' => 'not-a-level',
            'reason' => 'Invalid level.',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['skill_level']);

        $this->assertSame('intermediate', $profile->refresh()->skill_level);
        $this->assertDatabaseCount('membership_skill_level_history', 1);
    }

    public function test_owner_and_admin_can_set_any_skill_level_and_view_as_admin_cannot_write(): void
    {
        $member = $this->user('user', 'Owner Admin Level Member');
        $profile = $this->profile($member, 'beginner');

        foreach (['owner', 'admin'] as $role) {
            $actor = $this->user($role);
            $this->signIn($actor, $role);
            $this->patchJson(route($role.'.membership-profiles.skill-level.update', [
                'membershipProfile' => $profile->id,
            ]), [
                'skill_level' => $role === 'owner' ? 'advanced' : 'competitive',
                'reason' => ucfirst($role).' assessment.',
            ])->assertOk()
                ->assertJsonPath('profile.skill_level', $role === 'owner' ? 'advanced' : 'competitive');
        }

        $admin = $this->user('admin');
        $this->signIn($admin, 'staff', [
            GuardSessionState::key('view_as', 'staff') => 'staff',
        ]);
        $this->patchJson(route('staff.membership-profiles.skill-level.update', [
            'membershipProfile' => $profile->id,
        ]), [
            'skill_level' => 'advanced',
            'reason' => 'Attempted view-as write.',
        ])->assertForbidden();

        Auth::forgetGuards();
        $this->signIn($admin, 'admin', [
            GuardSessionState::key('view_as', 'admin') => 'admin',
        ]);
        $this->patchJson(route('admin.membership-profiles.skill-level.update', [
            'membershipProfile' => $profile->id,
        ]), [
            'skill_level' => 'beginner',
            'reason' => 'Attempted view-as admin write.',
        ])->assertForbidden();
        $this->assertSame('competitive', $profile->refresh()->skill_level);
    }

    private function user(string $role, ?string $name = null): User
    {
        self::$sequence++;
        $displayName = $name ?? ucfirst($role).' User Ranks';

        return User::query()->create([
            'username' => 'user-ranks-'.$role.'-'.self::$sequence,
            'name' => $displayName,
            'email' => 'user-ranks-'.self::$sequence.'@example.test',
            'password' => 'password',
            'role' => $role,
            'permissions' => $role === 'staff' ? ['calendar_events.open_play'] : null,
            'access_version' => 1,
        ]);
    }

    private function profile(User $user, string $level = 'beginner'): MembershipProfile
    {
        return MembershipProfile::query()->create([
            'user_id' => $user->user_id,
            'skill_level' => $level,
            'contact_name' => $user->name,
            'contact_email' => $user->email,
            'contact_phone' => '09171234567',
            'joined_at' => now(),
        ]);
    }

    private function finalizedResult(string $title): OpenPlayResult
    {
        self::$sequence++;

        return OpenPlayResult::query()->create([
            'open_play_title' => $title,
            'open_play_date' => '2026-11-30',
            'start_time' => '19:00:00',
            'end_time' => '23:00:00',
            'court_label' => 'Any court',
            'tokens_per_win' => 1,
            'podiums_per_level' => 1,
            'minimum_tokens_for_placement' => 0,
            'status' => 'finalized',
            'finalized_at' => now(),
        ]);
    }

    private function resultPlayer(
        OpenPlayResult $result,
        ?User $user,
        ?MembershipProfile $profile,
        array $values,
    ): OpenPlayResultPlayer {
        return OpenPlayResultPlayer::query()->create([
            'open_play_result_id' => $result->id,
            'user_id' => $user?->user_id,
            'membership_profile_id' => $profile?->id,
            'player_type' => $values['player_type'] ?? 'account',
            'display_name' => $values['name'],
            'is_active' => true,
            'is_member_at_entry' => $values['is_member_at_entry'] ?? $profile !== null,
            'wins' => $values['wins'],
            'losses' => $values['losses'],
            'effective_tokens' => $values['tokens'],
            'placement' => $values['placement'] ?? null,
        ]);
    }

    private function signIn(User $user, string $guard, array $extraSession = []): void
    {
        $this->actingAs($user, $guard)->withSession(array_merge([
            'access_version_user_id_'.$guard => $user->user_id,
            'access_version_'.$guard => 1,
            'mfa_passed_at_'.$guard => now()->timestamp,
            'mfa_passed_user_id_'.$guard => $user->user_id,
        ], $extraSession));
    }
}
