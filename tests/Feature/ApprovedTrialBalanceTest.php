<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Accounting\PostingService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ApprovedTrialBalanceTest extends TestCase
{
    public function test_approved_bills_follow_period_and_bank_filters_and_are_not_duplicated_after_posting()
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--seed' => true]);
        $this->actingAsAdmin();
        DB::table('journal_entry_lines')->delete();
        DB::table('journal_entries')->delete();
        DB::table('accounts')->update(['opening_balance' => 0]);
        DB::table('purchase_documents')->update(['status' => 'draft', 'approval_status' => 'For Approval', 'journal_entry_id' => null]);
        $expense = DB::table('accounts')->insertGetId(['company_id' => 1, 'code' => 'QA-EXP', 'name' => 'Approved Expense', 'type' => 'Expenses', 'account_category_id' => DB::table('account_categories')->where('normal_balance', 'debit')->value('id'), 'is_active' => true]);
        $ap = DB::table('accounts')->insertGetId(['company_id' => 1, 'code' => 'QA-AP', 'name' => 'A/P Trade Metrobank PHP', 'type' => 'Accounts Payable', 'account_category_id' => DB::table('account_categories')->where('normal_balance', 'credit')->value('id'), 'is_active' => true]);
        $source = (array) DB::table('purchase_documents')->first();
        unset($source['id']);
        $billId = DB::table('purchase_documents')->insertGetId(array_merge($source, [
            'document_no' => 'APPROVED-QA', 'document_date' => '2026-10-15', 'currency' => 'PHP', 'exchange_rate' => 1,
            'status' => 'approved', 'approval_status' => 'Approved', 'posting_status' => 'unposted',
            'journal_entry_id' => null, 'opening_balance_control_account_id' => null,
            'ap_account' => 'A/P Trade Metrobank PHP', 'gross_amount' => 100, 'subtotal' => 100,
            'tax_total' => 0, 'withholding_tax_amount' => 0, 'grand_total' => 100, 'paid_total' => 0,
        ]));
        DB::table('vendor_bill_lines')->insert(['purchase_document_id' => $billId, 'account_id' => $expense, 'account_name' => 'Approved Expense', 'amount' => 100]);
        $fixture = (array) DB::table('purchase_documents')->where('id', $billId)->first();
        unset($fixture['id']);
        foreach (['draft', 'voided', 'cancelled'] as $status) {
            DB::table('purchase_documents')->insert(array_merge($fixture, [
                'document_no' => 'EXCLUDED-'.$status, 'status' => $status,
                'approval_status' => $status === 'draft' ? 'For Approval' : 'Approved',
            ]));
        }
        foreach ([['2026-10', 'METROBANK', 0, 100], ['2026-11', 'METROBANK', 100, 0], ['2026-10', 'BDO', 0, 0]] as $case) {
            $data = $this->get(route('erp.reports.trial-balance', ['period' => $case[0], 'bank' => $case[1]]))->assertOk()->original->getData();
            $row = collect($data['rows'])->firstWhere('__account_id', $expense);
            $this->assertEquals($case[2], $row['BEGINNING BALANCE']);
            $this->assertEquals($case[3], $row['DEBIT']);
            $this->assertEquals(0, $data['totals']['ENDING TRIAL BALANCE']);
        }
        $this->getJson(route('erp.reports.trial-balance.drilldown', ['period' => '2026-10', 'bank' => 'METROBANK', 'account_id' => $expense, 'column' => 'CURRENT TRANSACTIONS']))
            ->assertOk()->assertJson(['total' => 100])->assertJsonFragment(['journal_no' => 'APPROVED / UNPOSTED'])->assertJsonCount(1, 'entries');
        $this->assertNull(DB::table('purchase_documents')->where('id', $billId)->value('journal_entry_id'));
        $this->assertSame(0, DB::table('journal_entries')->count());
        $workbook = $this->get(route('erp.reports.workbook', ['report' => 'trial-balance', 'period' => '2026-10', 'bank' => 'METROBANK']))->assertOk()->original->getData();
        $this->assertEquals(100, collect($workbook['rows'])->firstWhere('__account_id', $expense)['DEBIT']);
        app(PostingService::class)->postPurchaseDocument($billId);
        $data = $this->get(route('erp.reports.trial-balance', ['period' => '2026-10', 'bank' => 'METROBANK']))->assertOk()->original->getData();
        $this->assertEquals(100, collect($data['rows'])->firstWhere('__account_id', $expense)['DEBIT']);
        $this->assertEquals(-100, collect($data['rows'])->firstWhere('__account_id', $ap)['JOURNAL BOOK']);
    }
}
