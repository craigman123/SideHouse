<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SystemIntegrityData;
use Illuminate\Http\Request;

class Admin_DashboardController extends Controller
{
    public function index(Request $request, SystemIntegrityData $integrity)
    {
        return view('admin.admin_dashboard', [
            'systemIntegrity' => $integrity->get($request->boolean('refresh')),
        ]);
    }
}
