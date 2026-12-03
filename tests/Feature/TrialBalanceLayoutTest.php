<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TrialBalanceLayoutTest extends TestCase
{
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
        $columns = ['ACCOUNT TITLES', 'BEGINNING BALANCE', 'DEBIT', 'CREDIT'];
        foreach (['erp.reports.trial-balance', 'erp.reports.workbook'] as $route) {
            $response = $this->get(route($route, ['report' => 'trial-balance', 'period' => '2026-11']))
                ->assertOk()->assertSee('AS OF NOVEMBER 30, 2026')->assertDontSee('<th>SALES BOOK</th>', false);
            $data = $response->original->getData();
            $this->assertSame($columns, $data['activeReport']['columns']);
            foreach ([[100, 125, 0], [-100, 0, 125], [50, 0, 50], [-50, 0, 0]] as $index => $expected) {
                $row = collect($data['rows'])->firstWhere('__account_id', $ids[$index]);
                $this->assertEquals($expected, [$row['BEGINNING BALANCE'], $row['DEBIT'], $row['CREDIT']]);
            }
            $totals = $route === 'erp.reports.trial-balance' ? $data['totals'] : end($data['rows']);
            $this->assertSame('TOTAL', $totals['ACCOUNT TITLES']);
            $details = collect($data['rows'])->filter(function ($row) { return isset($row['__account_id']); });
            $this->assertEquals($details->sum('DEBIT'), $totals['DEBIT']);
            $this->assertEquals($details->sum('CREDIT'), $totals['CREDIT']);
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
