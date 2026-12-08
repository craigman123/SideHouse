<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AlgorithmReportsData;
use App\Services\UserAccessService;
use App\Support\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AlgorithmReportsController extends Controller
{
    public function index(Request $request, UserAccessService $access): View
    {
        $view = $access->effectiveRole($request->user(), $request) === 'owner'
            ? 'owner.algorithm-reports.index'
            : 'admin.algorithm-reports.index';

        return view($view, [
            'dataUrl' => role_route('admin.algorithm-reports.data'),
            'exportUrl' => role_route('admin.algorithm-reports.data'),
        ]);
    }

    public function data(Request $request, AlgorithmReportsData $reports): JsonResponse|StreamedResponse
    {
        $validated = $this->validatedFilters($request);
        $report = $reports->forReport(
            $validated['range'] ?? 'this_month',
            $validated['month'] ?? now('Asia/Manila')->format('Y-m'),
            $validated['players_range'] ?? '30d',
        );

        if (($validated['format'] ?? 'json') === 'csv') {
            return $this->csvResponse($request, $report);
        }

        return response()->json($report);
    }

    private function csvResponse(Request $request, array $report): StreamedResponse
    {
        $rows = $this->csvRows($report);

        ActivityLogger::log(
            'algorithm_reports.csv_exported',
            'An authorized user exported the Algorithm Reports CSV.',
            actor: $request->user(),
            properties: [
                'section' => 'full_report',
                'date_range' => $report['period']['range'],
            ],
        );

        return response()->streamDownload(static function () use ($rows): void {
            $stream = fopen('php://output', 'wb');
            if ($stream === false) {
                throw new RuntimeException('Unable to open the Algorithm Reports CSV output stream.');
            }

            try {
                foreach ($rows as $row) {
                    $cells = array_map(
                        static fn (mixed $cell): string => self::neutralizeCsvCell($cell),
                        $row,
                    );
                    if (fputcsv($stream, $cells, ',', '"', '\\') === false) {
                        throw new RuntimeException('Unable to write an Algorithm Reports CSV row.');
                    }
                }
            } finally {
                fclose($stream);
            }
        }, 'algorithm-reports.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function validatedFilters(Request $request): array
    {
        return $request->validate([
            'range' => ['sometimes', Rule::in(['this_month', 'last_month', 'last_3_months'])],
            'month' => ['sometimes', 'date_format:Y-m'],
            'players_range' => ['sometimes', Rule::in(['7d', '30d', '3m', 'all'])],
            'format' => ['sometimes', Rule::in(['json', 'csv'])],
        ]);
    }

    private function csvRows(array $report): array
    {
        $rows = [['Section', 'Date / Period', 'Name', 'Username', 'Metric', 'Value', 'Details']];
        $labels = [
            'paid_bookings' => 'Paid bookings',
            'pending_bookings' => 'Pending bookings',
            'cancelled_bookings' => 'Cancelled bookings',
            'booked_hours' => 'Booked hours',
            'available_hours' => 'Available hours',
            'occupancy_percent' => 'Occupancy percent',
            'booking_cash_collected' => 'Booking cash collected',
            'membership_card_sales' => 'Membership card sales',
            'total_cash_collected' => 'Total cash collected',
            'average_booking_cash' => 'Average booking cash',
            'membership_cash_share_percent' => 'Membership share of cash percent',
            'credits_used_on_bookings' => 'Credits used on bookings (informational)',
        ];

        foreach (['current' => 'Current', 'previous' => 'Previous'] as $key => $periodLabel) {
            foreach ($labels as $metric => $label) {
                $rows[] = [
                    'Summary',
                    $periodLabel.' period',
                    '',
                    '',
                    $label,
                    $report['summary'][$key][$metric] ?? 0,
                    $key === 'current' ? $report['period']['range'] : $report['period']['previous_from'].' to '.$report['period']['previous_to'],
                ];
            }
        }

        foreach ($report['calendar']['days'] as $day) {
            $rows[] = ['Booking calendar', $day['date'], '', '', 'Paid bookings', $day['bookings'], 'Activity level '.$day['level']];
            $rows[] = ['Booking calendar', $day['date'], '', '', 'Booked hours', $day['booked_hours'], ''];
        }

        if ($report['weekday_average']['available']) {
            foreach ($report['weekday_average']['days'] as $day) {
                $weekday = $this->weekdayName((int) $day['weekday']);
                $rows[] = ['Weekday average', $report['period']['range'], '', '', $weekday.' average bookings per day', $day['average_bookings'], ''];
            }
        } else {
            $rows[] = ['Weekday average', $report['period']['range'], '', '', 'Not enough data yet', '', ''];
        }

        foreach ($report['peak_hours'] as $cell) {
            $rows[] = [
                'Peak hours',
                $report['period']['range'],
                '',
                '',
                $this->weekdayName((int) $cell['weekday']).' '.$cell['hour'].':00 booked hours',
                $cell['booked_hours'],
                'Available hours: '.$cell['available_hours'],
            ];
        }

        foreach ($report['players']['items'] as $player) {
            $rows[] = [
                'Most active players',
                $report['players']['range'],
                $player['display_name'],
                $player['username'],
                'Paid bookings',
                $player['paid_bookings'],
                'Booked hours: '.$player['booked_hours'].'; Open play sessions: '.$player['open_play_sessions'],
            ];
        }

        $current = $report['summary']['current'];
        $previous = $report['summary']['previous'];
        $rows[] = [
            'Overall occupancy',
            $report['period']['range'],
            '',
            '',
            'Booked hours / available hours',
            $current['booked_hours'].' / '.$current['available_hours'],
            'Occupancy: '.$current['occupancy_percent'].'%; previous period: '.$previous['occupancy_percent'].'%',
        ];

        foreach ([
            'booking_cash_collected' => 'Booking cash collected',
            'membership_card_sales' => 'Membership card sales',
            'total_cash_collected' => 'Total cash collected',
            'average_booking_cash' => 'Average booking cash',
            'membership_cash_share_percent' => 'Share from memberships (percent)',
            'credits_used_on_bookings' => 'Credits used on bookings (informational, not cash)',
        ] as $metric => $label) {
            $rows[] = [
                'Revenue summary',
                $report['period']['range'],
                '',
                '',
                $label,
                $current[$metric],
                'Previous period: '.$previous[$metric],
            ];
        }

        foreach ($report['cancellations']['by_weekday'] as $day) {
            $rows[] = [
                'Cancellations',
                $report['period']['range'],
                '',
                '',
                $this->weekdayName((int) $day['weekday']).' cancelled',
                $day['cancelled'],
                'Bookings: '.$day['bookings'].'; cancellation rate: '.round($day['rate'] * 100, 2).'%',
            ];
        }
        $rows[] = [
            'Cancellations',
            'Current',
            '',
            '',
            $report['cancellations']['cancelled_label'],
            '',
            'Current pending bookings: '.$report['cancellations']['current_pending_count'],
        ];

        return $rows;
    }

    private function weekdayName(int $weekday): string
    {
        return ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'][$weekday] ?? 'Unknown';
    }

    private static function neutralizeCsvCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (! is_scalar($value)) {
            throw new RuntimeException('Algorithm Reports CSV cells must be scalar values.');
        }

        $cell = (string) $value;
        if (preg_match('/^[\t\r\n ]*[=+\-@]/', $cell) === 1) {
            return "'".$cell;
        }

        return $cell;
    }
}
