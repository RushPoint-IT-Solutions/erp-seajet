<?php

declare(strict_types=1);

namespace App\Services\Reports;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ApprovedBillPreview
{
    public function lines($companyId, $startDate, $endDate)
    {
        $result = collect();
        $query = DB::table('purchase_documents')->where('company_id', $companyId)
            ->whereNotIn(DB::raw('LOWER(status)'), ['void', 'voided', 'cancelled', 'canceled', 'deleted', 'reversed'])
            ->where(function ($approved) {
                $approved->where(DB::raw('LOWER(status)'), 'approved')
                    ->orWhere(DB::raw('LOWER(approval_status)'), 'approved');
            })
            ->where(function ($unposted) {
                $unposted->whereNull('posting_status')->orWhereNotIn(DB::raw('LOWER(posting_status)'), ['posted', 'reversed']);
            })
            ->whereNull('journal_entry_id')
            ->whereNotExists(function ($journal) {
                $journal->select(DB::raw(1))->from('journal_entries')
                    ->whereColumn('journal_entries.company_id', 'purchase_documents.company_id')
                    ->whereColumn('journal_entries.source_id', 'purchase_documents.id')
                    ->whereIn(DB::raw('LOWER(journal_entries.source_type)'), ['purchase_document', 'vendor_bill', 'bill']);
            });
        if ($startDate) { $query->where('document_date', '>=', $startDate); }
        if ($endDate) { $query->where('document_date', '<=', $endDate); }
        $accounts = DB::table('accounts')->where('company_id', $companyId)->get()->keyBy('id');
        $controls = DB::table('accounting_control_accounts')->where('company_id', $companyId)->pluck('account_id', 'control_key');
        foreach (['input_vat' => 'Input VAT', 'withholding_tax_payable' => 'Withholding Tax Payable', 'cost_of_services' => 'Cost of Services'] as $key => $name) {
            if (!$controls->get($key)) {
                $account = $this->account($accounts, $name);
                if ($account) { $controls->put($key, $account->id); }
            }
        }
        foreach ($query->get() as $bill) {
            // Imported opening bills already have their accounting effect in the import journal.
            if (!empty($bill->opening_balance_control_account_id)) { continue; }
            $details = collect();
            foreach (['vendor_bill_lines', 'purchase_document_lines'] as $table) {
                if (!Schema::hasTable($table)) { continue; }
                $details = DB::table($table)->where('purchase_document_id', $bill->id)->where('amount', '>', 0)->orderBy('id')->get();
                if ($details->isNotEmpty()) { break; }
            }
            $payable = $this->account($accounts, $bill->ap_account ?? '');
            if (!$payable) {
                $payable = $accounts->filter(function ($account) use ($bill) {
                    return $account->type === 'Accounts Payable'
                        && (strtoupper($bill->currency ?: 'PHP') === 'USD') === (stripos($account->name, 'USD') !== false);
                })->sortBy(function ($account) { return (stripos($account->name, 'BDO') !== false ? '0' : '1').sprintf('%010d', $account->id); })->first();
            }
            $payable = $payable ?: $accounts->get($controls->get('accounts_payable'));
            $fallback = $accounts->get($details->pluck('account_id')->filter()->first())
                ?: $accounts->get($controls->get('cost_of_services'));
            $expense = max(0, (float) ($bill->gross_amount ?: $bill->subtotal) - (float) $bill->tax_total);
            $total = (float) $details->sum('amount');
            $parts = [];
            $remaining = round($expense, 4);
            foreach ($details->values() as $index => $detail) {
                $account = $accounts->get($detail->account_id) ?: $this->account($accounts, $detail->account_name ?? '') ?: $fallback;
                $amount = $index === $details->count() - 1 ? $remaining : round($expense * (float) $detail->amount / $total, 4);
                $remaining -= $amount;
                $parts[] = [$account, $amount, 0, $detail->memo ?: ($detail->description ?? 'Approved expense')];
            }
            if (!$parts) { $parts[] = [$fallback, $expense, 0, 'Approved expense']; }
            $parts[] = [$accounts->get($controls->get('input_vat')), (float) $bill->tax_total, 0, 'Input VAT'];
            $parts[] = [$accounts->get($controls->get('withholding_tax_payable')), 0, (float) $bill->withholding_tax_amount, 'Withholding tax'];
            $parts[] = [$payable, 0, (float) $bill->grand_total, 'Accounts payable'];
            // Do not display an incomplete debit/credit projection when an account is missing.
            $valid = true;
            foreach ($parts as $part) {
                if (!$part[0] && ($part[1] > 0 || $part[2] > 0)) { $valid = false; }
            }
            if (!$valid) { continue; }
            $rate = strtoupper($bill->currency ?: 'PHP') === 'PHP' ? 1 : max(0.000001, (float) $bill->exchange_rate);
            foreach ($parts as $part) {
                list($account, $debit, $credit, $description) = $part;
                if ($debit <= 0 && $credit <= 0) { continue; }
                $result->push((object) [
                    'account_id' => $account->id, 'account_code' => $account->code, 'account_name' => $account->name,
                    'journal_entry_id' => 'approved-'.$bill->id, 'journal_date' => $bill->document_date,
                    'journal_no' => 'APPROVED / UNPOSTED', 'reference_no' => $bill->document_no,
                    'source_module' => 'AP', 'source_type' => 'purchase_document', 'source_id' => $bill->id,
                    'description' => $description, 'memo' => $bill->memo ?? '',
                    'created_by' => null, 'encoder_name' => null,
                    'debit' => round($debit * $rate, 4), 'credit' => round($credit * $rate, 4),
                    'debit_total' => round($debit * $rate, 4), 'credit_total' => round($credit * $rate, 4),
                    'approved_preview' => true,
                ]);
            }
        }
        return $result;
    }

    private function account($accounts, $label)
    {
        $label = trim((string) $label);
        if ($label === '') { return null; }
        return $accounts->first(function ($account) use ($label) {
            return $account->name === $label || $account->code === $label
                || $account->code.' - '.$account->name === $label;
        });
    }
}
