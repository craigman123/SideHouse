<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AlgorithmReportsData;
use App\Services\UserAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AlgorithmReportsController extends Controller
{
    public function index(Request $request, UserAccessService $access): View
    {
        $view = $access->effectiveRole($request->user(), $request) === 'owner'
            ? 'owner.algorithm-reports.index'
            : 'admin.algorithm-reports.index';

        return view($view, [
            'dataUrl' => role_route('admin.algorithm-reports.data'),
        ]);
    }

    public function data(Request $request, AlgorithmReportsData $reports): JsonResponse
    {
        $validated = $request->validate([
            'range' => ['sometimes', Rule::in(['this_month', 'last_month', 'last_3_months'])],
            'month' => ['sometimes', 'date_format:Y-m'],
            'players_range' => ['sometimes', Rule::in(['7d', '30d', '3m', 'all'])],
        ]);

        return response()->json($reports->forReport(
            $validated['range'] ?? 'this_month',
            $validated['month'] ?? now('Asia/Manila')->format('Y-m'),
            $validated['players_range'] ?? '30d',
        ));
    }
}
