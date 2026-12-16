<?php

namespace App\Console\Commands;

use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Exceptions\CsvImportException;

class ImportNorthbank extends Command
{
    public const PARTNER = 'northbank';

    private const HEADER = ['Report Date', 'Tracking ID', 'Sign Ups', 'First Depositors', 'Net Commission (ZAR)'];

    private const CAMPAIGNS = ['NB-A' => 101, 'NB-B' => 202];

    protected $signature = 'partners:import-northbank
        {path : Northbank Affiliate Report CSV}
        {--dry-run : Validate and show the daily totals without writing}';

    protected $description = 'Import one Northbank ZA CSV, replacing every day it contains';

    public function handle(): int
    {
        try {
            $rows = $this->parse($this->argument('path'));
        } catch (CsvImportException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $days = array_values(array_unique(array_column($rows, 'day')));
        sort($days);

        if ($this->option('dry-run')) {
            $this->info('DRY RUN: nothing written.');
        } else {
            DB::transaction(function () use ($rows, $days) {
                DB::table('partner_reports')->where('partner', self::PARTNER)->whereIn('day', $days)->delete();
                // Chunks keep each statement under SQLite's limit on bound values.
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('partner_reports')->insert($chunk);
                }
            });
            $this->info(sprintf('Imported %d row(s), replacing %d day(s).', count($rows), count($days)));
        }

        $this->table(['Day', 'Registrations', 'First deposits', 'Commission (ZAR)'], array_map(function ($day) use ($rows) {
            $dayRows = array_filter($rows, fn ($r) => $r['day'] === $day);

            return [
                $day,
                array_sum(array_column($dayRows, 'registrations')),
                array_sum(array_column($dayRows, 'first_deposits')),
                self::zar(array_sum(array_column($dayRows, 'commission_minor'))),
            ];
        }, $days));

        return self::SUCCESS;
    }

    /** Reads and validates the whole file; throws on the first problem, before anything is written. */
    private function parse(string $path): array
    {
        if (! is_file($path) || ! is_readable($path) || ($handle = fopen($path, 'r')) === false) {
            throw new CsvImportException("Cannot read file: {$path}");
        }

        try {
            // Skip a BOM before the CSV reader sees it, or a quoted first field keeps its quotes.
            if (fread($handle, 3) !== "\xEF\xBB\xBF") {
                rewind($handle);
            }

            $rows = [];
            $line = 0;
            $headerSeen = false;
            while (($fields = fgetcsv($handle, null, ',', '"', '')) !== false) {
                $line++; // shortcut: counts CSV records, not physical lines; a quoted field with a newline shifts later line numbers, track physical lines if partners ever send multi-line fields
                if (count($fields) === 1 && trim((string) $fields[0]) === '') {
                    continue; // blank or whitespace-only line
                }
                $fields = array_map('trim', $fields);

                if (! $headerSeen) {
                    if ($fields !== self::HEADER) {
                        throw new CsvImportException("Line {$line}: unexpected header, expected: ".implode(',', self::HEADER));
                    }
                    $headerSeen = true;

                    continue;
                }

                $row = $this->parseRow($fields, $line);
                $key = $row['day'].'|'.$row['code'];
                if (isset($rows[$key])) {
                    throw new CsvImportException("Line {$line}: duplicate Tracking ID {$row['code']} for {$row['day']}");
                }
                $rows[$key] = $row;
            }
        } finally {
            fclose($handle);
        }

        if ($rows === []) {
            throw new CsvImportException('File has no data rows');
        }

        return array_values($rows);
    }

    /** Validates one data row and maps it to a partner_reports record. */
    private function parseRow(array $fields, int $line): array
    {
        if (count($fields) !== count(self::HEADER)) {
            throw new CsvImportException("Line {$line}: expected ".count(self::HEADER).' fields, got '.count($fields));
        }
        [$date, $code, $registrations, $deposits, $commission] = $fields;

        $day = DateTimeImmutable::createFromFormat('!d/m/Y', $date);
        if ($day === false || $day->format('d/m/Y') !== $date) {
            throw new CsvImportException("Line {$line}: invalid date '{$date}', expected DD/MM/YYYY");
        }
        if ($code === '') {
            throw new CsvImportException("Line {$line}: empty Tracking ID");
        }
        // Length limits stop (int) from silently capping huge values at PHP_INT_MAX.
        if (! preg_match('/^\d{1,9}$/', $registrations) || ! preg_match('/^\d{1,9}$/', $deposits)) {
            throw new CsvImportException("Line {$line}: Sign Ups and First Depositors must be whole numbers from 0 to 999999999");
        }
        if (! preg_match('/^(-?)(\d{1,15})\.(\d{2})$/', $commission, $m)) {
            throw new CsvImportException("Line {$line}: invalid commission '{$commission}', expected e.g. 12.34 or -0.75, at most 15 digits before the point");
        }

        return [
            'partner' => self::PARTNER,
            'day' => $day->format('Y-m-d'),
            'code' => $code,
            'campaign' => self::CAMPAIGNS[$code] ?? null,
            'registrations' => (int) $registrations,
            'first_deposits' => (int) $deposits,
            // String digits, never floats: "120.45" -> 12045 exactly.
            'commission_minor' => (int) ($m[2].$m[3]) * ($m[1] === '-' ? -1 : 1),
        ];
    }

    /**
     * Formats cents as rands for display: 16970 -> "169.70", 5 -> "0.05", -75 -> "-0.75".
     * Integer maths only, matching how commission is parsed (no float rounding).
     */
    private static function zar(int $minor): string
    {
        $sign = $minor < 0 ? '-' : '';
        $rands = intdiv(abs($minor), 100);                                   // whole rands: 16970 -> 169
        $cents = str_pad((string) (abs($minor) % 100), 2, '0', STR_PAD_LEFT); // leftover cents, always 2 digits: 5 -> "05"

        return "{$sign}{$rands}.{$cents}";
    }
}
