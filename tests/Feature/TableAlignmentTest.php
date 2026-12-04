<?php

namespace Tests\Feature;

use Tests\TestCase;

class TableAlignmentTest extends TestCase
{
    public function test_ui_data_tables_opt_into_shared_alignment(): void
    {
        $paths = [
            resource_path('views/partials/bookings-board.blade.php'),
            resource_path('views/partials/management/overview.blade.php'),
            resource_path('views/partials/customer-directory.blade.php'),
            resource_path('views/partials/management/equipment.blade.php'),
            resource_path('views/partials/management/courts.blade.php'),
            resource_path('views/partials/activity-logs.blade.php'),
            resource_path('views/partials/management/announcements.blade.php'),
            resource_path('views/partials/management/user-access.blade.php'),
            resource_path('views/admin/user-ranks/index.blade.php'),
            resource_path('views/user/user-dashboard.blade.php'),
            resource_path('views/user/bookings/index.blade.php'),
            resource_path('views/landing.blade.php'),
        ];

        foreach ($paths as $path) {
            $markup = file_get_contents($path);
            $this->assertIsString($markup, "Could not read {$path}.");
            preg_match_all('/<table\b[^>]*>/i', $markup, $tables);
            $this->assertNotEmpty($tables[0], "No tables found in {$path}.");

            foreach ($tables[0] as $table) {
                $this->assertMatchesRegularExpression(
                    '/\bclass="[^"]*\bdata-table\b[^"]*"/',
                    $table,
                    "A data table in {$path} is missing the shared class."
                );
            }
        }

        $styles = file_get_contents(public_path('css/shared/table-alignment.css'));
        $this->assertIsString($styles);
        $this->assertStringContainsString('.data-table th,', $styles);
        $this->assertStringContainsString('.data-table td {', $styles);
        $this->assertStringContainsString('.data-table th.col-num,', $styles);
        $this->assertStringContainsString('.data-table td.col-num {', $styles);

        foreach ([
            resource_path('views/layouts/partials/dashboard-shell.blade.php'),
            resource_path('views/layouts/user.blade.php'),
            resource_path('views/landing.blade.php'),
        ] as $layoutPath) {
            $layout = file_get_contents($layoutPath);
            $this->assertIsString($layout);
            $this->assertStringContainsString('css/shared/table-alignment.css', $layout);
        }
    }

    public function test_staff_customers_numeric_cells_use_the_shared_modifier(): void
    {
        $markup = file_get_contents(resource_path('views/partials/customer-directory.blade.php'));
        $script = file_get_contents(public_path('js/staff/staff-customers.js'));

        $this->assertIsString($markup);
        $this->assertIsString($script);
        $this->assertStringContainsString('class="col-num">Bookings</th>', $markup);
        $this->assertStringContainsString("el('td', 'col-num'", $script);
    }

    public function test_runtime_tables_keep_the_shared_alignment_markers(): void
    {
        $openPlayScript = file_get_contents(public_path('js/shared/open-play-results.js'));
        $announcementsScript = file_get_contents(public_path('js/admin/announcement.js'));

        $this->assertIsString($openPlayScript);
        $this->assertIsString($announcementsScript);
        $this->assertStringContainsString(
            "table.className = 'open-play-results-roster-table data-table';",
            $openPlayScript
        );
        $this->assertStringContainsString(
            "escapeSafeText('th', index >= 2 ? 'col-num' : '', label)",
            $openPlayScript
        );
        $this->assertStringContainsString("attendanceCell.className = 'col-num';", $openPlayScript);
        $this->assertStringContainsString('<table class="data-table"', $announcementsScript);
    }
}
