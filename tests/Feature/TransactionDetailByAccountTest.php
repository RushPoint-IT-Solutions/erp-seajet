<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TransactionDetailByAccountTest extends TestCase
{
    public function test_bill_expenses_and_source_names_and_descriptions_survive_bank_filter()
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--seed' => true]);
        $this->actingAsAdmin();
        DB::table('journal_entry_lines')->delete();
        DB::table('journal_entries')->delete();
        $bill = DB::table('purchase_documents')->first();
        DB::table('purchase_documents')->where('id', $bill->id)->update([
            'document_date' => '2026-11-05', 'memo' => 'November freight expense', 'status' => 'posted',
        ]);
        $vendorName = DB::table('suppliers')->where('id', $bill->supplier_id)->value('name');
        $expense = DB::table('accounts')->insertGetId(['company_id' => $bill->company_id, 'account_category_id' => DB::table('accounts')->value('account_category_id'), 'code' => 'QA-EXP', 'name' => 'Freight Expense', 'type' => 'Expenses']);
        $payable = DB::table('accounts')->insertGetId(['company_id' => $bill->company_id, 'account_category_id' => DB::table('accounts')->value('account_category_id'), 'code' => 'QA-AP', 'name' => 'A/P Trade BDO - PHP', 'type' => 'Liabilities']);
        $cash = DB::table('accounts')->insertGetId(['company_id' => $bill->company_id, 'account_category_id' => DB::table('accounts')->value('account_category_id'), 'code' => 'QA-CASH', 'name' => 'Cash in Bank BDO', 'type' => 'Assets']);
        $payment = DB::table('payments')->first();
        DB::table('payments')->where('id', $payment->id)->update([
            'supplier_id' => $bill->supplier_id, 'bill_no' => $bill->document_no, 'payment_date' => '2026-11-05',
            'status' => 'released', 'voucher_description' => 'Freight payment description',
        ]);
        foreach ([['purchase_document', $bill->id, 'QA-BILL', $expense, $payable], ['payment', $payment->id, 'QA-PAYMENT', $payable, $cash]] as $fixture) {
            $journal = DB::table('journal_entries')->insertGetId([
                'company_id' => $bill->company_id, 'journal_no' => $fixture[2], 'reference_no' => $fixture[2],
                'journal_date' => '2026-11-05', 'source_module' => 'AP', 'source_type' => $fixture[0],
                'source_id' => $fixture[1], 'status' => 'posted',
            ]);
            foreach ([[$fixture[3], 100, 0], [$fixture[4], 0, 100]] as $entry) {
                DB::table('journal_entry_lines')->insert([
                    'journal_entry_id' => $journal, 'account_id' => $entry[0], 'debit' => $entry[1], 'credit' => $entry[2],
                    'description' => 'Automatic settlement text',
                ]);
            }
        }
        $response = $this->get(route('erp.reports.workbook', ['report' => 'transaction-detail-by-account', 'period' => '2026-11', 'bank' => 'BDO']))->assertOk();
        $details = collect($response->original->getData()['rows'])->filter(function ($row) { return isset($row['NUM']); });
        $this->assertCount(4, $details);
        $this->assertEquals(0, $details->sum('AMOUNT'));
        $this->assertSame([$vendorName], $details->pluck('NAME')->unique()->values()->all());
        $this->assertSame('November freight expense', $details->firstWhere('NUM', 'QA-BILL')['MEMO']);
        $this->assertSame('Freight payment description', $details->firstWhere('NUM', 'QA-PAYMENT')['MEMO']);
        $this->assertEquals(100, $details->firstWhere('ACCOUNT', 'QA-EXP - Freight Expense')['DEBIT']);
    }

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
