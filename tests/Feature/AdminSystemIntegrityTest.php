<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SystemIntegrityData;
use App\Services\SystemIntegrityOnlineUsers;
use App\Support\GuardSessionState;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AdminSystemIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['queue.default' => 'database']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_admin_can_view_the_integrity_page_but_other_roles_cannot_and_owner_overview_is_unchanged(): void
    {
        config(['cache.default' => 'database']);
        Cache::flush();

        $admin = $this->user('admin', ['mfa_enabled' => true, 'mfa_secret' => 'encrypted-test-secret']);
        $response = $this->signIn($admin)->get('/dashboard')->assertOk();
        $response->assertSee('Overview')
            ->assertSee('Security')
            ->assertSee('System health')
            ->assertSee('Updated at')
            ->assertSee('aria-label="Refresh"', false)
            ->assertSee('title="Refresh"', false)
            ->assertSee('refresh=1', false)
            ->assertSee('data-icon="refresh"', false)
            ->assertSee('data-icon="gauge"', false)
            ->assertSee('data-icon="trending-up"', false)
            ->assertSee('data-icon="alert"', false)
            ->assertSee('data-icon="people"', false)
            ->assertSee('data-icon="clock"', false)
            ->assertSee('data-icon="bar-chart"', false)
            ->assertSee('data-icon="pie"', false)
            ->assertSee('data-icon="shield"', false)
            ->assertSee('data-icon="database"', false)
            ->assertSee('Mean response · 5 min')
            ->assertSee('aria-label="Open Reports: Requests per minute"', false)
            ->assertSee('aria-label="Open Customers: users online"', false)
            ->assertSee('aria-label="Open Reports: Traffic panel"', false)
            ->assertSee('aria-label="Open Activity Logs"', false)
            ->assertSee('aria-label="Open Activity Logs: 5xx responses in the last 24 hours"', false)
            ->assertDontSee('>Refresh</a>', false)
            ->assertDontSee('<script src="https://', false)
            ->assertDontSee('<link rel="stylesheet" href="https://', false)
            ->assertDontSee('Total Income');

        $styles = file_get_contents(public_path('css/admin/system-integrity.css'));
        $this->assertIsString($styles);
        $this->assertStringContainsString('@media (prefers-reduced-motion: reduce)', $styles);
        $this->assertStringContainsString('animation: none !important', $styles);

        foreach (['staff', 'user'] as $role) {
            $user = $this->user($role);
            $denied = $this->signIn($user)->get('/dashboard');
            $this->assertNotSame(200, $denied->getStatusCode());
        }

        $unauthenticated = $this->get('/dashboard');
        $this->assertNotSame(200, $unauthenticated->getStatusCode());

        $owner = $this->user('owner');
        $ownerHome = $this->signIn($owner)->get('/owner/dashboard')->assertOk();
        $ownerHome->assertSee('Total Income')
            ->assertSee('Upcoming Bookings')
            ->assertDontSee('System health');
    }

    public function test_problem_cards_and_metrics_link_only_to_existing_admin_pages(): void
    {
        $staff = $this->user('staff', ['locked_at' => now()]);
        foreach (range(1, 11) as $index) {
            $this->loginFailure($index);
        }
        $this->bookingWithExpiry(now()->subMinutes(3));
        DB::table('failed_jobs')->insert([
            'uuid' => 'integrity-link-failed-job',
            'connection' => 'database',
            'queue' => 'default',
            'payload' => 'private',
            'exception' => 'private',
            'failed_at' => now(),
        ]);
        $this->webhookMismatch('integrity-link-mismatch', now(), []);
        $this->enableSharedCacheMetadata();
        $minute = (int) floor(microtime(true) / 60);
        Cache::put('system-integrity:traffic:since', now()->toIso8601String(), now()->addDays(2));
        Cache::put("system-integrity:traffic:{$minute}:method:GET", 2, now()->addHours(2));
        Cache::put("system-integrity:traffic:{$minute}:total", 2, now()->addHours(2));
        Cache::put("system-integrity:traffic:{$minute}:status:4xx", 1, now()->addHours(2));
        Cache::put("system-integrity:traffic:{$minute}:status:5xx", 1, now()->addHours(2));
        $admin = $this->user('admin', ['mfa_enabled' => true, 'mfa_secret' => 'encrypted-test-secret']);

        $html = $this->signIn($admin)->get('/dashboard?refresh=1')->assertOk()->getContent();
        $this->assertStringContainsString('href="'.route('admin.reports.index').'"', $html);
        $this->assertStringContainsString('href="'.route('admin.customers.index').'"', $html);
        $this->assertStringContainsString('href="'.route('admin.user-access.page').'"', $html);
        $this->assertStringContainsString('href="'.route('bookings.index').'"', $html);
        $this->assertStringContainsString('href="'.route('activity_logs.index', ['action' => 'user.login_failed']).'"', $html);
        $this->assertStringContainsString('aria-label="Open Reports: GET traffic"', $html);
        $this->assertStringContainsString('aria-label="Open Activity Logs: 4xx responses in the last 15 minutes"', $html);
        $this->assertStringNotContainsString('href="/failed-jobs"', $html);
        $this->assertStringNotContainsString('href="/payment_webhook_events"', $html);
        $this->assertStringNotContainsString('private', $html);
    }

    public function test_mfa_check_counts_privileged_roles_and_reports_temporary_disables_separately(): void
    {
        $this->user('admin', ['email' => 'hidden-admin@example.test']);
        $this->user('staff');
        $this->user('user');
        $this->user('owner', [
            'mfa_enabled' => true,
            'mfa_secret' => 'encrypted-owner-secret',
            'mfa_admin_disabled_until' => now()->addHour(),
        ]);

        $response = $this->signIn($this->user('admin'))->get('/dashboard?refresh=1')->assertOk();
        $plainText = preg_replace('/\s+/', ' ', strip_tags($response->getContent())) ?? '';
        $response->assertSee('Privileged accounts without enabled MFA or requiring re-enrollment.')
            ->assertSee('Temporary MFA disable')
            ->assertDontSee('hidden-admin@example.test');
        $this->assertStringContainsString('Admin 2', $plainText);
        $this->assertStringContainsString('Staff 1', $plainText);
        $response->assertSee('class="system-integrity-severity"', false)
            ->assertSee('data-icon="alert"', false)
            ->assertSee('Critical');
    }

    public function test_failed_login_check_is_clear_at_ten_and_warns_above_ten(): void
    {
        foreach (range(1, 10) as $index) {
            $this->loginFailure($index);
        }

        $atThreshold = $this->check('security', 'Failed login attempts', true);
        $this->assertSame('clear', $atThreshold['status']);
        $this->assertSame(10, $atThreshold['count']);

        $this->loginFailure(11);
        $aboveThreshold = $this->check('security', 'Failed login attempts', true);
        $this->assertSame('problem', $aboveThreshold['status']);
        $this->assertSame(11, $aboveThreshold['count']);
        $this->assertSame('warning', $aboveThreshold['severity']);
    }

    public function test_locked_account_check_only_counts_privileged_roles(): void
    {
        $this->user('user', ['locked_at' => now()]);
        $this->assertSame('clear', $this->check('security', 'Locked privileged accounts', true)['status']);

        $this->user('staff', ['locked_at' => now()]);
        $locked = $this->check('security', 'Locked privileged accounts', true);
        $this->assertSame('problem', $locked['status']);
        $this->assertSame(1, $locked['count']);
        $this->assertSame(['staff' => 1], $locked['roles']);
    }

    public function test_failed_jobs_check_uses_the_last_24_hours_boundary(): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => 'old-failed-job',
            'connection' => 'database',
            'queue' => 'default',
            'payload' => 'sensitive-payload',
            'exception' => 'sensitive-exception',
            'failed_at' => now()->subHours(24)->subSecond(),
        ]);
        $this->assertSame('clear', $this->check('system_health', 'Failed queue jobs', true)['status']);

        DB::table('failed_jobs')->insert([
            'uuid' => 'boundary-failed-job',
            'connection' => 'database',
            'queue' => 'default',
            'payload' => 'sensitive-payload',
            'exception' => 'sensitive-exception',
            'failed_at' => now()->subHours(24),
        ]);
        $failed = $this->check('system_health', 'Failed queue jobs', true);
        $this->assertSame('problem', $failed['status']);
        $this->assertSame(1, $failed['count']);
        $this->assertSame('critical', $failed['severity']);
    }

    public function test_queue_backlog_check_distinguishes_fifteen_minutes_from_older_jobs(): void
    {
        $now = Carbon::parse('2026-12-03 12:00:00');
        Carbon::setTestNow($now);
        $cutoff = $now->subMinutes(15)->timestamp;

        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => 'sensitive-payload',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $cutoff,
            'created_at' => $cutoff,
        ]);
        $this->assertSame('clear', $this->check('system_health', 'Queue backlog', true)['status']);

        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => 'sensitive-payload',
            'attempts' => 0,
            'reserved_at' => $cutoff,
            'available_at' => $now->timestamp,
            'created_at' => $cutoff,
        ]);
        $this->assertSame('clear', $this->check('system_health', 'Queue backlog', true)['status']);

        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => 'sensitive-payload',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $cutoff - 1,
            'created_at' => $cutoff - 1,
        ]);
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => 'sensitive-payload',
            'attempts' => 0,
            'reserved_at' => $cutoff - 1,
            'available_at' => $now->timestamp,
            'created_at' => $cutoff - 1,
        ]);
        $stuck = $this->check('system_health', 'Queue backlog', true);
        $this->assertSame('problem', $stuck['status']);
        $this->assertSame(2, $stuck['count']);
        $this->assertSame('critical', $stuck['severity']);
    }

    public function test_non_database_queue_reports_unavailable_without_claiming_system_health_is_clear(): void
    {
        config(['queue.default' => 'sync']);
        $data = app(SystemIntegrityData::class)->get(true);

        $queue = collect($data['system_health'])->firstWhere('name', 'queue');
        $this->assertSame('unavailable', $queue['status']);

        $response = $this->signIn($this->user('admin', [
            'mfa_enabled' => true,
            'mfa_secret' => 'encrypted-test-secret',
        ]))->get('/dashboard');
        $response->assertOk()->assertSee("Couldn't check queue.", false);
        $this->assertSame(1, substr_count($response->getContent(), 'system-integrity-all-good'));
    }

    public function test_traffic_methods_and_status_shares_are_averaged_over_fifteen_minutes(): void
    {
        $this->enableSharedCacheMetadata();
        Cache::put('system-integrity:traffic:since', now()->subMinutes(30)->toIso8601String(), now()->addHours(2));
        $minute = (int) floor(microtime(true) / 60);
        Cache::put("system-integrity:traffic:{$minute}:method:GET", 2, now()->addHours(2));
        Cache::put("system-integrity:traffic:{$minute}:method:POST", 1, now()->addHours(2));
        Cache::put("system-integrity:traffic:{$minute}:total", 3, now()->addHours(2));
        Cache::put("system-integrity:traffic:{$minute}:status:2xx", 2, now()->addHours(2));
        Cache::put("system-integrity:traffic:{$minute}:status:4xx", 1, now()->addHours(2));

        $traffic = app(SystemIntegrityData::class)->get(true)['traffic'];
        $this->assertTrue($traffic['available']);
        $this->assertSame(3, $traffic['total_15m']);
        $this->assertSame(0.13, $traffic['methods']['GET']['per_minute']);
        $this->assertSame(66.7, $traffic['methods']['GET']['share']);
        $this->assertSame(0.07, $traffic['methods']['POST']['per_minute']);
        $this->assertSame(33.3, $traffic['methods']['POST']['share']);
        $this->assertSame(66.7, $traffic['status_classes']['2xx']['share']);
        $this->assertSame(33.3, $traffic['status_classes']['4xx']['share']);
        $this->assertSame(33.3, $traffic['error_rate']);
        $this->assertSame(3, collect($traffic['trend'])->last()['count']);
        $this->assertFalse($traffic['errors_24h']['available']);

        Cache::flush();
        Cache::put("system-integrity:traffic:{$minute}:method:GET", 1, now()->addHours(2));
        Cache::put("system-integrity:traffic:{$minute}:total", 1, now()->addHours(2));
        Cache::put("system-integrity:traffic:{$minute}:status:2xx", 1, now()->addHours(2));
        $single = app(SystemIntegrityData::class)->get(true)['traffic'];
        $this->assertSame(0.07, $single['methods']['GET']['per_minute']);
        $this->assertSame(100.0, $single['methods']['GET']['share']);
        $this->assertSame(100.0, $single['status_classes']['2xx']['share']);
        $this->assertSame(0.0, $single['error_rate']);
        $this->assertFalse($single['errors_24h']['available']);
    }

    public function test_hourly_response_rollups_include_the_24th_bucket_and_show_partial_since(): void
    {
        $this->enableSharedCacheMetadata();
        $now = time();
        $currentHour = (int) floor($now / 3600);
        Cache::put('system-integrity:traffic:hourly-since', Carbon::createFromTimestamp($now)->subHours(23)->toIso8601String(), now()->addHours(26));
        Cache::put("system-integrity:traffic:hour:{$currentHour}:status:4xx", 1, now()->addHours(26));
        Cache::put("system-integrity:traffic:hour:".($currentHour - 23).":status:5xx", 2, now()->addHours(26));
        Cache::put("system-integrity:traffic:hour:".($currentHour - 24).":status:5xx", 100, now()->addHours(26));

        $partial = app(SystemIntegrityData::class)->get(true)['traffic']['errors_24h'];
        $this->assertTrue($partial['available']);
        $this->assertSame(24, $partial['hours']);
        $this->assertSame(1, $partial['4xx']);
        $this->assertSame(2, $partial['5xx']);
        $this->assertNotNull($partial['since']);

        Cache::flush();
        $boundarySince = ($currentHour * 3600) - 60;
        Cache::put('system-integrity:traffic:hourly-since', Carbon::createFromTimestamp($boundarySince)->toIso8601String(), now()->addHours(26));
        Cache::put("system-integrity:traffic:hour:{$currentHour}:status:4xx", 1, now()->addHours(26));
        Cache::put("system-integrity:traffic:hour:".($currentHour - 1).":status:5xx", 3, now()->addHours(26));
        $boundary = app(SystemIntegrityData::class)->get(true)['traffic']['errors_24h'];
        $this->assertSame(2, $boundary['hours']);
        $this->assertSame(1, $boundary['4xx']);
        $this->assertSame(3, $boundary['5xx']);

        Cache::flush();
        Cache::put('system-integrity:traffic:hourly-since', Carbon::createFromTimestamp($now)->subHours(25)->toIso8601String(), now()->addHours(26));
        Cache::put("system-integrity:traffic:hour:{$currentHour}:status:4xx", 1, now()->addHours(26));
        Cache::put("system-integrity:traffic:hour:".($currentHour - 23).":status:5xx", 2, now()->addHours(26));
        Cache::put("system-integrity:traffic:hour:".($currentHour - 24).":status:5xx", 100, now()->addHours(26));
        $complete = app(SystemIntegrityData::class)->get(true)['traffic']['errors_24h'];
        $this->assertSame(24, $complete['hours']);
        $this->assertNull($complete['since']);
        $this->assertSame(2, $complete['5xx']);
    }

    public function test_traffic_zero_counts_have_zero_shares_and_array_cache_is_unavailable(): void
    {
        $this->enableSharedCacheMetadata();
        $traffic = app(SystemIntegrityData::class)->get(true)['traffic'];
        $this->assertTrue($traffic['available']);
        $this->assertFalse($traffic['has_data']);
        $this->assertSame(0, $traffic['total_15m']);
        $this->assertSame(0, $traffic['methods']['GET']['share']);
        $this->assertSame(0, $traffic['status_classes']['5xx']['share']);

        config(['cache.stores.array.driver' => 'array']);
        $unavailable = app(SystemIntegrityData::class)->get(true);
        $this->assertFalse($unavailable['traffic']['available']);
        $this->assertNull($unavailable['traffic']['requests_per_minute']);
        $this->assertNotSame('all_good', $unavailable['summary']['state']);
    }

    public function test_users_online_is_counted_once_by_real_role_in_both_guard_modes(): void
    {
        $customer = $this->user('user');
        $staff = $this->user('staff');
        $admin = $this->user('admin');
        $owner = $this->user('owner');
        Route::get('/_test/system-integrity-online', fn () => response('', 204))->middleware('web');

        foreach ([false, true] as $multiGuard) {
            config(['auth.multi_guard' => $multiGuard, 'cache.default' => 'database']);
            Cache::flush();

            foreach ([
                [$customer, $multiGuard ? 'customer' : 'web'],
                [$staff, $multiGuard ? 'staff' : 'web'],
                [$admin, $multiGuard ? 'admin' : 'web'],
                [$owner, $multiGuard ? 'owner' : 'web'],
            ] as [$user, $guard]) {
                $guardState = $multiGuard ? $guard : null;
                $this->actingAs($user, $guard)
                    ->withSession([
                        GuardSessionState::key('access_version_user_id', $guardState) => $user->user_id,
                        GuardSessionState::key('access_version', $guardState) => 1,
                    ])
                    ->get('/_test/system-integrity-online')
                    ->assertNoContent();
            }

            $this->actingAs($admin, $multiGuard ? 'admin' : 'web')
                ->withSession([
                    GuardSessionState::key('access_version_user_id', $multiGuard ? 'admin' : null) => $admin->user_id,
                    GuardSessionState::key('access_version', $multiGuard ? 'admin' : null) => 1,
                    GuardSessionState::key('view_as', $multiGuard ? 'admin' : null) => 'customer',
                ])
                ->get('/_test/system-integrity-online')
                ->assertNoContent();

            $online = app(SystemIntegrityOnlineUsers::class)->counts();
            $this->assertTrue($online['available']);
            $this->assertSame(4, $online['total']);
            $this->assertSame([
                'customer' => 1,
                'staff' => 1,
                'admin' => 1,
                'owner' => 1,
            ], $online['roles']);
        }
    }

    public function test_recent_fails_are_bounded_and_render_only_safe_summaries(): void
    {
        $loginLogId = DB::table('activity_logs')->insertGetId([
            'action' => 'user.login_failed',
            'description' => 'secret@example.test 203.0.113.44',
            'ip_address' => '203.0.113.44',
            'user_agent' => 'private-agent-value',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('failed_jobs')->insert([
            'uuid' => 'safe-summary-job',
            'connection' => 'database',
            'queue' => 'default',
            'payload' => 'serialized-private-payload',
            'exception' => 'exception-private-text',
            'failed_at' => now(),
        ]);

        $admin = $this->user('admin', [
            'mfa_enabled' => true,
            'mfa_secret' => 'encrypted-test-secret',
        ]);
        $response = $this->signIn($admin)->get('/dashboard?refresh=1')->assertOk();
        $response->assertSee('Failed login')
            ->assertSee('Queue job failed')
            ->assertSee('A failed login attempt was recorded.')
            ->assertSee('class="system-integrity-event-scroll"', false)
            ->assertSee('href="'.e(route('activity_logs.index', [
                'focus' => $loginLogId,
                'action' => 'user.login_failed',
            ]).'#activity-log-'.$loginLogId).'"', false)
            ->assertSee('Source: failed_jobs; no Activity Log entry exists.', false)
            ->assertDontSee('secret@example.test')
            ->assertDontSee('203.0.113.44')
            ->assertDontSee('private-agent-value')
            ->assertDontSee('serialized-private-payload')
            ->assertDontSee('exception-private-text');
    }

    public function test_recent_event_feed_is_limited_to_twenty_newest_items(): void
    {
        foreach (range(1, 25) as $index) {
            DB::table('activity_logs')->insert([
                'action' => 'user.login_failed',
                'description' => "Failed login {$index}",
                'created_at' => now()->subMinutes($index),
                'updated_at' => now()->subMinutes($index),
            ]);
        }

        $events = app(SystemIntegrityData::class)->get(true)['recent_fails']['items'];
        $this->assertCount(20, $events);
        $loginEvents = array_values(array_filter($events, fn ($event) => $event['type'] === 'Failed login'));
        $timestamps = array_column($loginEvents, 'timestamp');
        $sorted = $timestamps;
        rsort($sorted);
        $this->assertSame($sorted, $timestamps);
        $this->assertNotEmpty($loginEvents);
        $this->assertSame('user.login_failed', $loginEvents[0]['activity_log_action']);
        $this->assertNotNull($loginEvents[0]['activity_log_id']);
    }

    public function test_activity_log_focus_selects_and_highlights_one_admin_row_only(): void
    {
        $targetId = DB::table('activity_logs')->insertGetId([
            'action' => 'user.login_failed',
            'description' => 'Focused event detail',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('activity_logs')->insert([
            'action' => 'user.login_failed',
            'description' => 'Unfocused event detail',
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);

        $admin = $this->user('admin', ['mfa_enabled' => true, 'mfa_secret' => 'encrypted-test-secret']);
        $this->signIn($admin)->get(route('activity_logs.index', [
            'action' => 'user.login_failed',
            'focus' => $targetId,
        ]))->assertOk()
            ->assertSee('id="activity-log-'.$targetId.'"', false)
            ->assertSee('activity-log-row--highlight', false)
            ->assertSee('Focused event detail')
            ->assertDontSee('Unfocused event detail');

        foreach (['staff', 'user'] as $role) {
            $denied = $this->signIn($this->user($role))->get(route('activity_logs.index', ['focus' => $targetId]));
            $this->assertNotSame(200, $denied->getStatusCode());
        }
        $this->assertNotSame(200, $this->get(route('activity_logs.index', ['focus' => $targetId]))->getStatusCode());
    }

    public function test_paymongo_mismatch_check_extracts_only_payment_and_booking_ids(): void
    {
        $referenceId = DB::table('payment_reference')->insertGetId([
            'payment_method' => 'qrph',
            'amount' => 100,
            'payment_intent_id' => 'pi_integrity_private',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $bookingId = DB::table('bookings')->insertGetId([
            'user_id' => null,
            'customer_name' => 'Customer Private Name',
            'contact_number' => null,
            'email' => 'customer-private@example.test',
            'court_id' => null,
            'payment_reference_id' => $referenceId,
            'payment_method' => 'qrph',
            'date' => today()->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'confirmed_at' => null,
            'expires_at' => null,
            'poll_token' => null,
            'amount' => 100,
            'status' => 'paid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->webhookMismatch('current-mismatch', now()->subHours(24), [
            'data' => [
                'attributes' => [
                    'data' => [
                        'id' => 'pay_integrity_public_id',
                        'attributes' => [
                            'payment_intent_id' => 'pi_integrity_private',
                            'description' => 'raw-payload-secret',
                            'email' => 'payload-private@example.test',
                        ],
                    ],
                ],
            ],
        ]);
        $this->webhookMismatch('old-mismatch', now()->subHours(24)->subSecond(), []);

        $check = $this->check('system_health', 'PayMongo amount/currency mismatches', true);
        $this->assertSame('problem', $check['status']);
        $this->assertSame(1, $check['count']);
        $this->assertSame('pay_integrity_public_id', $check['payments'][0]['payment_id']);
        $this->assertSame([$bookingId], $check['payments'][0]['booking_ids']);

        $response = $this->signIn($this->user('admin', [
            'mfa_enabled' => true,
            'mfa_secret' => 'encrypted-test-secret',
        ]))->get('/dashboard');
        $response->assertOk()
            ->assertSee('pay_integrity_public_id')
            ->assertSee((string) $bookingId)
            ->assertDontSee('pi_integrity_private')
            ->assertDontSee('raw-payload-secret')
            ->assertDontSee('payload-private@example.test')
            ->assertDontSee('customer-private@example.test');
    }

    public function test_expired_pending_qr_booking_requires_more_than_two_minutes_past_expiry(): void
    {
        $now = Carbon::parse('2026-12-03 12:00:00');
        Carbon::setTestNow($now);
        $this->bookingWithExpiry($now->copy()->subMinutes(2));
        $this->assertSame('clear', $this->check('system_health', 'Expired pending QR bookings', true)['status']);

        $this->bookingWithExpiry($now->copy()->subMinutes(2)->subSecond());
        $expired = $this->check('system_health', 'Expired pending QR bookings', true);
        $this->assertSame('problem', $expired['status']);
        $this->assertSame(1, $expired['count']);
        $this->assertSame('warning', $expired['severity']);
    }

    public function test_all_clear_state_is_shown_only_when_every_check_runs_cleanly(): void
    {
        $admin = $this->user('admin', [
            'mfa_enabled' => true,
            'mfa_secret' => 'encrypted-test-secret',
        ]);

        $response = $this->signIn($admin)->get('/dashboard?refresh=1')->assertOk();
        $this->assertSame(2, substr_count($response->getContent(), 'system-integrity-all-good'));
        $response->assertSee('All good');
    }

    public function test_rendered_integrity_page_never_exposes_emails_ips_payloads_or_exception_text_and_performs_no_database_writes(): void
    {
        $admin = $this->user('admin', [
            'email' => 'private-admin@example.test',
            'mfa_enabled' => true,
            'mfa_secret' => 'encrypted-test-secret',
        ]);
        DB::table('activity_logs')->insert([
            'action' => 'user.login_failed',
            'description' => 'private-audit@example.test 203.0.113.77',
            'ip_address' => '203.0.113.77',
            'user_agent' => 'private-user-agent',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('failed_jobs')->insert([
            'uuid' => 'privacy-failed-job',
            'connection' => 'database',
            'queue' => 'default',
            'payload' => 'serialized-job-private-payload',
            'exception' => 'private-exception-stack-text',
            'failed_at' => now(),
        ]);

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();
        $response = $this->signIn($admin)->get('/dashboard?refresh=1')->assertOk();
        $queries = DB::connection()->getQueryLog();
        DB::connection()->disableQueryLog();

        $content = $response->getContent();
        foreach ([
            'private-admin@example.test',
            'private-audit@example.test',
            '203.0.113.77',
            'private-user-agent',
            'serialized-job-private-payload',
            'private-exception-stack-text',
        ] as $secret) {
            $this->assertStringNotContainsString($secret, $content);
        }

        $writes = array_filter($queries, fn ($query) => preg_match('/^\s*(insert|update|delete|replace)\b/i', $query['query']) === 1);
        $this->assertSame([], array_values($writes));
    }

    public function test_cache_expires_after_sixty_seconds_and_refresh_bypasses_it(): void
    {
        $now = Carbon::parse('2026-12-03 12:00:00');
        Carbon::setTestNow($now);
        $admin = $this->user('admin', [
            'mfa_enabled' => true,
            'mfa_secret' => 'encrypted-test-secret',
        ]);
        $service = app(SystemIntegrityData::class);

        $this->assertSame('clear', $this->find($service->get(true), 'security', 'Privileged MFA')['status']);
        $admin->forceFill(['mfa_enabled' => false, 'mfa_secret' => null])->save();
        $this->assertSame('clear', $this->find($service->get(), 'security', 'Privileged MFA')['status']);
        $this->signIn($admin)->get('/dashboard')->assertOk()->assertSee('All good');
        $this->signIn($admin)->get('/dashboard?refresh=1')->assertOk()
            ->assertSee('Privileged accounts without enabled MFA or requiring re-enrollment.');
        $this->assertSame('problem', $this->find($service->get(), 'security', 'Privileged MFA')['status']);

        $admin->forceFill(['mfa_enabled' => true, 'mfa_secret' => 'encrypted-test-secret'])->save();
        Carbon::setTestNow($now->copy()->addSeconds(61));
        $this->assertSame('clear', $this->find($service->get(), 'security', 'Privileged MFA')['status']);
    }

    private function check(string $section, string $name, bool $refresh = false): array
    {
        return $this->find(app(SystemIntegrityData::class)->get($refresh), $section, $name);
    }

    private function enableSharedCacheMetadata(): void
    {
        config(['cache.stores.array.driver' => 'database']);
    }

    private function find(array $data, string $section, string $name): array
    {
        return collect($data[$section])->firstWhere('name', $name);
    }

    private function user(string $role, array $overrides = []): User
    {
        static $sequence = 0;
        $sequence++;

        return User::create(array_merge([
            'username' => "integrity-{$role}-{$sequence}",
            'name' => ucfirst($role).' Integrity User',
            'email' => "integrity-{$role}-{$sequence}@example.test",
            'password' => 'password',
            'role' => $role,
        ], $overrides));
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

    private function loginFailure(int $index): void
    {
        DB::table('activity_logs')->insert([
            'action' => 'user.login_failed',
            'description' => "Failed login {$index}",
            'created_at' => now()->subMinutes(1),
            'updated_at' => now()->subMinutes(1),
        ]);
    }

    private function webhookMismatch(string $eventId, Carbon $createdAt, array $payload): void
    {
        DB::table('payment_webhook_events')->insert([
            'provider' => 'paymongo',
            'event_id' => $eventId,
            'event_type' => 'payment.paid',
            'status' => 'completed',
            'payload' => json_encode($payload),
            'error' => 'Amount/currency mismatch',
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function bookingWithExpiry(Carbon $expiresAt): void
    {
        DB::table('bookings')->insert([
            'user_id' => null,
            'customer_name' => 'Pending QR Customer',
            'contact_number' => null,
            'email' => null,
            'court_id' => null,
            'payment_method' => 'qrph',
            'date' => today()->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'confirmed_at' => null,
            'expires_at' => $expiresAt,
            'poll_token' => null,
            'amount' => 100,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
