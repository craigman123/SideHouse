<?php

namespace Tests\Feature;

use App\Models\BusinessSetting;
use App\Models\Court;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GoogleGsiReadyPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        BusinessSetting::query()->firstOrCreate([], [
            'open_hour' => 8,
            'close_hour' => 7,
            'step_minutes' => 30,
            'min_duration_hours' => 1,
            'max_duration_hours' => 10,
            'closed_weekdays' => [],
        ]);
        BusinessSetting::current()->update(['closed_weekdays' => []]);
    }

    public function test_all_four_google_signin_pages_include_preconnect_single_gsi_tag_and_ready_helper_before_consumers(): void
    {
        config(['services.google.client_id' => 'sidehouse-test-client-id']);

        $court = Court::create([
            'name' => 'GSI Check Court',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 100,
            'status' => 'active',
        ]);
        $date = now()->addDay()->toDateString();

        $cases = [
            [
                'url' => '/',
                'consumers' => [
                    'js/shared/google-button-renderer.js',
                    'js/guest/google-credit-account.js',
                ],
            ],
            [
                'url' => route('guest.book.payment', [
                    'court_id' => $court->id,
                    'date' => $date,
                    'slots' => [$date . ' 06:00', $date . ' 06:30'],
                ]),
                'consumers' => [
                    'js/shared/google-button-renderer.js',
                    'js/guest/google-credit-account.js',
                    'js/guest/payment.js',
                ],
            ],
            [
                'url' => route('login'),
                'consumers' => ['js/auth/google-signin.js'],
            ],
            [
                'url' => route('register'),
                'consumers' => ['js/auth/google-signin.js'],
            ],
        ];

        foreach ($cases as $case) {
            $response = $this->get($case['url']);
            $response->assertOk();
            $html = $response->getContent();

            $this->assertStringContainsString('<link rel="preconnect" href="https://accounts.google.com">', $html);
            $this->assertSame(1, substr_count($html, 'https://accounts.google.com/gsi/client'), "Expected single GSI script on {$case['url']}");
            $this->assertMatchesRegularExpression(
                '#<script\b[^>]*src="https://accounts\.google\.com/gsi/client"[^>]*\basync\b[^>]*\bdefer\b#',
                $html,
                "Expected async defer GSI script on {$case['url']}"
            );

            $gsiPos = strpos($html, 'https://accounts.google.com/gsi/client');
            $readyPos = strpos($html, 'js/auth/google-gsi-ready.js');
            $this->assertNotFalse($gsiPos);
            $this->assertNotFalse($readyPos);

            foreach ($case['consumers'] as $consumer) {
                $consumerPos = strpos($html, $consumer);
                $this->assertNotFalse($consumerPos, "Missing {$consumer} on {$case['url']}");
                $this->assertLessThan($consumerPos, $readyPos, "google-gsi-ready.js must load before {$consumer} on {$case['url']}");
                $this->assertLessThan($consumerPos, $gsiPos, "gsi/client must appear before {$consumer} on {$case['url']}");
            }
        }
    }
}
