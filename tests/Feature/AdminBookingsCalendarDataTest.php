<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingSlot;
use App\Models\BusinessSetting;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\CourtClosure;
use App\Models\SpecificDateTimeClosure;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminBookingsCalendarDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_date_only_models_serialize_dates_without_utc_timestamps(): void
    {
        $date = '2026-11-28';

        $this->assertSame($date, (new Booking(['date' => $date]))->toArray()['date']);
        $this->assertSame($date, (new BookingSlot(['date' => $date]))->toArray()['date']);
        $this->assertSame($date, (new CourtBlock(['block_date' => $date]))->toArray()['block_date']);
        $this->assertSame($date, (new CourtClosure(['date' => $date]))->toArray()['date']);
        $this->assertSame($date, (new SpecificDateTimeClosure(['date' => $date]))->toArray()['date']);
    }

    public function test_bookings_page_embeds_blocks_and_configured_step_size(): void
    {
        $admin = User::create([
            'username' => 'calendar-admin',
            'name' => 'Calendar Admin',
            'email' => 'calendar-admin@example.test',
            'password' => 'password',
            'role' => 'admin',
        ]);

        $court = Court::create([
            'name' => 'Court A',
            'width' => 10,
            'length' => 20,
            'hourly_rate' => 500,
            'status' => 'active',
        ]);

        $settings = BusinessSetting::query()->firstOrFail();
        $settings->update(['step_minutes' => 15]);

        $block = CourtBlock::create([
            'court_id' => $court->id,
            'type' => 'maintenance',
            'title' => 'Court inspection',
            'notes' => 'Surface check',
            'block_date' => today()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '10:00',
            'created_by' => $admin->user_id,
        ]);

        $response = $this->actingAs($admin)->withSession([
            'mfa_passed_at' => now()->timestamp,
            'mfa_passed_user_id' => $admin->user_id,
            'access_version_user_id' => $admin->user_id,
            'access_version' => 1,
        ])->get('/bookings')->assertOk();
        $document = new \DOMDocument();
        $previousLibxmlErrorMode = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML($response->getContent(), LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previousLibxmlErrorMode);
        $this->assertTrue($loaded);
        $xpath = new \DOMXPath($document);
        $bookingsWorkspace = $xpath->query('//*[@id="bookingsWorkspace"]')->item(0);
        $eventModal = $xpath->query('//*[@id="courtBlockModal"]')->item(0);
        $resultsButton = $xpath->query('//*[@id="courtBlockResultsOpen"]')->item(0);
        $addPlayerButton = $xpath->query('//*[@id="courtBlockRecordResultsOpen"]')->item(0);
        $deleteConfirmation = $xpath->query('//*[@id="courtBlockDeleteConfirmOverlay"]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $bookingsWorkspace);
        $this->assertInstanceOf(\DOMElement::class, $eventModal);
        $this->assertInstanceOf(\DOMElement::class, $resultsButton);
        $this->assertInstanceOf(\DOMElement::class, $addPlayerButton);
        $this->assertInstanceOf(\DOMElement::class, $deleteConfirmation);
        $this->assertSame('Record Results', trim($addPlayerButton->textContent));
        $this->assertSame('Record Results', $addPlayerButton->getAttribute('aria-label'));
        $addPlayerAction = $xpath->query('//*[@data-results-open-add-player]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $addPlayerAction);
        $this->assertSame('Add Player', trim($addPlayerAction->textContent));
        $this->assertSame('dialog', $addPlayerAction->getAttribute('aria-haspopup'));
        $this->assertSame('openPlayAddPlayerDialog', $addPlayerAction->getAttribute('aria-controls'));
        $this->assertSame(
            '60',
            $bookingsWorkspace->getAttribute('data-open-play-results-staff-add-cutoff-minutes'),
        );

        $isWithin = static function (\DOMNode $node, \DOMNode $ancestor): bool {
            for ($parent = $node->parentNode; $parent !== null; $parent = $parent->parentNode) {
                if ($parent->isSameNode($ancestor)) return true;
            }

            return false;
        };
        $this->assertTrue($isWithin($resultsButton, $eventModal));
        $this->assertTrue($isWithin($addPlayerButton, $eventModal));
        $this->assertFalse($isWithin($resultsButton, $bookingsWorkspace));
        $this->assertFalse($isWithin($eventModal, $bookingsWorkspace));
        $this->assertGreaterThan(0, $xpath->query('//*[@id="courtMonthView"]')->length);
        $this->assertGreaterThan(0, $xpath->query('//*[@id="courtWeekView"]')->length);
        $this->assertGreaterThan(0, $xpath->query('//*[@id="courtBlockDetailsClose"]')->length);
        $this->assertGreaterThan(0, $xpath->query('//*[@id="courtBlockEditOpen"]')->length);
        $this->assertGreaterThan(0, $xpath->query('//*[@id="courtBlockDelete"]')->length);
        $this->assertGreaterThan(0, $xpath->query('//*[@id="courtBlockPlayersList"]')->length);
        $this->assertGreaterThan(0, $xpath->query('//*[@id="courtBlockRecordResultsOpen"][@hidden]')->length);
        $this->assertGreaterThan(0, $xpath->query('//*[@id="courtBlockDetailsPanel"]/*[contains(concat(" ", normalize-space(@class), " "), " court-block-record-results-row ")]/following-sibling::div[contains(concat(" ", normalize-space(@class), " "), " court-block-modal-actions ")]')->length);
        $this->assertGreaterThan(0, $xpath->query('//*[@id="courtBlockDeleteConfirmOverlay"]//*[@role="alertdialog"]')->length);
        $this->assertSame(
            ['Close', 'Results', 'Edit event', 'Delete event'],
            array_map(
                static fn (\DOMNode $button): string => trim($button->textContent),
                iterator_to_array($xpath->query('//*[@id="courtBlockDetailsPanel"]//*[contains(concat(" ", normalize-space(@class), " "), " court-block-modal-actions ")]/button')),
            ),
        );

        preg_match('/<script id="courtBoardData" type="application\/json">(.*?)<\/script>/s', $response->getContent(), $matches);
        $this->assertNotEmpty($matches[1] ?? null, 'The embedded calendar data script was not rendered.');
        $data = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('blocks', $data);
        $this->assertSame(15, $data['businessSettings']['step_minutes']);
        $this->assertSame(now('Asia/Manila')->toDateString(), $data['businessSettings']['today']);
        $this->assertStringContainsString('+08:00', $data['businessSettings']['server_time']);
        $this->assertSame($block->id, $data['blocks'][0]['id']);
        $this->assertSame(today()->toDateString(), $data['blocks'][0]['block_date']);
        $this->assertSame('maintenance', $data['blocks'][0]['type']);
        $this->assertSame('09:00', $data['blocks'][0]['start_time']);
    }

    public function test_customers_cannot_render_admin_open_play_result_controls(): void
    {
        $customer = User::create([
            'username' => 'calendar-customer',
            'name' => 'Calendar Customer',
            'email' => 'calendar-customer@example.test',
            'password' => 'password',
            'role' => 'user',
        ]);

        $response = $this->actingAs($customer, 'web')->get('/bookings');

        $this->assertFalse($response->isSuccessful());
        $response->assertDontSee('courtBlockRecordResultsOpen');
        $response->assertDontSee('courtBlockResultsOpen');
    }
}
