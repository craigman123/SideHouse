<?php

namespace Tests\Feature;

use App\Models\MembershipProfile;
use App\Models\MembershipSkillLevelHistory;
use App\Models\Booking;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\OpenPlayResult;
use App\Models\OpenPlayResultPlayer;
use App\Models\OpenPlayResultTokenAdjustment;
use App\Models\User;
use App\Support\GuardSessionState;
use Carbon\Carbon;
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
                ->assertSee('Open play standings')
                ->assertSee('data-open-play-date', false)
                ->assertSee('data-open-play-cards', false)
                ->assertDontSee('data-open-plays-select', false);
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

    public function test_open_play_cards_include_all_states_and_deleted_block_snapshots_without_contact_data(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 12:00:00', 'Asia/Manila'));
        try {
            $admin = $this->user('admin');
            $court = $this->court();
            $upcoming = $this->courtBlock($admin, null, 'Any court soon', '2026-12-02', '14:00:00', '16:00:00');
            $running = $this->courtBlock($admin, $court->id, 'Running game', '2026-12-02', '11:00:00', '13:00:00');
            $ended = $this->courtBlock($admin, $court->id, 'Ended game', '2026-12-02', '08:00:00', '10:00:00');
            $finalizedBlock = $this->courtBlock($admin, $court->id, 'Final game', '2026-12-02', '06:00:00', '07:00:00');

            $runningResult = $this->resultForBlock($running, 'draft');
            $this->resultPlayer($runningResult, null, null, [
                'name' => 'Draft guest',
                'tokens' => 0,
                'wins' => 0,
                'losses' => 0,
                'player_type' => 'guest',
            ]);
            $finalizedResult = $this->resultForBlock($finalizedBlock, 'finalized');
            $this->resultPlayer($finalizedResult, null, null, [
                'name' => 'Card winner',
                'tokens' => 3,
                'wins' => 3,
                'losses' => 0,
                'placement' => 1,
                'player_type' => 'guest',
            ]);
            $detachedResult = $this->finalizedResult('Deleted block snapshot');
            $detachedResult->update([
                'open_play_date' => '2026-12-01',
                'start_time' => '15:00:00',
                'end_time' => '17:00:00',
                'court_label' => 'Snapshot Court',
            ]);

            Booking::query()->create([
                'customer_name' => 'Private booking name',
                'email' => 'private-player@example.test',
                'contact_number' => '09171234567',
                'court_id' => $court->id,
                'date' => '2026-12-02',
                'start_time' => '08:30:00',
                'end_time' => '09:30:00',
                'source' => 'online',
                'amount' => 100,
                'status' => 'paid',
            ]);

            $this->signIn($admin, 'admin');
            $response = $this->getJson(route('admin.user-ranks.open-play-cards'));

            $response->assertOk()
                ->assertJsonCount(5, 'data')
                ->assertJsonPath('data.0.title', 'Any court soon')
                ->assertJsonPath('data.0.state', 'upcoming')
                ->assertJsonPath('data.0.court_label', 'Any court')
                ->assertJsonPath('data.0.formatted_date', 'Wed, Dec 2, 2026')
                ->assertJsonPath('data.0.start_time', '2:00 PM')
                ->assertJsonPath('data.0.id', null)
                ->assertJsonPath('data.1.title', 'Running game')
                ->assertJsonPath('data.1.state', 'in_progress')
                ->assertJsonPath('data.1.players_count', 1)
                ->assertJsonPath('data.2.title', 'Ended game')
                ->assertJsonPath('data.2.state', 'ended_not_finalized')
                ->assertJsonPath('data.2.players_count', 1)
                ->assertJsonPath('data.3.state', 'finalized')
                ->assertJsonPath('data.3.winner_name', 'Card winner')
                ->assertJsonPath('data.3.players_count', 1)
                ->assertJsonPath('data.4.title', 'Deleted block snapshot')
                ->assertJsonPath('data.4.court_block_id', null)
                ->assertJsonPath('data.4.id', $detachedResult->id);

            $this->assertStringNotContainsString('private-player@example.test', $response->getContent());
            $this->assertStringNotContainsString('09171234567', $response->getContent());
        } finally {
            $this->travelBack();
        }
    }

    public function test_open_play_cards_filter_by_date_validate_dates_and_paginate_twelve_at_a_time(): void
    {
        $admin = $this->user('admin');
        $court = $this->court();
        for ($index = 1; $index <= 13; $index++) {
            $this->courtBlock(
                $admin,
                $court->id,
                sprintf('December play %02d', $index),
                '2026-12-02',
                sprintf('%02d:00:00', 5 + $index),
                sprintf('%02d:30:00', 5 + $index),
            );
        }
        $this->courtBlock($admin, $court->id, 'November play', '2026-11-30', '12:00:00', '13:00:00');
        $this->signIn($admin, 'admin');

        $firstPage = $this->getJson(route('admin.user-ranks.open-play-cards', [
            'date' => '2026-12-02',
        ]));
        $firstPage->assertOk()
            ->assertJsonCount(12, 'data')
            ->assertJsonPath('pagination.total', 13)
            ->assertJsonPath('pagination.current_page', 1)
            ->assertJsonPath('pagination.last_page', 2);

        $secondPage = $this->getJson(route('admin.user-ranks.open-play-cards', [
            'date' => '2026-12-02',
            'page' => 2,
        ]));
        $secondPage->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('pagination.current_page', 2);

        $otherDate = $this->getJson(route('admin.user-ranks.open-play-cards', [
            'date' => '2026-11-30',
        ]));
        $otherDate->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'November play');

        $this->getJson(route('admin.user-ranks.open-play-cards', [
            'date' => '2026-02-31',
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors(['date']);
    }

    public function test_open_play_card_endpoint_is_role_scoped_and_read_only(): void
    {
        foreach (['admin', 'owner', 'staff'] as $role) {
            $actor = $this->user($role);
            $this->signIn($actor, $role);
            $this->getJson(route($role.'.user-ranks.open-play-cards'))->assertOk();
        }

        foreach (['user', 'guest'] as $role) {
            $actor = $this->user($role);
            $this->signIn($actor, 'staff');
            $this->getJson(route('staff.user-ranks.open-play-cards'))->assertForbidden();
        }

        $admin = $this->user('admin');
        $this->signIn($admin, 'admin', [
            GuardSessionState::key('view_as', 'admin') => 'admin',
        ]);
        $this->getJson(route('admin.user-ranks.open-play-cards'))->assertOk();
        $this->postJson(route('admin.user-ranks.open-play-cards'))->assertMethodNotAllowed();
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

    private function court(): Court
    {
        return Court::query()->create([
            'name' => 'Ranks Test Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 500,
            'status' => 'active',
        ]);
    }

    private function courtBlock(
        User $creator,
        ?int $courtId,
        string $title,
        string $date,
        string $startTime,
        string $endTime,
    ): CourtBlock {
        return CourtBlock::query()->create([
            'court_id' => $courtId,
            'type' => 'open_play',
            'title' => $title,
            'block_date' => $date,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'created_by' => $creator->user_id,
            'max_players' => 16,
            'price_per_player' => 100,
        ]);
    }

    private function resultForBlock(CourtBlock $block, string $status): OpenPlayResult
    {
        return OpenPlayResult::query()->create([
            'court_block_id' => $block->id,
            'open_play_title' => $block->title,
            'open_play_date' => $block->block_date->toDateString(),
            'start_time' => $block->start_time,
            'end_time' => $block->end_time,
            'court_label' => $block->court_id === null ? 'Any court' : $block->court->name,
            'tokens_per_win' => 1,
            'podiums_per_level' => 1,
            'minimum_tokens_for_placement' => 0,
            'status' => $status,
            'finalized_at' => $status === 'finalized' ? now() : null,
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
