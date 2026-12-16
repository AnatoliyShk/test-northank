<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// Keeps Laravel's default welcome route, so the stock ExampleTest passes.
Route::view('/', 'welcome');

Route::get('/reports/partners-summary', function (Request $request) {
    $filters = $request->validate([
        'partner' => ['required', 'string'],
        'day' => ['required', 'date_format:Y-m-d'],
    ]);

    $rows = DB::table('partner_reports')
        ->where($filters)
        ->select('campaign')
        ->selectRaw('SUM(registrations) AS registrations, SUM(first_deposits) AS first_deposits, SUM(commission_minor) AS commission_minor')
        ->groupBy('campaign')
        ->orderBy('campaign')
        ->get();

    return response()->json(['data' => $rows]);
});
