<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CwtReceivableAccountRepairTest extends TestCase
{
    public function test_only_receipt_cwt_lines_move_out_of_depreciation_account()
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--seed' => true]);
        $companyId = DB::table('companies')->value('id');
        $categoryId = DB::table('accounts')->value('account_category_id');
        $wrong = DB::table('accounts')->where('company_id', $companyId)->where('code', '1260')->value('id');
        if (!$wrong) {
            $wrong = DB::table('accounts')->insertGetId(['company_id' => $companyId,
                'account_category_id' => $categoryId, 'code' => '1260',
                'name' => 'Acc. Depn - TE', 'type' => 'Fixed Asset']);
        }
        DB::table('accounts')->where('id', $wrong)->update(['name' => 'Acc. Depn - TE', 'type' => 'Fixed Asset']);
        $correct = DB::table('accounts')->where('company_id', $companyId)->where('code', '1330')->value('id');
        if (!$correct) {
            $correct = DB::table('accounts')->insertGetId(['company_id' => $companyId,
                'account_category_id' => $categoryId, 'code' => '1330',
                'name' => 'Creditable Withholding Tax', 'type' => 'Other Asset']);
        }
        DB::table('accounts')->where('id', $correct)->update(['name' => 'Creditable Withholding Tax']);
        DB::table('accounting_control_accounts')->updateOrInsert(
            ['company_id' => $companyId, 'control_key' => 'cwt_receivable'], ['account_id' => $wrong]
        );
        $receipt = DB::table('receipts')->first();
        $journal = DB::table('journal_entries')->insertGetId(['company_id' => $companyId,
            'journal_no' => 'QA-CWT-REPAIR', 'journal_date' => '2026-11-05',
            'source_type' => 'receipt', 'source_id' => $receipt->id, 'status' => 'posted']);
        $cwtLine = DB::table('journal_entry_lines')->insertGetId(['journal_entry_id' => $journal,
            'account_id' => $wrong, 'description' => 'Creditable withholding tax - OR-QA',
            'debit' => 20, 'credit' => 0]);
        $reversalLine = DB::table('journal_entry_lines')->insertGetId(['journal_entry_id' => $journal,
            'account_id' => $wrong, 'description' => 'Reversal: Creditable withholding tax - OR-QA',
            'debit' => 0, 'credit' => 5]);
        $depreciationLine = DB::table('journal_entry_lines')->insertGetId(['journal_entry_id' => $journal,
            'account_id' => $wrong, 'description' => 'Depreciation of TE', 'debit' => 50, 'credit' => 0]);
        $otherJournal = DB::table('journal_entries')->insertGetId(['company_id' => $companyId,
            'journal_no' => 'QA-OTHER', 'journal_date' => '2026-11-05',
            'source_type' => 'manual', 'status' => 'posted']);
        $otherLine = DB::table('journal_entry_lines')->insertGetId(['journal_entry_id' => $otherJournal,
            'account_id' => $wrong, 'description' => 'Creditable withholding tax - manual note',
            'debit' => 3, 'credit' => 0]);

        require_once database_path('migrations/2026_12_03_000000_repair_cwt_receivable_account.php');
        (new \RepairCwtReceivableAccount())->up();

        $this->assertEquals($correct, DB::table('accounting_control_accounts')->where('company_id', $companyId)
            ->where('control_key', 'cwt_receivable')->value('account_id'));
        $this->assertEquals($correct, DB::table('journal_entry_lines')->where('id', $cwtLine)->value('account_id'));
        $this->assertEquals($correct, DB::table('journal_entry_lines')->where('id', $reversalLine)->value('account_id'));
        $this->assertEquals($wrong, DB::table('journal_entry_lines')->where('id', $depreciationLine)->value('account_id'));
        $this->assertEquals($wrong, DB::table('journal_entry_lines')->where('id', $otherLine)->value('account_id'));

        DB::table('journal_entry_lines')->where('id', $cwtLine)->update(['account_id' => $wrong]);
        (new \RepairCwtReceivableAccount())->up();
        $this->assertEquals($correct, DB::table('journal_entry_lines')->where('id', $cwtLine)->value('account_id'));
    }
}
