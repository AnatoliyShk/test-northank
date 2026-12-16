<?php

namespace Tests\Feature;

use App\Console\Commands\ImportNorthbank;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NorthbankImportTest extends TestCase
{
    use RefreshDatabase;

    private array $tempFiles = [];

    private const HEADER = "Report Date,Tracking ID,Sign Ups,First Depositors,Net Commission (ZAR)\n";

    private const FINAL_JUNE_2 = [
        ['campaign' => null, 'registrations' => 2, 'first_deposits' => 0, 'commission_minor' => -75],
        ['campaign' => 101, 'registrations' => 11, 'first_deposits' => 2, 'commission_minor' => 12045],
        ['campaign' => 202, 'registrations' => 5, 'first_deposits' => 1, 'commission_minor' => 5000],
    ];

    private const FINAL_JUNE_3 = [
        ['campaign' => 101, 'registrations' => 4, 'first_deposits' => 0, 'commission_minor' => 0],
    ];

    // Check 1: portal match, and the correction (NB-OLD would make the null row {5, 1, 1925}).
    public function test_both_deliveries_match_the_portal(): void
    {
        $this->importBoth();

        $this->assertSame(self::FINAL_JUNE_2, $this->summary('2026-06-02'));
        $this->assertSame(self::FINAL_JUNE_3, $this->summary('2026-06-03'));

        $portal = array_map('str_getcsv', array_slice(file(base_path('fixtures/portal.csv'), FILE_IGNORE_NEW_LINES), 1));
        foreach ($portal as [$day, $registrations, $deposits, $zar]) {
            $rows = $this->summary($day);
            $this->assertSame(
                [(int) $registrations, (int) $deposits, (int) str_replace('.', '', $zar)],
                [array_sum(array_column($rows, 'registrations')), array_sum(array_column($rows, 'first_deposits')), array_sum(array_column($rows, 'commission_minor'))],
                "Daily total for {$day} differs from the portal",
            );
        }
    }

    // Check 2
    public function test_replaying_a_delivery_changes_nothing(): void
    {
        $this->importBoth();
        $before = [$this->summary('2026-06-02'), $this->summary('2026-06-03')];

        $this->import(base_path('fixtures/replacement.csv'))->assertSuccessful();

        $this->assertSame($before, [$this->summary('2026-06-02'), $this->summary('2026-06-03')]);
    }

    // Check 3: the bad row comes last, so an import that writes row by row would be caught.
    #[DataProvider('malformedFiles')]
    public function test_failed_import_leaves_previous_report_intact(string $content): void
    {
        $this->importBoth();

        $this->import($this->csv($content))->assertFailed();

        $this->assertSame(self::FINAL_JUNE_2, $this->summary('2026-06-02'));
        $this->assertSame(self::FINAL_JUNE_3, $this->summary('2026-06-03'));
    }

    public static function malformedFiles(): array
    {
        $good = "02/06/2026,NB-A,99,9,999.99\n";

        return [
            'empty file' => [''],
            'header only' => [self::HEADER],
            'wrong header' => ["Date,Tracking ID,Sign Ups,First Depositors,Net Commission (ZAR)\n".$good],
            'wrong field count' => [self::HEADER.$good."02/06/2026,NB-B,5,1\n"],
            'impossible date' => [self::HEADER.$good."31/02/2026,NB-B,5,1,50.00\n"],
            'wrong date format' => [self::HEADER.$good."2026-06-02,NB-B,5,1,50.00\n"],
            'empty tracking id' => [self::HEADER.$good."02/06/2026,,5,1,50.00\n"],
            'negative count' => [self::HEADER.$good."02/06/2026,NB-B,-5,1,50.00\n"],
            'commission without 2 decimals' => [self::HEADER.$good."02/06/2026,NB-B,5,1,50.5\n"],
            'count too long' => [self::HEADER.$good."02/06/2026,NB-B,99999999999999999999,1,50.00\n"],
            'commission too long' => [self::HEADER.$good."02/06/2026,NB-B,5,1,9999999999999999.00\n"],
            'duplicate tracking id' => [self::HEADER.$good."02/06/2026,NB-A,1,0,1.00\n"],
        ];
    }

    public function test_missing_file_fails(): void
    {
        $this->import(base_path('fixtures/missing.csv'))->assertFailed();
    }

    // Check 4
    public function test_dry_run_writes_nothing(): void
    {
        $this->import(base_path('fixtures/initial.csv'))->assertSuccessful();
        $before = $this->summary('2026-06-02');

        $this->import(base_path('fixtures/replacement.csv'), dryRun: true)
            ->expectsOutputToContain('169.70')
            ->assertSuccessful();
        $this->import($this->csv(self::HEADER."02/06/2026,NB-A,1,0,1.5\n"), dryRun: true)->assertFailed();

        $this->assertSame($before, $this->summary('2026-06-02'));
    }

    // Check 6 (check 5 is the untouched PartnerSummaryTest)
    public function test_bom_crlf_padded_codes_and_whitespace_lines_are_tolerated(): void
    {
        $this->import(base_path('fixtures/initial.csv'))->assertSuccessful();
        $content = str_replace(["\n", 'NB-A'], ["\r\n", ' NB-A '], file_get_contents(base_path('fixtures/replacement.csv')));

        $this->import($this->csv("\xEF\xBB\xBF".$content."   \r\n"))->assertSuccessful();

        $this->assertSame(self::FINAL_JUNE_2, $this->summary('2026-06-02'));
        $this->assertSame(self::FINAL_JUNE_3, $this->summary('2026-06-03'));
    }

    // The BOM must be removed before trimming and the blank-line check, or these prefixes break the header.
    #[DataProvider('headerPrefixes')]
    public function test_bom_blank_lines_and_spaces_before_the_header_are_tolerated(string $prefix): void
    {
        $this->import(base_path('fixtures/initial.csv'))->assertSuccessful();

        $this->import($this->csv($prefix.file_get_contents(base_path('fixtures/replacement.csv'))))->assertSuccessful();

        $this->assertSame(self::FINAL_JUNE_2, $this->summary('2026-06-02'));
    }

    public static function headerPrefixes(): array
    {
        return ['blank line' => ["\n"], 'BOM then blank line' => ["\xEF\xBB\xBF\r\n"], 'BOM then space' => ["\xEF\xBB\xBF "]];
    }

    public function test_bom_before_a_quoted_header_is_tolerated(): void
    {
        $this->import(base_path('fixtures/initial.csv'))->assertSuccessful();
        $lines = file(base_path('fixtures/replacement.csv'));
        $lines[0] = '"'.str_replace(',', '","', trim($lines[0]))."\"\n";

        $this->import($this->csv("\xEF\xBB\xBF".implode('', $lines)))->assertSuccessful();

        $this->assertSame(self::FINAL_JUNE_2, $this->summary('2026-06-02'));
    }

    protected function tearDown(): void
    {
        array_map('unlink', $this->tempFiles);
        parent::tearDown();
    }

    private function importBoth(): void
    {
        $this->import(base_path('fixtures/initial.csv'))->assertSuccessful();
        $this->import(base_path('fixtures/replacement.csv'))->assertSuccessful();
    }

    private function import(string $path, bool $dryRun = false)
    {
        return $this->artisan('partners:import-northbank', ['path' => $path, '--dry-run' => $dryRun]);
    }

    private function summary(string $day): array
    {
        return $this->getJson('/reports/partners-summary?partner='.ImportNorthbank::PARTNER."&day={$day}")
            ->assertOk()
            ->json('data');
    }

    private function csv(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'northbank');
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $path;
    }
}
