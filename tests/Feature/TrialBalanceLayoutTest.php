<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TrialBalanceLayoutTest extends TestCase
{
    public function test_beginning_balance_accumulates_all_prior_months_and_matches_previous_month_closing()
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--seed' => true]);
        $this->actingAsAdmin();

        $template = (array) DB::table('accounts')->where('company_id', 1)->first();
        unset($template['id']);
        $ids = [];
        foreach ([1000, -1000] as $index => $opening) {
            $ids[] = DB::table('accounts')->insertGetId(array_merge($template, [
                'code' => 'TB-CARRY-'.$index, 'name' => 'Carry forward '.$index,
                'type' => 'Assets', 'opening_balance' => $opening,
                'account_category_id' => DB::table('account_categories')->where('normal_balance', 'debit')->value('id'),
            ]));
        }
        foreach ([
            ['2025-12-31', 200], ['2026-09-30', -50], ['2026-10-31', 100],
            ['2026-11-01', -25], ['2026-11-30', 10], ['2026-12-01', 999],
        ] as $index => $fixture) {
            $journalId = DB::table('journal_entries')->insertGetId([
                'company_id' => 1, 'journal_no' => 'TB-CARRY-'.$index,
                'journal_date' => $fixture[0], 'source_module' => 'GL', 'status' => 'posted',
            ]);
            foreach ($ids as $side => $accountId) {
                $amount = $side === 0 ? $fixture[1] : -$fixture[1];
                DB::table('journal_entry_lines')->insert([
                    'journal_entry_id' => $journalId, 'account_id' => $accountId,
                    'debit' => max(0, $amount), 'credit' => max(0, -$amount),
                ]);
            }
        }
        foreach (['erp.reports.trial-balance', 'erp.reports.workbook'] as $route) {
            $previous = null;
            foreach (['2026-10' => [1150, 1250], '2026-11' => [1250, 1235], '2026-12' => [1235, 2234]] as $period => $expected) {
                $response = $this->get(route($route, ['report' => 'trial-balance', 'period' => $period]))->assertOk();
                $rows = collect($response->original->getData()['rows'])->whereIn('__account_id', $ids)->keyBy('__account_id');
                foreach ($ids as $side => $accountId) {
                    $sign = $side === 0 ? 1 : -1;
                    $this->assertEquals($sign * $expected[0], $rows[$accountId]['BEGINNING BALANCE']);
                    $this->assertEquals($sign * $expected[1], $rows[$accountId]['ENDING TRIAL BALANCE']);
                    $movement = $sign * ($expected[1] - $expected[0]);
                    $this->assertEquals(max(0, $movement), $rows[$accountId]['DEBIT']);
                    $this->assertEquals(max(0, -$movement), $rows[$accountId]['CREDIT']);
                    $this->assertEquals($sign * $expected[1], $rows[$accountId]['TOTAL']);
                    if ($previous !== null) {
                        $this->assertEquals($previous[$accountId]['ENDING TRIAL BALANCE'], $rows[$accountId]['BEGINNING BALANCE']);
                    }
                }
                $previous = $rows;
            }
        }
        $this->getJson(route('erp.reports.trial-balance.drilldown', [
            'period' => '2026-11', 'account_id' => $ids[0], 'column' => 'CURRENT TRANSACTIONS',
        ]))->assertOk()->assertJson(['total' => -15])->assertJsonCount(2, 'entries');
        $export = $this->get(route('erp.reports.workbook-excel', ['report' => 'trial-balance', 'period' => '2026-11']))->assertOk();
        $path = $export->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        try {
            $zip->open($path);
            $sheet = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
            $found = 0;
            foreach ($sheet->sheetData->row as $row) {
                foreach ([0, 1] as $side) {
                    if ((string) $row->c[0]->is->t === 'TB-CARRY-'.$side.' - Carry forward '.$side) {
                        $this->assertEquals($side === 0 ? 1250 : -1250, (float) $row->c[1]->v);
                        $found++;
                    }
                }
            }
            $this->assertSame(2, $found);
        } finally {
            $zip->close();
            @unlink($path);
        }
    }

    public function test_reference_layout_shows_opening_and_net_ending_balances_in_both_views_and_export()
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--seed' => true]);
        $this->actingAsAdmin();

        $template = (array) DB::table('accounts')->where('company_id', 1)->first();
        unset($template['id']);
        $ids = [];
        foreach (['QA Debit', 'QA Credit', 'QA Reversed', 'QA Cleared'] as $i => $name) {
            $ids[] = DB::table('accounts')->insertGetId(array_merge($template, [
                'code' => 'TB-QA-'.$i, 'name' => $name, 'type' => 'Assets', 'opening_balance' => 0,
            ]));
        }
        foreach ([
            ['2026-10-31', [[100, 0], [0, 100], [50, 0], [0, 50]]],
            ['2026-11-15', [[25, 0], [0, 25], [0, 100], [50, 0]]],
            ['2026-12-01', [[999, 0], [0, 999], [0, 0], [0, 0]]],
        ] as $i => $fixture) {
            $journalId = DB::table('journal_entries')->insertGetId([
                'company_id' => 1, 'journal_no' => 'TB-LAYOUT-'.$i, 'journal_date' => $fixture[0],
                'source_module' => 'GL', 'status' => 'posted',
            ]);
            foreach ($fixture[1] as $index => $amounts) {
                DB::table('journal_entry_lines')->insert([
                    'journal_entry_id' => $journalId, 'account_id' => $ids[$index],
                    'debit' => $amounts[0], 'credit' => $amounts[1],
                ]);
            }
        }
        $columns = ['ACCOUNT TITLES', 'BEGINNING BALANCE', 'DEBIT', 'CREDIT', 'TOTAL'];
        foreach (['erp.reports.trial-balance', 'erp.reports.workbook'] as $route) {
            $response = $this->get(route($route, ['report' => 'trial-balance', 'period' => '2026-11']))
                ->assertOk()->assertSee('AS OF NOVEMBER 30, 2026')->assertDontSee('<th>SALES BOOK</th>', false);
            $data = $response->original->getData();
            $this->assertSame($columns, $data['activeReport']['columns']);
            foreach ([[100, 25, 0], [-100, 0, 25], [50, 0, 100], [-50, 50, 0]] as $index => $expected) {
                $row = collect($data['rows'])->firstWhere('__account_id', $ids[$index]);
                $this->assertEquals($expected, [$row['BEGINNING BALANCE'], $row['DEBIT'], $row['CREDIT']]);
                $this->assertEquals($expected[0] + $expected[1] - $expected[2], $row['TOTAL']);
            }
            $totals = $route === 'erp.reports.trial-balance' ? $data['totals'] : end($data['rows']);
            $this->assertSame('TOTAL', $totals['ACCOUNT TITLES']);
            $details = collect($data['rows'])->filter(function ($row) { return isset($row['__account_id']); });
            $this->assertEquals($details->sum('DEBIT'), $totals['DEBIT']);
            $this->assertEquals($details->sum('CREDIT'), $totals['CREDIT']);
            $this->assertEquals($details->sum('TOTAL'), $totals['TOTAL']);
            $this->assertEquals($totals['BEGINNING BALANCE'] + $totals['DEBIT'] - $totals['CREDIT'], $totals['TOTAL']);
        }
        $response = $this->get(route('erp.reports.workbook-excel', ['report' => 'trial-balance', 'period' => '2026-11']))->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        try {
            $zip->open($path);
            $sheet = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
            $sheet->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $headers = [];
            foreach ($sheet->xpath('//s:row[@r="5"]')[0]->c as $cell) {
                $headers[] = (string) $cell->is->t;
            }
            $this->assertSame($columns, $headers);
            $this->assertCount(0, $sheet->xpath('//s:autoFilter'));
            $this->assertSame('0', (string) $sheet->sheetViews->sheetView['showGridLines']);
            $this->assertSame('portrait', (string) $sheet->pageSetup['orientation']);
            $styles = simplexml_load_string($zip->getFromName('xl/styles.xml'));
            $headerStyle = $styles->cellXfs->xf[(int) $sheet->sheetData->row[3]->c[0]['s']];
            $this->assertSame('0', (string) $headerStyle['fillId']);
            $this->assertSame('2', (string) $headerStyle['borderId']);
            $bodyStyle = $styles->cellXfs->xf[(int) $sheet->sheetData->row[4]->c[1]['s']];
            $this->assertSame('0', (string) $bodyStyle['borderId']);
            $this->assertSame('164', (string) $bodyStyle['numFmtId']);
            $totalRow = $sheet->sheetData->row[count($sheet->sheetData->row) - 1];
            $totalStyle = $styles->cellXfs->xf[(int) $totalRow->c[1]['s']];
            $this->assertSame('3', (string) $totalStyle['borderId']);
            $this->assertContains('AS OF NOVEMBER 30, 2026', $zip->getFromName('xl/worksheets/sheet1.xml'));
            $this->assertSame('TOTAL', (string) $sheet->sheetData->row[count($sheet->sheetData->row) - 1]->c[0]->is->t);
        } finally {
            $zip->close();
            @unlink($path);
        }
    }
}
