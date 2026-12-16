<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PartnerSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_partner_summary(): void
    {
        DB::table('partner_reports')->insert([
            'partner' => 'legacy', 'day' => '2026-06-02', 'code' => 'OLD',
            'campaign' => 7, 'registrations' => 4, 'first_deposits' => 1,
            'commission_minor' => 1250,
        ]);

        $this->getJson('/reports/partners-summary?partner=legacy&day=2026-06-02')
            ->assertOk()
            ->assertExactJson(['data' => [[
                'campaign' => 7, 'registrations' => 4, 'first_deposits' => 1,
                'commission_minor' => 1250,
            ]]]);
    }
}
