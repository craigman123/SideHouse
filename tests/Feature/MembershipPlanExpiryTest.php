<?php

namespace Tests\Feature;

use App\Support\MembershipPlanExpiry;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class MembershipPlanExpiryTest extends TestCase
{
    private const TIMEZONE = 'Asia/Manila';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => self::TIMEZONE]);
    }

    public function test_expiry_today_is_expiring_soon(): void
    {
        $result = MembershipPlanExpiry::resolve(
            CarbonImmutable::parse('2026-12-01 23:59:00', self::TIMEZONE),
            CarbonImmutable::parse('2026-12-01 00:30:00', self::TIMEZONE)
        );

        $this->assertSame('expiring-soon', $result['status']);
        $this->assertSame(0, $result['days_remaining']);
    }

    public function test_expiry_in_seven_days_is_expiring_soon(): void
    {
        $result = MembershipPlanExpiry::resolve(
            CarbonImmutable::parse('2026-12-08', self::TIMEZONE),
            CarbonImmutable::parse('2026-12-01', self::TIMEZONE)
        );

        $this->assertSame('expiring-soon', $result['status']);
        $this->assertSame(7, $result['days_remaining']);
    }

    public function test_expiry_in_eight_days_is_normal(): void
    {
        $result = MembershipPlanExpiry::resolve(
            CarbonImmutable::parse('2026-12-09', self::TIMEZONE),
            CarbonImmutable::parse('2026-12-01', self::TIMEZONE)
        );

        $this->assertSame('active', $result['status']);
        $this->assertSame(8, $result['days_remaining']);
    }

    public function test_expiry_yesterday_is_expired(): void
    {
        $result = MembershipPlanExpiry::resolve(
            CarbonImmutable::parse('2026-11-30', self::TIMEZONE),
            CarbonImmutable::parse('2026-12-01', self::TIMEZONE)
        );

        $this->assertSame('expired', $result['status']);
        $this->assertNull($result['days_remaining']);
    }

    public function test_no_expiry_is_normal(): void
    {
        $result = MembershipPlanExpiry::resolve(
            null,
            CarbonImmutable::parse('2026-12-01', self::TIMEZONE)
        );

        $this->assertSame('active', $result['status']);
        $this->assertNull($result['days_remaining']);
    }

    public function test_current_day_uses_the_configured_timezone(): void
    {
        $result = MembershipPlanExpiry::resolve(
            CarbonImmutable::parse('2026-12-01', self::TIMEZONE),
            CarbonImmutable::parse('2026-11-30 16:30:00', 'UTC')
        );

        $this->assertSame('expiring-soon', $result['status']);
        $this->assertSame(0, $result['days_remaining']);
    }
}
