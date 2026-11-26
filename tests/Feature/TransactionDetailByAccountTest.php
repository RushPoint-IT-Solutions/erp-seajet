<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TransactionDetailByAccountTest extends TestCase
{
    public function test_month_bank_filters_and_account_subtotals()
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--seed' => true]);
        $this->actingAsAdmin();
        $account = (array) DB::table('accounts')->first();
        unset($account['id']);
        $account['code'] = 'QA-BDO';
        $account['name'] = 'QA Expense BDO';
        $expenseId = DB::table('accounts')->insertGetId($account);
        $account['code'] = 'QA-METRO';
        $account['name'] = 'QA Cash Metrobank';
        $metroId = DB::table('accounts')->insertGetId($account);
        foreach ([['2026-11-05', $expenseId, 125], ['2026-10-05', $expenseId, 999], ['2026-11-05', $metroId, 750]] as $i => $fixture) {
            $journalId = DB::table('journal_entries')->insertGetId([
                'company_id' => $account['company_id'], 'journal_no' => 'QA-DETAIL-'.$i,
                'journal_date' => $fixture[0], 'source_module' => 'GL', 'status' => 'posted',
            ]);
            DB::table('journal_entry_lines')->insert([
                'journal_entry_id' => $journalId, 'account_id' => $fixture[1], 'debit' => $fixture[2], 'credit' => 0,
            ]);
        }
        $url = route('erp.reports.workbook', ['report' => 'transaction-detail-by-account']);
        $this->get($url.'?period=2026-11&bank=BDO')->assertOk()
            ->assertSee('TRANSACTION DETAIL BY ACCOUNT')->assertSee('Month')->assertSee('Metrobank')
            ->assertViewHas('period', '2026-11')
            ->assertViewHas('rows', function ($rows) {
                $details = collect($rows)->filter(function ($row) { return isset($row['NUM']) && strpos($row['NUM'], 'QA-DETAIL-') === 0; })->values();
                if ($details->count() !== 1 || $details[0]['AMOUNT'] !== 125.0 || $details[0]['BALANCE'] !== 125.0) {
                    return false;
                }
                $subtotal = collect($rows)->firstWhere('ACCOUNT', 'Total QA-BDO - QA Expense BDO');
                if (!$subtotal || $subtotal['AMOUNT'] !== 125.0) { return false; }
                foreach ($rows as $row) {
                    if (isset($row['DATE']) && substr($row['DATE'], 0, 7) !== '2026-11') {
                        return false;
                    }
                }
                return true;
            });
        $this->get($url.'?period=2026-11&bank=INVALID')->assertStatus(302)->assertSessionHasErrors('bank');
        $this->get($url.'?period=2026-13')->assertStatus(302)->assertSessionHasErrors('period');
    }
}
