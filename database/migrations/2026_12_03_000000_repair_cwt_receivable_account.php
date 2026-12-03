<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RepairCwtReceivableAccount extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('accounts') || !Schema::hasTable('accounting_control_accounts')
            || !Schema::hasTable('journal_entries') || !Schema::hasTable('journal_entry_lines')) {
            return;
        }

        $wrongAccounts = DB::table('accounts')->where('code', '1260')
            ->where('name', 'Acc. Depn - TE')->get();
        foreach ($wrongAccounts as $wrong) {
            $correct = DB::table('accounts')->where('company_id', $wrong->company_id)
                ->where('code', '1330')->where('name', 'Creditable Withholding Tax')->first();
            if (!$correct) { continue; }

            DB::table('journal_entry_lines')->where('account_id', $wrong->id)
                ->where('description', 'like', '%Creditable withholding tax%')
                ->whereExists(function ($query) use ($wrong) {
                    $query->select(DB::raw(1))->from('journal_entries')
                        ->whereColumn('journal_entries.id', 'journal_entry_lines.journal_entry_id')
                        ->where('journal_entries.company_id', $wrong->company_id)
                        ->where('journal_entries.source_type', 'receipt');
                })->update(['account_id' => $correct->id]);
            DB::table('accounting_control_accounts')->where('company_id', $wrong->company_id)
                ->where('control_key', 'cwt_receivable')->where('account_id', $wrong->id)
                ->update(['account_id' => $correct->id, 'updated_at' => now()]);
        }
    }

    public function down()
    {
        // Corrected journal classifications must not be reverted.
    }
}
