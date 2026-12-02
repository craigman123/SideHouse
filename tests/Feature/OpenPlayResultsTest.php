<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\MembershipProfile;
use App\Models\MembershipSkillLevelHistory;
use App\Models\OpenPlayResult;
use App\Models\OpenPlayResultPlayer;
use App\Models\OpenPlayResultRevision;
use App\Models\User;
use App\Services\MembershipSkillLevelService;
use App\Services\AdminBookingsCalendarData;
use App\Services\OpenPlayAvailability;
use App\Services\OpenPlayPlacementService;
use App\Services\OpenPlayResultAuthorization;
use App\Services\OpenPlayResultService;
use App\Support\GuardSessionState;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OpenPlayResultsTest extends TestCase
{
    use RefreshDatabase;

    private function actor(string $role = 'staff'): User
    {
        static $counter = 0;
        $counter++;

        return User::query()->create([
            'username' => "{$role}-open-play-{$counter}",
            'name' => ucfirst($role).' Open Play',
            'email' => "{$role}-open-play-{$counter}@example.test",
            'password' => 'password',
            'role' => $role,
            'permissions' => $role === 'staff' ? ['calendar_events.open_play'] : null,
        ]);
    }

    private function court(): Court
    {
        return Court::query()->create([
            'name' => 'Open Play Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 500,
            'status' => 'active',
        ]);
    }

    private function block(User $creator, ?int $courtId = null, array $overrides = []): CourtBlock
    {
        $courtId ??= $this->court()->id;

        return CourtBlock::query()->create(array_merge([
            'court_id' => $courtId,
            'type' => 'open_play',
            'title' => 'Evening Open Play',
            'block_date' => '2020-05-10',
            'start_time' => '19:00:00',
            'end_time' => '23:00:00',
            'created_by' => $creator->user_id,
            'max_players' => 16,
            'price_per_player' => 150,
        ], $overrides));
    }

    private function profile(User $user, string $level = 'beginner', int $progress = 0): MembershipProfile
    {
        return MembershipProfile::query()->create([
            'user_id' => $user->user_id,
            'skill_level' => $level,
            'contact_name' => $user->name,
            'contact_email' => $user->email,
            'contact_phone' => '09171234567',
            'joined_at' => now(),
            'podium_progress' => $progress,
        ]);
    }

    private function makeResult(User $actor, array $blockOverrides = []): OpenPlayResult
    {
        $block = $this->block($actor, null, $blockOverrides);

        return app(OpenPlayResultService::class)->createFromBlock($block, $actor);
    }

    private function player(
        OpenPlayResult $result,
        ?User $user,
        int $wins,
        int $losses,
        ?string $guestName = null,
        ?MembershipProfile $profile = null,
    ): OpenPlayResultPlayer {
        return $result->players()->create([
            'user_id' => $user?->user_id,
            'membership_profile_id' => $profile?->id,
            'player_type' => $user ? 'account' : 'guest',
            'display_name' => $user?->name ?? $guestName ?? 'Guest',
            'is_member_at_entry' => $profile !== null,
            'wins' => $wins,
            'losses' => $losses,
            'is_active' => true,
        ]);
    }

    public function test_placement_orders_all_players_and_excludes_zero_tokens(): void
    {
        $staff = $this->actor();
        $result = $this->makeResult($staff);
        $one = $this->player($result, $this->actor('user'), 5, 0);
        $guest = $this->player($result, null, 5, 0, 'Guest One');
        $three = $this->player($result, $this->actor('user'), 5, 1);
        $zero = $this->player($result, null, 0, 0, 'No wins');

        $calculation = app(OpenPlayPlacementService::class)->calculate($result);

        $this->assertSame(1, $calculation['players'][$one->id]['placement']);
        $this->assertSame(1, $calculation['players'][$guest->id]['placement']);
        $this->assertSame(3, $calculation['players'][$three->id]['placement']);
        $this->assertSame(0, $calculation['players'][$zero->id]['effective_tokens']);
        $this->assertNull($calculation['players'][$zero->id]['placement']);
        $this->assertSame([[$one->id, $guest->id]], array_map(
            fn (array $tie) => $tie['player_ids'],
            $calculation['unresolved_ties'],
        ));
    }

    public function test_roster_snapshots_paid_unpaid_accounts_guests_and_excludes_cancelled_bookings(): void
    {
        $staff = $this->actor();
        $court = $this->court();
        $block = $this->block($staff, $court->id, [
            'block_date' => '2020-05-10',
            'start_time' => '19:00:00',
            'end_time' => '23:00:00',
        ]);
        $member = $this->actor('user');
        $profile = $this->profile($member);
        $accountWithoutProfile = $this->actor('user');
        $this->booking($court, $member, 'paid', 'Member Player', '19:00', '20:00');
        $this->booking($court, $accountWithoutProfile, 'pending', 'Unpaid Player', '20:00', '21:00');
        $this->booking($court, null, 'paid', 'Guest Player', '21:00', '22:00');
        $this->booking($court, null, 'cancelled', 'Cancelled Player', '22:00', '23:00');

        $result = app(OpenPlayResultService::class)->createFromBlock($block, $staff);

        $this->assertSame('Open Play Court', $result->court_label);
        $this->assertSame(3, $result->players->count());
        $this->assertSame($profile->id, $result->players->firstWhere('user_id', $member->user_id)->membership_profile_id);
        $this->assertSame('paid', $result->players->firstWhere('display_name', 'Member Player')->payment_status);
        $this->assertSame('pending', $result->players->firstWhere('display_name', 'Unpaid Player')->payment_status);
        $this->assertNull($result->players->firstWhere('display_name', 'Unpaid Player')->membership_profile_id);
        $this->assertSame('guest', $result->players->firstWhere('display_name', 'Guest Player')->player_type);
        $this->assertDatabaseMissing('open_play_result_players', ['display_name' => 'Cancelled Player']);
    }

    public function test_guest_and_nonmember_accounts_are_listed_but_only_members_receive_promotions(): void
    {
        $staff = $this->actor();
        $member = $this->actor('user');
        $profile = $this->profile($member);
        $nonmember = $this->actor('user');
        $result = $this->makeResult($staff);
        $guestPlayer = $this->player($result, null, 8, 0, 'Guest Winner');
        $nonmemberPlayer = $this->player($result, $nonmember, 5, 0);
        $memberPlayer = $this->player($result, $member, 4, 0, profile: $profile);

        app(OpenPlayResultService::class)->finalize($result, $staff);

        $this->assertSame(1, $guestPlayer->refresh()->placement);
        $this->assertSame(2, $nonmemberPlayer->refresh()->placement);
        $this->assertSame(3, $memberPlayer->refresh()->placement);
        $this->assertSame('intermediate', $profile->refresh()->skill_level);
        $this->assertDatabaseCount('membership_skill_level_history', 1);
    }

    public function test_membership_added_after_draft_entry_does_not_make_player_eligible(): void
    {
        $staff = $this->actor();
        $member = $this->actor('user');
        $result = $this->makeResult($staff);
        $player = $this->player($result, $member, 2, 0);
        $profile = $this->profile($member);

        app(OpenPlayResultService::class)->finalize($result, $staff);

        $this->assertFalse($player->refresh()->is_member_at_entry);
        $this->assertNull($player->membership_profile_id);
        $this->assertSame('beginner', $profile->refresh()->skill_level);
        $this->assertDatabaseCount('membership_skill_level_history', 0);
    }

    public function test_promotions_require_membership_at_entry_and_a_profile_that_still_exists(): void
    {
        $staff = $this->actor();
        $member = $this->actor('user');
        $profileDeletedBeforeFinalize = $this->profile($member);
        $resultWithDeletedProfile = $this->makeResult($staff);
        $deletedProfilePlayer = $this->player(
            $resultWithDeletedProfile,
            $member,
            8,
            0,
            profile: $profileDeletedBeforeFinalize,
        );
        $profileDeletedBeforeFinalize->delete();

        app(OpenPlayResultService::class)->finalize($resultWithDeletedProfile, $staff);

        $this->assertTrue($deletedProfilePlayer->refresh()->is_member_at_entry);
        $this->assertNull($deletedProfilePlayer->membership_profile_id);
        $this->assertDatabaseCount('membership_skill_level_history', 0);
    }

    public function test_finalize_and_correction_tolerate_an_account_deleted_after_entry(): void
    {
        $staff = $this->actor();
        $owner = $this->actor('owner');
        $member = $this->actor('user');
        $profile = $this->profile($member);
        $result = $this->makeResult($staff);
        $player = $this->player($result, $member, 8, 0, profile: $profile);

        app(OpenPlayResultService::class)->finalize($result, $staff);
        $member->delete();

        $this->assertNull($player->refresh()->user_id);
        $this->assertNull($player->membership_profile_id);
        $revision = app(OpenPlayResultService::class)->correct(
            $result->refresh(),
            [['id' => $player->id, 'wins' => 7, 'losses' => 1]],
            'Corrected after account deletion',
            $owner,
        );

        $this->assertSame(1, $player->refresh()->placement);
        $this->assertNull($revision->after_snapshot['players'][0]['user_id']);
        $this->assertSame('finalized', $result->refresh()->status);
    }

    public function test_database_checks_reject_invalid_result_status(): void
    {
        $result = $this->makeResult($this->actor());

        $this->expectException(QueryException::class);
        DB::table('open_play_results')->where('id', $result->id)->update(['status' => 'archived']);
    }

    public function test_database_checks_reject_invalid_player_type_and_negative_scores(): void
    {
        $result = $this->makeResult($this->actor());
        $player = $this->player($result, null, 0, 0, 'Guest');

        try {
            DB::table('open_play_result_players')->where('id', $player->id)->update(['player_type' => 'other']);
            $this->fail('An invalid player type should be rejected.');
        } catch (QueryException) {
            $this->assertDatabaseHas('open_play_result_players', [
                'id' => $player->id,
                'player_type' => 'guest',
            ]);
        }

        $this->expectException(QueryException::class);
        DB::table('open_play_result_players')->where('id', $player->id)->update(['wins' => -1]);
    }

    public function test_database_checks_reject_negative_losses(): void
    {
        $result = $this->makeResult($this->actor());
        $player = $this->player($result, null, 0, 0, 'Guest');

        $this->expectException(QueryException::class);
        DB::table('open_play_result_players')->where('id', $player->id)->update(['losses' => -1]);
    }

    public function test_member_search_returns_only_members_and_treats_wildcards_literally(): void
    {
        $staff = $this->actor();
        $member = $this->actor('user');
        $this->profile($member);
        $this->actor('user');
        $this->actingAs($staff)->withSession([
            'mfa_passed_at' => now()->timestamp,
            'mfa_passed_user_id' => $staff->user_id,
            'access_version_user_id' => $staff->user_id,
            'access_version' => 1,
        ]);

        $url = role_route('admin.open-play-results.members.search');
        $this->getJson($url.'?q=user-open')
            ->assertOk()
            ->assertJsonCount(1, 'members')
            ->assertJsonPath('members.0.user_id', $member->user_id);
        $this->getJson($url.'?q=%25%25')
            ->assertOk()
            ->assertJsonCount(0, 'members');
    }

    public function test_results_preview_is_read_only_until_first_save_and_draft_endpoints_validate_scores(): void
    {
        $staff = $this->actor();
        $court = $this->court();
        $block = $this->block($staff, $court->id);
        $member = $this->actor('user');
        $this->booking($court, $member, 'paid', 'Draft Player', '19:00', '20:00');
        $this->booking($court, null, 'paid', 'Draft Guest', '21:00', '22:00');
        $this->signInForRole($staff, 'staff');

        $showUrl = role_route('admin.open-play-results.show', ['courtBlock' => $block->id]);
        $preview = $this->getJson($showUrl)
            ->assertOk()
            ->assertJsonPath('is_preview', true)
            ->assertJsonPath('result.players.0.display_name', 'Draft Player')
            ->assertJsonPath('result.players.1.display_name', 'Draft Guest');
        $this->assertDatabaseCount('open_play_results', 0);

        $created = $this->postJson(role_route('admin.open-play-results.store', [
            'courtBlock' => $block->id,
        ]))->assertCreated();
        $resultId = $created->json('result.id');
        $playerId = $created->json('result.players.0.id');
        $draftUrl = role_route('admin.open-play-results.draft.update', [
            'openPlayResult' => $resultId,
        ]);

        $guestPlayerId = $created->json('result.players.1.id');
        $this->patchJson($draftUrl, [
            'players' => [
                ['id' => $playerId, 'wins' => 3, 'losses' => 1],
                ['id' => $guestPlayerId, 'wins' => 2, 'losses' => 0],
            ],
        ])->assertOk()
            ->assertJsonPath('result.players.0.wins', 3);

        $this->patchJson($draftUrl, [
            'players' => [
                ['id' => $playerId, 'wins' => -1, 'losses' => 1],
                ['id' => $guestPlayerId, 'wins' => 2, 'losses' => 0],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['players.0.wins']);

        $this->assertSame(3, OpenPlayResultPlayer::query()->findOrFail($playerId)->wins);
        $this->assertSame(2, OpenPlayResultPlayer::query()->findOrFail($guestPlayerId)->wins);
        $this->assertNotNull($preview->json('result.open_play_date'));
    }

    public function test_empty_new_draft_accepts_member_and_guest_adds_after_empty_saves(): void
    {
        $staff = $this->actor();
        $member = $this->actor('user');
        $this->profile($member);
        $block = $this->block($staff, null, [
            'block_date' => '2030-01-01',
            'start_time' => '19:00:00',
            'end_time' => '23:00:00',
        ]);
        $this->travelTo(Carbon::parse('2030-01-01 10:00:00', 'Asia/Manila'));
        $this->signInForRole($staff, 'staff');

        try {
            $created = $this->postJson(role_route('admin.open-play-results.store', [
                'courtBlock' => $block->id,
            ]))->assertCreated();
            $resultId = $created->json('result.id');
            $draftUrl = role_route('admin.open-play-results.draft.update', [
                'openPlayResult' => $resultId,
            ]);

            $this->patchJson($draftUrl, ['players' => []])
                ->assertOk()
                ->assertJsonCount(0, 'result.players');
            $this->patchJson($draftUrl, [])->assertOk();

            $this->postJson(role_route('admin.open-play-results.players.account', [
                'openPlayResult' => $resultId,
                'player' => $member->user_id,
            ]))->assertCreated()
                ->assertJsonPath('player.display_name', $member->name);

            $this->postJson(role_route('admin.open-play-results.players.guest', [
                'openPlayResult' => $resultId,
            ]), [
                'name' => 'First guest',
                'email' => 'first-guest@example.test',
            ])->assertCreated()
                ->assertJsonPath('player.display_name', 'First guest');

            $this->postJson(role_route('admin.open-play-results.players.guest', [
                'openPlayResult' => $resultId,
            ]), [
                'name' => 'Second guest',
                'email' => 'second-guest@example.test',
            ])->assertCreated()
                ->assertJsonPath('player.display_name', 'Second guest');

            $this->assertDatabaseCount('open_play_result_players', 3);
        } finally {
            $this->travelBack();
        }
    }

    public function test_add_player_endpoints_reject_duplicate_members_and_guest_email_conflicts(): void
    {
        $admin = $this->actor('admin');
        $result = $this->makeResult($admin, [
            'block_date' => '2030-01-01',
            'start_time' => '19:00:00',
            'end_time' => '23:00:00',
        ]);
        $member = $this->actor('user');
        $this->profile($member);
        $this->signInForRole($admin, 'admin');

        $memberUrl = role_route('admin.open-play-results.players.account', [
            'openPlayResult' => $result->id,
            'player' => $member->user_id,
        ]);
        $this->postJson($memberUrl)->assertCreated();
        $this->postJson($memberUrl)->assertUnprocessable()
            ->assertJsonPath('errors.player.0', 'This member is already in this open play.');

        $guestUrl = role_route('admin.open-play-results.players.guest', [
            'openPlayResult' => $result->id,
        ]);
        $this->postJson($guestUrl, [
            'name' => 'Duplicate roster account',
            'email' => $member->email,
        ])->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'This email is already in this open play.');

        $emailResult = $this->makeResult($admin, [
            'block_date' => '2030-01-01',
            'start_time' => '19:00:00',
            'end_time' => '23:00:00',
        ]);
        $memberWithRosterEmail = $this->actor('user');
        $this->profile($memberWithRosterEmail);
        $sameEmailGuest = $this->player($emailResult, null, 0, 0, 'Another legacy guest');
        $sameEmailGuest->update(['guest_email' => $memberWithRosterEmail->email]);
        $this->postJson(role_route('admin.open-play-results.players.account', [
            'openPlayResult' => $emailResult->id,
            'player' => $memberWithRosterEmail->user_id,
        ]))->assertUnprocessable()
            ->assertJsonPath('errors.player.0', 'This member is already in this open play.');
    }

    public function test_guest_add_requires_valid_email_and_rejects_duplicates_registered_accounts_and_email_names(): void
    {
        $admin = $this->actor('admin');
        $result = $this->makeResult($admin, [
            'block_date' => '2030-01-01',
            'start_time' => '19:00:00',
            'end_time' => '23:00:00',
        ]);
        $rosteredAccount = $this->actor('user');
        $this->profile($rosteredAccount);
        $this->player($result, $rosteredAccount, 0, 0);
        $registeredElsewhere = $this->actor('user');
        $this->profile($registeredElsewhere);
        $this->signInForRole($admin, 'admin');
        $guestUrl = role_route('admin.open-play-results.players.guest', [
            'openPlayResult' => $result->id,
        ]);
        $this->postJson($guestUrl, [
            'email' => 'missing-name@example.test',
        ])->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->postJson($guestUrl, ['name' => 'Guest without email'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
        $this->postJson($guestUrl, [
            'name' => 'Guest with invalid email',
            'email' => 'not-an-email',
        ])->assertUnprocessable()->assertJsonValidationErrors(['email']);
        $this->postJson($guestUrl, [
            'name' => 'craigfrenan0@gmail.com',
            'email' => 'valid-contact@example.test',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'Enter the guest name, not an email address.');

        $this->postJson($guestUrl, [
            'name' => 'Roster account email',
            'email' => $rosteredAccount->email,
        ])->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'This email is already in this open play.');
        $this->postJson($guestUrl, [
            'name' => 'Registered elsewhere',
            'email' => $registeredElsewhere->email,
        ])->assertUnprocessable()
            ->assertJsonPath(
                'errors.email.0',
                'This email belongs to a registered account. Add them as a member.',
            );
        $this->postJson($guestUrl, [
            'name' => 'Invalid phone',
            'email' => 'invalid-phone@example.test',
            'phone' => str_repeat('1', 21),
        ])->assertUnprocessable()->assertJsonValidationErrors(['phone']);

        $added = $this->postJson($guestUrl, [
            'name' => 'Craig Walk-in',
            'email' => '  Walk-In@Example.test  ',
        ])->assertCreated()
            ->assertJsonPath('player.display_name', 'Craig Walk-in');
        $this->assertStringNotContainsString('Walk-In@Example.test', $added->getContent());
        $this->assertDatabaseHas('open_play_result_players', [
            'id' => $added->json('player.id'),
            'guest_email' => 'Walk-In@Example.test',
            'guest_phone' => null,
        ]);
        $this->postJson($guestUrl, [
            'name' => 'Email duplicate',
            'email' => ' walk-in@example.TEST ',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'This email is already in this open play.');
    }

    public function test_draft_save_rejects_guest_emails_that_duplicate_an_account_in_the_roster(): void
    {
        $admin = $this->actor('admin');
        $result = $this->makeResult($admin, [
            'block_date' => '2030-01-01',
            'start_time' => '19:00:00',
            'end_time' => '23:00:00',
        ]);
        $member = $this->actor('user');
        $this->profile($member);
        $memberPlayer = $this->player($result, $member, 0, 0);
        $guest = $this->player($result, null, 0, 0, 'Guest');
        $guest->update(['guest_email' => 'old-guest@example.test']);
        $this->signInForRole($admin, 'admin');

        $response = $this->patchJson(role_route('admin.open-play-results.draft.update', [
            'openPlayResult' => $result->id,
        ]), [
            'players' => [
                ['id' => $memberPlayer->id, 'wins' => 0, 'losses' => 0],
                [
                    'id' => $guest->id,
                    'wins' => 0,
                    'losses' => 0,
                    'guest_email' => ' '.$member->email.' ',
                ],
            ],
        ]);
        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['players.1.guest_email']);
        $this->assertSame(
            'This email is already in this open play.',
            $response->json('errors')['players.1.guest_email'][0] ?? null,
        );
    }

    public function test_walk_in_guest_is_in_roster_event_players_joined_count_and_capacity_source(): void
    {
        $admin = $this->actor('admin');
        $court = $this->court();
        $block = $this->block($admin, $court->id, [
            'block_date' => '2020-05-10',
            'start_time' => '19:00:00',
            'end_time' => '23:00:00',
            'max_players' => 2,
        ]);
        $member = $this->actor('user');
        $booking = $this->booking($court, $member, 'paid', 'Booked member', '19:00', '20:00');
        $booking->update(['court_block_id' => $block->id]);
        $result = app(OpenPlayResultService::class)->createFromBlock($block, $admin);
        $result->players->first()->update(['display_name' => 'Roster member name']);
        $this->signInForRole($admin, 'admin');

        $added = $this->postJson(role_route('admin.open-play-results.players.guest', [
            'openPlayResult' => $result->id,
        ]), [
            'name' => 'Walk-in guest',
            'email' => 'walk-in@example.test',
        ])->assertCreated()
            ->assertJsonPath('participant_count', 2)
            ->assertJsonFragment(['name' => 'Walk-in guest']);

        $players = $result->fresh()->players;
        $participants = $added->json('participants');
        $availability = app(OpenPlayAvailability::class);
        $calendar = app(AdminBookingsCalendarData::class)->forRange(
            Carbon::parse('2020-05-10', 'Asia/Manila'),
            Carbon::parse('2020-05-10', 'Asia/Manila'),
        );
        $calendarBlock = collect($calendar['blocks'])->firstWhere('id', $block->id);

        $this->assertCount(2, $players);
        $this->assertCount(2, $participants);
        $this->assertSame(2, $availability->joined($block, (int) $court->id));
        $this->assertSame(2, $calendarBlock['participant_count']);
        $this->assertCount(2, $calendarBlock['participants']);
        $this->assertContains('Roster member name', array_column($calendarBlock['participants'], 'name'));
        $this->assertContains('Walk-in guest', array_column($calendarBlock['participants'], 'name'));
        $this->assertStringNotContainsString('walk-in@example.test', json_encode($calendarBlock));
    }

    public function test_staff_adds_before_cutoff_and_is_rejected_at_60_and_59_minutes(): void
    {
        $staff = $this->actor();
        $member = $this->actor('user');
        $this->profile($member);
        $cutoffMinutes = config('open_play_ranks.staff_add_cutoff_minutes');
        $this->assertSame(60, $cutoffMinutes);

        foreach ([61 => true, 60 => false, 59 => false] as $minutesBeforeCutoff => $allowed) {
            $start = Carbon::parse('2030-01-02 14:00:00', 'Asia/Manila');
            $this->travelTo($start->copy()->subMinutes($minutesBeforeCutoff));
            $this->signInForRole($staff, 'staff');
            try {
                $result = $this->makeResult($staff, [
                    'block_date' => '2030-01-02',
                    'start_time' => '14:00:00',
                    'end_time' => '15:00:00',
                ]);
                $draftUrl = role_route('admin.open-play-results.draft.update', [
                    'openPlayResult' => $result->id,
                ]);
                $this->patchJson($draftUrl, ['players' => []])->assertOk();
                $memberResponse = $this->postJson(role_route('admin.open-play-results.players.account', [
                    'openPlayResult' => $result->id,
                    'player' => $member->user_id,
                ]));
                $guestResponse = $this->postJson(role_route('admin.open-play-results.players.guest', [
                    'openPlayResult' => $result->id,
                ]), [
                    'name' => 'Boundary guest',
                    'email' => "boundary-{$minutesBeforeCutoff}@example.test",
                ]);

                if ($allowed) {
                    $memberResponse->assertCreated();
                    $guestResponse->assertCreated();
                } else {
                    $memberResponse->assertForbidden()
                        ->assertJsonPath('message', 'Adding players is closed to staff starting 60 minutes before the open play start (2:00 PM).');
                    $guestResponse->assertForbidden()
                        ->assertJsonPath('message', 'Adding players is closed to staff starting 60 minutes before the open play start (2:00 PM).');
                    $this->patchJson($draftUrl, [
                        'players' => [['id' => 999999, 'wins' => 0, 'losses' => 0]],
                    ])->assertForbidden();
                }
            } finally {
                $this->travelBack();
            }
        }
    }

    public function test_owner_and_admin_can_add_members_and_guests_inside_the_window_and_after_start(): void
    {
        foreach (['owner', 'admin'] as $role) {
            foreach ([
                'inside' => '2030-01-03 13:30:00',
                'after start' => '2030-01-03 14:01:00',
            ] as $scenario => $now) {
                $actor = $this->actor($role);
                $member = $this->actor('user');
                $this->profile($member);
                $result = $this->makeResult($actor, [
                    'block_date' => '2030-01-03',
                    'start_time' => '14:00:00',
                    'end_time' => '15:00:00',
                ]);
                $this->travelTo(Carbon::parse($now, 'Asia/Manila'));
                $this->signInForRole($actor, $role);

                try {
                    $this->postJson(role_route('admin.open-play-results.players.account', [
                        'openPlayResult' => $result->id,
                        'player' => $member->user_id,
                    ]))->assertCreated();

                    $this->postJson(role_route('admin.open-play-results.players.guest', [
                        'openPlayResult' => $result->id,
                    ]), [
                        'name' => 'No reason guest',
                        'email' => 'no-reason-'.str_replace(' ', '-', $scenario)."-{$role}@example.test",
                    ])->assertCreated()
                        ->assertJsonPath('player.display_name', 'No reason guest');
                } finally {
                    $this->travelBack();
                }
            }
        }
    }

    public function test_finalized_leaderboard_orders_placements_and_lists_unplaced_players(): void
    {
        config(['open_play_ranks.minimum_tokens_for_placement' => 3]);
        $staff = $this->actor();
        $member = $this->actor('user');
        $profile = $this->profile($member);
        $result = $this->makeResult($staff);
        $champion = $this->player($result, $member, 9, 4, profile: $profile);
        $guestRunner = $this->player($result, null, 8, 2, 'Guest Runner');
        $higherWinTie = $this->player($result, $this->actor('user'), 7, 0);
        $lowerWinTie = $this->player($result, $this->actor('user'), 7, 1);
        $unplaced = $this->player($result, null, 2, 0, 'No placement');
        $service = app(OpenPlayResultService::class);
        $service->adjustTokens($result, $higherWinTie, 1, 'Recorded bonus.', $staff);
        $service->adjustTokens($result, $lowerWinTie, 1, 'Recorded bonus.', $staff);
        $service->finalize($result, $staff);
        $this->signInForRole($staff, 'staff');

        $response = $this->getJson(role_route('admin.open-play-results.show-result', [
            'openPlayResult' => $result->id,
        ]))->assertOk();

        $this->assertSame(
            [$champion->id, $guestRunner->id, $higherWinTie->id, $lowerWinTie->id],
            array_column($response->json('result.leaderboard.ranked'), 'id'),
        );
        $this->assertSame([9, 8, 8, 8], array_column($response->json('result.leaderboard.ranked'), 'effective_tokens'));
        $this->assertSame([9, 8, 7, 7], array_column($response->json('result.leaderboard.ranked'), 'wins'));
        $this->assertSame([4, 2, 0, 1], array_column($response->json('result.leaderboard.ranked'), 'losses'));
        $this->assertSame([$unplaced->id], array_column($response->json('result.leaderboard.also_played'), 'id'));
        $this->assertSame('guest', $response->json('result.leaderboard.ranked.1.player_type'));
        $this->assertSame('intermediate', $response->json('result.leaderboard.ranked.0.level_after'));
    }

    public function test_customers_and_guests_cannot_read_finalized_leaderboards(): void
    {
        $staff = $this->actor();
        $result = $this->makeResult($staff);
        $this->player($result, null, 1, 0, 'Guest Player');
        app(OpenPlayResultService::class)->finalize($result, $staff);
        $this->signInForRole($staff, 'staff');
        $url = role_route('admin.open-play-results.show-result', [
            'openPlayResult' => $result->id,
        ]);
        $customer = $this->actor('user');
        Auth::shouldUse('web');
        $this->actingAs($customer, 'web');
        $this->getJson($url)->assertUnauthorized();

        Auth::logout();
        $this->app['auth']->forgetGuards();
        Auth::shouldUse('web');
        $this->getJson($url)->assertUnauthorized();
    }

    public function test_any_court_label_and_snapshot_survive_deleting_the_calendar_block(): void
    {
        $staff = $this->actor();
        $block = $this->block($staff, null, ['court_id' => null]);
        $result = app(OpenPlayResultService::class)->createFromBlock($block, $staff);

        $block->delete();

        $this->assertDatabaseHas('open_play_results', [
            'id' => $result->id,
            'court_block_id' => null,
            'open_play_date' => '2020-05-10',
            'start_time' => '19:00:00',
            'end_time' => '23:00:00',
            'court_label' => 'Any court',
        ]);
    }

    public function test_finalize_promotes_a_member_once_and_records_auditable_history(): void
    {
        $staff = $this->actor();
        $member = $this->actor('user');
        $profile = $this->profile($member);
        $result = $this->makeResult($staff);
        $player = $this->player($result, $member, 8, 2, profile: $profile);

        app(OpenPlayResultService::class)->finalize($result, $staff);
        app(OpenPlayResultService::class)->finalize($result->refresh(), $staff);

        $this->assertSame('intermediate', $profile->refresh()->skill_level);
        $this->assertSame(0, $profile->podium_progress);
        $this->assertSame(8, $player->refresh()->effective_tokens);
        $this->assertSame(1, $player->placement);
        $this->assertDatabaseCount('membership_skill_level_history', 1);
        $this->assertDatabaseHas('membership_skill_level_history', [
            'membership_profile_id' => $profile->id,
            'level_before' => 'beginner',
            'level_after' => 'intermediate',
            'change_type' => 'promotion',
        ]);
    }

    public function test_podium_progress_requires_the_snapshotted_number_of_podiums(): void
    {
        config(['open_play_ranks.podiums_per_level' => 2]);
        $staff = $this->actor();
        $member = $this->actor('user');
        $profile = $this->profile($member);
        $result = $this->makeResult($staff);
        config(['open_play_ranks.podiums_per_level' => 1]);
        $this->player($result, $member, 3, 0, profile: $profile);

        app(OpenPlayResultService::class)->finalize($result, $staff);

        $this->assertSame(2, $result->podiums_per_level);
        $this->assertSame('beginner', $profile->refresh()->skill_level);
        $this->assertSame(1, $profile->podium_progress);
        $this->assertDatabaseCount('membership_skill_level_history', 0);
    }

    public function test_minimum_tokens_is_snapshotted_and_zero_or_below_threshold_has_no_placement(): void
    {
        config(['open_play_ranks.minimum_tokens_for_placement' => 3]);
        $staff = $this->actor();
        $result = $this->makeResult($staff);
        config(['open_play_ranks.minimum_tokens_for_placement' => 0]);
        $below = $this->player($result, null, 2, 0, 'Below threshold');
        $qualifier = $this->player($result, null, 3, 0, 'Qualifier');
        $zero = $this->player($result, null, 0, 0, 'Zero');

        $calculation = app(OpenPlayPlacementService::class)->calculate($result);

        $this->assertSame(3, $result->minimum_tokens_for_placement);
        $this->assertNull($calculation['players'][$below->id]['placement']);
        $this->assertSame(1, $calculation['players'][$qualifier->id]['placement']);
        $this->assertNull($calculation['players'][$zero->id]['placement']);
    }

    public function test_token_adjustments_are_reasoned_and_included_in_effective_tokens(): void
    {
        $staff = $this->actor();
        $result = $this->makeResult($staff);
        $player = $this->player($result, null, 2, 1, 'Adjusted');
        $service = app(OpenPlayResultService::class);
        $service->adjustTokens($result, $player, 2, 'Staff correction for a missed win.', $staff);

        $calculation = app(OpenPlayPlacementService::class)->calculate($result);

        $this->assertSame(4, $calculation['players'][$player->id]['effective_tokens']);
        $this->assertSame('Staff correction for a missed win.', $player->tokenAdjustments()->firstOrFail()->reason);
    }

    public function test_level_is_capped_at_competitive_without_accumulating_progress(): void
    {
        $staff = $this->actor();
        $member = $this->actor('user');
        $profile = $this->profile($member, 'competitive');
        $result = $this->makeResult($staff);
        $this->player($result, $member, 3, 0, profile: $profile);

        app(OpenPlayResultService::class)->finalize($result, $staff);

        $this->assertSame('competitive', $profile->refresh()->skill_level);
        $this->assertSame(0, $profile->podium_progress);
        $this->assertDatabaseCount('membership_skill_level_history', 0);
    }

    public function test_finalize_requires_a_time_strictly_after_the_open_play_end_in_manila(): void
    {
        $staff = $this->actor();
        $result = $this->makeResult($staff, [
            'block_date' => '2030-01-01',
            'start_time' => '19:00:00',
            'end_time' => '23:00:00',
        ]);
        foreach (['22:59:59', '23:00:00'] as $time) {
            $this->travelTo(Carbon::parse("2030-01-01 {$time}", 'Asia/Manila'));
            $rejected = false;
            try {
                app(OpenPlayResultService::class)->finalize($result, $staff);
            } catch (ValidationException) {
                $rejected = true;
            } finally {
                $this->travelBack();
            }
            $this->assertTrue($rejected, "Finalization should be rejected at {$time}.");
            $this->assertSame('draft', $result->refresh()->status);
        }
    }

    public function test_draft_save_updates_scores_and_requires_explicit_no_show_removal(): void
    {
        $staff = $this->actor();
        $result = $this->makeResult($staff);
        $active = $this->player($result, null, 1, 0, 'Active');
        $noShow = $this->player($result, null, 0, 0, 'No show');
        $service = app(OpenPlayResultService::class);

        $service->saveDraft($result, [
            ['id' => $active->id, 'wins' => 3, 'losses' => 1],
            ['id' => $noShow->id, 'wins' => 0, 'losses' => 0, 'active' => false],
        ], $staff);
        $service->saveDraft($result->refresh(), [
            ['id' => $active->id, 'wins' => 4, 'losses' => 1],
        ], $staff);

        $this->assertSame(4, $active->refresh()->wins);
        $this->assertTrue($active->is_active);
        $this->assertFalse($noShow->refresh()->is_active);
    }

    public function test_attendance_saved_from_results_draft_excludes_player_from_placements(): void
    {
        $staff = $this->actor();
        $result = $this->makeResult($staff);
        $present = $this->player($result, null, 2, 0, 'Present player');
        $absent = $this->player($result, null, 4, 0, 'Absent player');
        $this->signInForRole($staff, 'staff');
        $draftUrl = role_route('admin.open-play-results.draft.update', [
            'openPlayResult' => $result->id,
        ]);

        $response = $this->patchJson($draftUrl, [
            'players' => [
                ['id' => $present->id, 'wins' => 2, 'losses' => 0, 'active' => true],
                ['id' => $absent->id, 'wins' => 4, 'losses' => 0, 'active' => false],
            ],
        ])->assertOk();
        $responsePlayers = collect($response->json('result.players'))->keyBy('id');
        $this->assertTrue($responsePlayers[$present->id]['is_active']);
        $this->assertFalse($responsePlayers[$absent->id]['is_active']);

        $this->assertTrue($present->refresh()->is_active);
        $this->assertFalse($absent->refresh()->is_active);
        $placements = app(OpenPlayPlacementService::class)->calculate($result->refresh())['players'];
        $this->assertSame(1, $placements[$present->id]['placement']);
        $this->assertArrayNotHasKey($absent->id, $placements);

        $response = $this->patchJson($draftUrl, [
            'players' => [
                ['id' => $present->id, 'wins' => 2, 'losses' => 0, 'active' => true],
                ['id' => $absent->id, 'wins' => 4, 'losses' => 0, 'active' => true],
            ],
        ])->assertOk();
        $responsePlayers = collect($response->json('result.players'))->keyBy('id');
        $this->assertTrue($responsePlayers[$absent->id]['is_active']);

        $placements = app(OpenPlayPlacementService::class)->calculate($result->refresh())['players'];
        $this->assertSame(1, $placements[$absent->id]['placement']);
        $this->assertSame(2, $placements[$present->id]['placement']);
    }

    public function test_guest_contact_edits_are_role_scoped_private_and_hidden_from_result_payloads(): void
    {
        foreach (['staff', 'owner', 'admin'] as $role) {
            $actor = $this->actor($role);
            $result = $this->makeResult($actor, [
                'block_date' => '2030-01-05',
                'start_time' => '14:00:00',
                'end_time' => '15:00:00',
            ]);
            $guest = $this->player($result, null, 0, 0, 'Guest contact');
            $this->travelTo(Carbon::parse('2030-01-05 12:59:00', 'Asia/Manila'));
            $this->signInForRole($actor, $role);

            try {
                $response = $this->patchJson(role_route('admin.open-play-results.draft.update', [
                    'openPlayResult' => $result->id,
                ]), [
                    'players' => [[
                        'id' => $guest->id,
                        'display_name' => 'Guest with contact',
                        'wins' => 1,
                        'losses' => 0,
                        'guest_email' => "private-{$role}@example.test",
                        'guest_phone' => '+639171234567',
                    ]],
                ])->assertOk();

                $this->assertStringNotContainsString("private-{$role}@example.test", $response->getContent());
                $this->assertStringNotContainsString('+639171234567', $response->getContent());
                $this->assertSame("private-{$role}@example.test", $guest->refresh()->guest_email);
                $this->assertSame('+639171234567', $guest->guest_phone);

                $showResponse = $this->getJson(role_route('admin.open-play-results.show', [
                    'courtBlock' => $result->court_block_id,
                ]))->assertOk();
                $this->assertStringNotContainsString("private-{$role}@example.test", $showResponse->getContent());
                $this->assertStringNotContainsString('+639171234567', $showResponse->getContent());

                $leaderboardResponse = $this->getJson(role_route('admin.open-play-results.show-result', [
                    'openPlayResult' => $result->id,
                ]))->assertOk();
                $this->assertStringNotContainsString("private-{$role}@example.test", $leaderboardResponse->getContent());
                $this->assertStringNotContainsString('+639171234567', $leaderboardResponse->getContent());

                $contactResponse = $this->getJson(role_route('admin.open-play-results.players.guest-contact.show', [
                    'openPlayResult' => $result->id,
                    'player' => $guest->id,
                ]));
                $contactResponse->assertOk()
                    ->assertJsonPath('contact.email', "private-{$role}@example.test")
                    ->assertJsonPath('contact.phone', '+639171234567');
                $this->assertStringContainsString('private', $contactResponse->headers->get('Cache-Control'));
                $this->assertStringContainsString('no-store', $contactResponse->headers->get('Cache-Control'));
            } finally {
                $this->travelBack();
            }
        }
    }

    public function test_guest_contact_lock_rejects_mixed_changes_at_and_after_cutoff_for_every_role(): void
    {
        foreach (['staff', 'owner', 'admin'] as $role) {
            $actor = $this->actor($role);
            $result = $this->makeResult($actor, [
                'block_date' => '2030-01-06',
                'start_time' => '14:00:00',
                'end_time' => '15:00:00',
            ]);
            $guest = $this->player($result, null, 0, 0, 'Original guest');
            $guest->update([
                'guest_email' => "before-{$role}@example.test",
                'guest_phone' => '09171234567',
            ]);

            try {
                $this->travelTo(Carbon::parse('2030-01-06 12:59:00', 'Asia/Manila'));
                $this->signInForRole($actor, $role);
                $this->patchJson(role_route('admin.open-play-results.draft.update', [
                    'openPlayResult' => $result->id,
                ]), [
                    'players' => [[
                        'id' => $guest->id,
                        'display_name' => 'Updated before lock',
                        'wins' => 1,
                        'losses' => 2,
                        'guest_email' => "allowed-{$role}@example.test",
                        'guest_phone' => '+639171234567',
                    ]],
                ])->assertOk();

                $expectedDisplayName = 'Updated before lock';
                $expectedWins = 1;
                foreach ([60, 59, -1] as $minutesBeforeStart) {
                    $this->travelTo(Carbon::parse('2030-01-06 14:00:00', 'Asia/Manila')
                        ->subMinutes($minutesBeforeStart));
                    $this->signInForRole($actor, $role);
                    $lockedResponse = $this->patchJson(role_route('admin.open-play-results.draft.update', [
                        'openPlayResult' => $result->id,
                    ]), [
                        'players' => [[
                            'id' => $guest->id,
                            'display_name' => "Must not save {$minutesBeforeStart}",
                            'wins' => 3,
                            'losses' => 4,
                            'guest_email' => "locked-{$role}-{$minutesBeforeStart}@example.test",
                            'guest_phone' => '+639189876543',
                        ]],
                    ])->assertUnprocessable()
                        ->assertJsonValidationErrors([
                            'players.0.guest_email',
                            'players.0.guest_phone',
                        ]);
                    $errors = $lockedResponse->json('errors');
                    $this->assertStringContainsString('email is locked', $errors['players.0.guest_email'][0]);
                    $this->assertStringContainsString('phone is locked', $errors['players.0.guest_phone'][0]);
                    $this->assertSame($expectedDisplayName, $guest->refresh()->display_name);
                    $this->assertSame($expectedWins, $guest->wins);
                    $this->assertSame("allowed-{$role}@example.test", $guest->guest_email);
                    $this->assertSame('+639171234567', $guest->guest_phone);

                    $this->patchJson(role_route('admin.open-play-results.draft.update', [
                        'openPlayResult' => $result->id,
                    ]), [
                        'players' => [[
                            'id' => $guest->id,
                            'display_name' => "Allowed score update {$minutesBeforeStart}",
                            'wins' => 5,
                            'losses' => 6,
                        ]],
                    ])->assertOk();
                    $expectedDisplayName = "Allowed score update {$minutesBeforeStart}";
                    $expectedWins = 5;
                    $this->assertSame($expectedDisplayName, $guest->refresh()->display_name);
                    $this->assertSame(5, $guest->wins);
                    $this->assertSame(6, $guest->losses);
                }
            } finally {
                $this->travelBack();
            }
        }
    }

    public function test_member_name_edit_changes_only_the_result_snapshot(): void
    {
        $staff = $this->actor();
        $member = $this->actor('user');
        $profile = $this->profile($member);
        $result = $this->makeResult($staff);
        $entry = $this->player($result, $member, 0, 0, profile: $profile);

        $this->signInForRole($staff, 'staff');
        $this->patchJson(role_route('admin.open-play-results.draft.update', [
            'openPlayResult' => $result->id,
        ]), [
            'players' => [[
                'id' => $entry->id,
                'display_name' => 'Result-only display name',
                'wins' => 2,
                'losses' => 1,
            ]],
        ])->assertOk()
            ->assertJsonPath('result.players.0.display_name', 'Result-only display name');

        $this->assertSame('Result-only display name', $entry->refresh()->display_name);
        $this->assertSame($member->name, $member->refresh()->name);
        $this->assertSame($member->name, $profile->refresh()->contact_name);
    }

    public function test_invalid_guest_contacts_and_finalized_draft_edits_are_rejected(): void
    {
        $staff = $this->actor();
        $result = $this->makeResult($staff, [
            'block_date' => '2030-01-08',
            'start_time' => '14:00:00',
            'end_time' => '15:00:00',
        ]);
        $guest = $this->player($result, null, 0, 0, 'Validation guest');
        $this->travelTo(Carbon::parse('2030-01-08 12:00:00', 'Asia/Manila'));
        $this->signInForRole($staff, 'staff');

        try {
            $draftUrl = role_route('admin.open-play-results.draft.update', [
                'openPlayResult' => $result->id,
            ]);
            $this->patchJson($draftUrl, [
                'players' => [[
                    'id' => $guest->id,
                    'wins' => 0,
                    'losses' => 0,
                    'guest_email' => 'not-an-email',
                    'guest_phone' => 'abc',
                ]],
            ])->assertUnprocessable()
                ->assertJsonValidationErrors(['players.0.guest_email', 'players.0.guest_phone']);

            $result->update(['status' => 'finalized']);
            $this->patchJson($draftUrl, [
                'players' => [[
                    'id' => $guest->id,
                    'display_name' => 'Cannot edit finalized',
                    'wins' => 1,
                    'losses' => 0,
                ]],
            ])->assertUnprocessable()
                ->assertJsonValidationErrors(['result']);
        } finally {
            $this->travelBack();
        }
    }

    public function test_guest_contact_unique_index_and_guest_only_constraint_are_enforced(): void
    {
        $staff = $this->actor();
        $member = $this->actor('user');
        $result = $this->makeResult($staff, [
            'block_date' => '2030-01-07',
            'start_time' => '14:00:00',
            'end_time' => '15:00:00',
        ]);
        $firstGuest = $this->player($result, null, 0, 0, 'First guest');
        $secondGuest = $this->player($result, null, 0, 0, 'Second guest');
        $account = $this->player($result, $member, 0, 0);
        $firstGuest->update(['guest_email' => 'Duplicate@example.test']);

        $this->travelTo(Carbon::parse('2030-01-07 12:00:00', 'Asia/Manila'));
        $this->signInForRole($staff, 'staff');
        try {
            $this->patchJson(role_route('admin.open-play-results.draft.update', [
                'openPlayResult' => $result->id,
            ]), [
                'players' => [
                    ['id' => $firstGuest->id, 'wins' => 0, 'losses' => 0, 'guest_email' => 'Duplicate@example.test'],
                    ['id' => $secondGuest->id, 'wins' => 0, 'losses' => 0, 'guest_email' => 'duplicate@example.test'],
                ],
            ])->assertUnprocessable()
                ->assertJsonValidationErrors(['players.1.guest_email']);
        } finally {
            $this->travelBack();
        }

        try {
            $secondGuest->update(['guest_email' => 'duplicate@example.test']);
            $this->fail('The case-insensitive unique index should reject duplicate guest emails.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString(
                'open_play_result_players_result_guest_email_unique',
                $exception->getMessage(),
            );
        }

        try {
            $account->update(['guest_phone' => '09171234567']);
            $this->fail('The guest-only check should reject contact details on accounts.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('guest contact fields are invalid', $exception->getMessage());
        }
    }

    public function test_staff_can_score_remove_resolve_ties_and_finalize_after_add_cutoff(): void
    {
        $staff = $this->actor();
        $result = $this->makeResult($staff, [
            'block_date' => '2030-01-04',
            'start_time' => '14:00:00',
            'end_time' => '15:00:00',
        ]);
        $first = $this->player($result, null, 0, 0, 'First');
        $second = $this->player($result, null, 0, 0, 'Second');
        $noShow = $this->player($result, null, 0, 0, 'No show');
        $this->travelTo(Carbon::parse('2030-01-04 13:30:00', 'Asia/Manila'));
        $this->signInForRole($staff, 'staff');

        try {
            $this->patchJson(role_route('admin.open-play-results.draft.update', [
                'openPlayResult' => $result->id,
            ]), [
                'players' => [
                    ['id' => $first->id, 'wins' => 2, 'losses' => 0],
                    ['id' => $second->id, 'wins' => 2, 'losses' => 0],
                    ['id' => $noShow->id, 'wins' => 0, 'losses' => 0, 'active' => false],
                ],
            ])->assertOk();

            $this->postJson(role_route('admin.open-play-results.players.adjustments', [
                'openPlayResult' => $result->id,
                'player' => $noShow->id,
            ]), ['delta' => 1, 'reason' => 'Staff adjustment'])->assertCreated();

            $this->postJson(role_route('admin.open-play-results.ties', [
                'openPlayResult' => $result->id,
            ]), [
                'player_ids' => [$first->id, $second->id],
                'reason' => 'Staff tie decision',
            ])->assertOk();

            $this->travelTo(Carbon::parse('2030-01-04 15:01:00', 'Asia/Manila'));
            $this->postJson(role_route('admin.open-play-results.finalize', [
                'openPlayResult' => $result->id,
            ]))->assertOk()
                ->assertJsonPath('result.status', 'finalized');

            $this->assertFalse($noShow->refresh()->is_active);
        } finally {
            $this->travelBack();
        }
    }

    public function test_unresolved_podium_tie_blocks_finalize_until_a_reasoned_manual_order_is_saved(): void
    {
        $staff = $this->actor();
        $result = $this->makeResult($staff);
        $first = $this->player($result, $this->actor('user'), 2, 1);
        $second = $this->player($result, null, 2, 1, 'Guest Two');
        $service = app(OpenPlayResultService::class);

        try {
            $service->finalize($result, $staff);
            $this->fail('An unresolved podium tie must prevent finalization.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('ties', $exception->errors());
        }

        $this->assertSame('draft', $result->refresh()->status);
        $service->resolveTie($result, [$second->id, $first->id], 'Staff decision after the match.', $staff);
        $service->finalize($result->refresh(), $staff);

        $this->assertSame(1, $second->refresh()->placement);
        $this->assertSame(2, $first->refresh()->placement);
        $this->assertSame('Staff decision after the match.', $second->tie_decision_reason);
    }

    public function test_staff_can_raise_but_cannot_lower_a_skill_level(): void
    {
        $staff = $this->actor();
        $member = $this->actor('user');
        $profile = $this->profile($member, 'beginner');
        $levels = app(MembershipSkillLevelService::class);

        $levels->changeLevel($profile, 'intermediate', 'Won a staff assessment.', $staff);
        $this->assertSame('intermediate', $profile->refresh()->skill_level);
        $this->assertDatabaseHas('membership_skill_level_history', [
            'membership_profile_id' => $profile->id,
            'change_type' => 'manual',
            'level_before' => 'beginner',
            'level_after' => 'intermediate',
        ]);

        try {
            $levels->changeLevel($profile, 'beginner', 'Correction.', $staff);
            $this->fail('Staff cannot lower a skill level.');
        } catch (AuthorizationException) {
            $this->assertSame('intermediate', $profile->refresh()->skill_level);
        }
    }

    public function test_correction_flags_manual_review_and_preserves_a_later_level_change(): void
    {
        $owner = $this->actor('owner');
        $member = $this->actor('user');
        $profile = $this->profile($member);
        $result = $this->makeResult($owner);
        $player = $this->player($result, $member, 4, 0, profile: $profile);
        $service = app(OpenPlayResultService::class);
        $service->finalize($result, $owner);
        app(MembershipSkillLevelService::class)->changeLevel($profile, 'advanced', 'Owner review.', $owner);

        $revision = $service->correct($result->refresh(), [[
            'id' => $player->id,
            'wins' => 3,
            'losses' => 1,
        ]], 'Correcting a score entry.', $owner);

        $this->assertInstanceOf(OpenPlayResultRevision::class, $revision);
        $this->assertTrue($revision->needs_manual_review);
        $this->assertSame('advanced', $profile->refresh()->skill_level);
        $this->assertTrue($player->refresh()->needs_manual_review);
        $this->assertSame(1, $revision->revision_number);
        $this->assertSame('Correcting a score entry.', $revision->reason);
        $this->assertDatabaseHas('membership_skill_level_history', [
            'membership_profile_id' => $profile->id,
            'level_after' => 'advanced',
            'change_type' => 'manual',
        ]);
    }

    public function test_safe_correction_reverses_the_old_promotion_and_recomputes_that_result(): void
    {
        config(['open_play_ranks.minimum_tokens_for_placement' => 5]);
        $owner = $this->actor('owner');
        $member = $this->actor('user');
        $profile = $this->profile($member);
        $result = $this->makeResult($owner);
        $player = $this->player($result, $member, 5, 0, profile: $profile);
        $service = app(OpenPlayResultService::class);
        $service->finalize($result, $owner);
        config(['open_play_ranks.minimum_tokens_for_placement' => 0]);

        $revision = $service->correct($result->refresh(), [[
            'id' => $player->id,
            'wins' => 0,
            'losses' => 1,
        ]], 'The recorded wins were incorrect.', $owner);

        $this->assertFalse($revision->needs_manual_review);
        $this->assertSame('beginner', $profile->refresh()->skill_level);
        $this->assertSame(0, $profile->podium_progress);
        $this->assertSame(0, $player->refresh()->effective_tokens);
        $this->assertNull($player->placement);
        $this->assertSame(2, MembershipSkillLevelHistory::query()->count());
    }

    public function test_admin_using_switch_access_is_rejected_by_result_write_authorization(): void
    {
        $admin = $this->actor('admin');
        $result = $this->makeResult($admin);
        $guest = $this->player($result, null, 0, 0, 'View-as guest');
        $member = $this->actor('user');
        $this->profile($member);
        Auth::shouldUse(config('auth.multi_guard') ? 'admin' : 'web');
        $request = Request::create('/');
        $request->setUserResolver(fn () => $admin);
        $session = app('session')->driver();
        $session->put(GuardSessionState::key('view_as'), 'admin');
        $request->setLaravelSession($session);

        try {
            app(OpenPlayResultAuthorization::class)->assertCanWrite($admin, false, $request);
            $this->fail('An admin using Switch access must not write open-play results.');
        } catch (AuthorizationException $exception) {
            $this->assertStringContainsString('Switch access', $exception->getMessage());
        }

        $this->actingAs($admin)->withSession([
            GuardSessionState::key('view_as') => 'admin',
            'mfa_passed_at' => now()->timestamp,
            'mfa_passed_user_id' => $admin->user_id,
            'access_version_user_id' => $admin->user_id,
            'access_version' => 1,
        ]);
        $this->getJson(role_route('admin.open-play-results.show', [
            'courtBlock' => $result->court_block_id,
        ]))->assertOk()
            ->assertJsonPath('write_disabled', true)
            ->assertJsonPath('read_only_message', 'Admin view-as is read-only. Switch back to your admin view to record results.');
        $this->postJson(role_route('admin.open-play-results.finalize', [
            'openPlayResult' => $result->id,
        ]))->assertForbidden();
        $this->postJson(role_route('admin.open-play-results.players.account', [
            'openPlayResult' => $result->id,
            'player' => $member->user_id,
        ]))->assertForbidden();
        $this->postJson(role_route('admin.open-play-results.players.guest', [
            'openPlayResult' => $result->id,
        ]), [
            'name' => 'View-as guest',
            'email' => 'view-as-guest@example.test',
        ])->assertForbidden();
        $this->patchJson(role_route('admin.open-play-results.draft.update', [
            'openPlayResult' => $result->id,
        ]), ['players' => []])->assertForbidden();
        $this->patchJson(role_route('admin.open-play-results.draft.update', [
            'openPlayResult' => $result->id,
        ]), [
            'players' => [[
                'id' => $guest->id,
                'wins' => 0,
                'losses' => 0,
                'guest_email' => 'view-as@example.test',
            ]],
        ])->assertForbidden();
    }

    public function test_guest_and_customer_roles_cannot_write_open_play_results(): void
    {
        $authorization = app(OpenPlayResultAuthorization::class);
        $owner = $this->actor('owner');
        $result = $this->makeResult($owner);
        $member = $this->actor('user');
        $this->profile($member);
        Auth::shouldUse(config('auth.multi_guard') ? 'staff' : 'web');
        $accountUrl = role_route('admin.open-play-results.players.account', [
            'openPlayResult' => $result->id,
            'player' => $member->user_id,
        ]);
        $guestUrl = role_route('admin.open-play-results.players.guest', [
            'openPlayResult' => $result->id,
        ]);

        $this->postJson($accountUrl)->assertUnauthorized();
        $this->postJson($guestUrl, [
            'name' => 'Unauthenticated guest',
            'email' => 'unauthenticated-guest@example.test',
        ])->assertUnauthorized();

        foreach (['user', 'guest'] as $role) {
            $actor = $this->actor($role);
            try {
                $authorization->assertCanWrite($actor);
                $this->fail("The {$role} role must not manage results.");
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }
        }

        $this->signInForRole($member, 'customer');
        $accountResponse = $this->postJson($accountUrl);
        $this->assertContains($accountResponse->status(), [401, 403]);
        $guestResponse = $this->postJson($guestUrl, [
            'name' => 'Customer guest',
            'email' => 'customer-guest@example.test',
        ]);
        $this->assertContains($guestResponse->status(), [401, 403]);
        $guest = $this->player($result, null, 0, 0, 'Customer edit target');
        $contactResponse = $this->patchJson(role_route('admin.open-play-results.draft.update', [
            'openPlayResult' => $result->id,
        ]), [
            'players' => [[
                'id' => $guest->id,
                'wins' => 0,
                'losses' => 0,
                'guest_phone' => '09171234567',
            ]],
        ]);
        $this->assertContains($contactResponse->status(), [401, 403]);
    }

    private function booking(
        Court $court,
        ?User $user,
        string $status,
        string $name,
        string $start,
        string $end,
    ): Booking {
        return Booking::query()->create([
            'user_id' => $user?->user_id,
            'customer_name' => $name,
            'contact_number' => '09170000000',
            'court_id' => $court->id,
            'date' => '2020-05-10',
            'start_time' => $start,
            'end_time' => $end,
            'source' => 'online',
            'status' => $status,
            'amount' => 150,
        ]);
    }

    private function signInForRole(User $user, string $role): void
    {
        $guard = config('auth.multi_guard') ? $role : 'web';
        Auth::shouldUse($guard);
        $suffix = config('auth.multi_guard') ? '_'.$guard : '';
        $this->actingAs($user, $guard)->withSession([
            'access_version_user_id'.$suffix => $user->user_id,
            'access_version'.$suffix => 1,
            'mfa_passed_at'.$suffix => now()->timestamp,
            'mfa_passed_user_id'.$suffix => $user->user_id,
        ]);
    }
}
