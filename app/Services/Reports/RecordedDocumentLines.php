<?php

namespace App\Services\Reports;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RecordedDocumentLines
{
    public function forMonth($companyId, $period, $bank = null)
    {
        if (!preg_match('/^\d{4}-\d{2}$/', (string) $period)) {
            return collect();
        }
        $start = $period.'-01';
        $end = date('Y-m-t', strtotime($start));
        $accounts = DB::table('accounts')->where('company_id', $companyId)->get();
        $byId = $accounts->keyBy('id');
        $byLabel = [];
        foreach ($accounts as $account) {
            foreach ([$account->code, $account->name, trim($account->code.' - '.$account->name)] as $label) {
                $byLabel[strtolower(trim((string) $label))] = $account;
            }
        }
        $controls = Schema::hasTable('accounting_control_accounts')
            ? DB::table('accounting_control_accounts')->where('company_id', $companyId)
                ->pluck('account_id', 'control_key') : collect();
        $inputVat = $accounts->first(function ($account) {
            return preg_match('/(?:vat.*input|input.*vat)/i', $account->name)
                && stripos($account->type, 'asset') !== false;
        }) ?: $byId->get($controls->get('input_vat'));
        $lines = collect();

        if (Schema::hasTable('purchase_documents')) {
            $bills = DB::table('purchase_documents')->where('company_id', $companyId)
                ->whereBetween('document_date', [$start, $end])
                ->whereNotIn(DB::raw('LOWER(status)'), ['draft', 'cancelled', 'canceled', 'voided', 'void', 'deleted'])
                ->whereNotExists(function ($query) {
                    $query->select(DB::raw(1))->from('journal_entries')
                        ->whereColumn('journal_entries.company_id', 'purchase_documents.company_id')
                        ->whereColumn('journal_entries.source_id', 'purchase_documents.id')
                        ->where('journal_entries.source_type', 'purchase_document')
                        ->where('journal_entries.status', 'posted')
                        ->whereNull('journal_entries.reversed_entry_id');
                })->orderBy('id')->get();
            $billLines = Schema::hasTable('vendor_bill_lines')
                ? DB::table('vendor_bill_lines')->whereIn('purchase_document_id', $bills->pluck('id')->all())
                    ->orderBy('id')->get()->groupBy('purchase_document_id') : collect();
            foreach ($bills as $bill) {
                $rate = $this->rate($bill);
                $details = $billLines->get($bill->id, collect())->filter(function ($line) {
                    return (float) $line->amount > 0;
                })->values();
                $expense = max(0, (float) $bill->subtotal);
                if ($expense <= 0) {
                    $expense = max(0, (float) $bill->gross_amount - (float) $bill->tax_total);
                }
                $remaining = $expense;
                $totalDetails = (float) $details->sum('amount');
                foreach ($details as $index => $detail) {
                    $amount = $index === $details->count() - 1 ? $remaining
                        : round($expense * (float) $detail->amount / $totalDetails, 4);
                    $remaining -= $amount;
                    $account = $byId->get($detail->account_id)
                        ?: ($byLabel[strtolower(trim((string) $detail->account_name))] ?? null);
                    $this->add($lines, $bill, 'purchase_document', 'AP', -$bill->id,
                        $account, $detail->account_name ?: 'Expense', $amount * $rate, 0,
                        trim((string) ($detail->memo ?: $bill->memo ?: $bill->remarks)), $detail->class_code ?? null);
                }
                if ($details->isEmpty()) {
                    $this->add($lines, $bill, 'purchase_document', 'AP', -$bill->id,
                        $byId->get($controls->get('cost_of_services')), 'Cost of Services', $expense * $rate, 0,
                        $bill->memo ?: $bill->remarks);
                }
                $tax = max(0, (float) $bill->tax_total);
                if ($tax > 0) {
                    $this->add($lines, $bill, 'purchase_document', 'AP', -$bill->id,
                        $inputVat, 'Input VAT', $tax * $rate, 0, $bill->memo ?: $bill->remarks);
                }
                $withholding = max(0, (float) $bill->withholding_tax_amount);
                if ($withholding > 0) {
                    $this->add($lines, $bill, 'purchase_document', 'AP', -$bill->id,
                        $byId->get($controls->get('withholding_tax_payable')), 'Withholding Tax Payable',
                        0, $withholding * $rate, $bill->memo ?: $bill->remarks);
                }
                $payable = $byLabel[strtolower(trim((string) $bill->ap_account))]
                    ?? $byId->get($controls->get('accounts_payable'));
                $this->add($lines, $bill, 'purchase_document', 'AP', -$bill->id,
                    $payable, $bill->ap_account ?: 'Accounts Payable', 0,
                    max(0, (float) $bill->grand_total) * $rate, $bill->memo ?: $bill->remarks);
            }
        }

        if (Schema::hasTable('sales_documents')) {
            $invoices = DB::table('sales_documents')->where('company_id', $companyId)
                ->whereBetween('document_date', [$start, $end])
                ->whereIn(DB::raw('LOWER(status)'), ['posted', 'paid', 'partial', 'partially_paid', 'issued'])
                ->whereNotExists(function ($query) {
                    $query->select(DB::raw(1))->from('journal_entries')
                        ->whereColumn('journal_entries.company_id', 'sales_documents.company_id')
                        ->whereColumn('journal_entries.source_id', 'sales_documents.id')
                        ->where('journal_entries.source_type', 'sales_document')
                        ->where('journal_entries.status', 'posted')
                        ->whereNull('journal_entries.reversed_entry_id');
                })->orderBy('id')->get();
            foreach ($invoices as $invoice) {
                $rate = $this->rate($invoice);
                $total = max(0, (float) $invoice->grand_total);
                $reimbursable = max(0, (float) $invoice->freight_total);
                $billing = max(0, $total - $reimbursable);
                $tax = max(0, (float) $invoice->tax_total);
                $description = $invoice->remarks ?: $invoice->memo;
                $arCode = strtoupper((string) $invoice->ar_account_code);
                $currency = strtoupper((string) ($invoice->currency ?: 'PHP'));
                $ar = $accounts->first(function ($account) use ($arCode, $currency) {
                    $name = strtolower($account->name);
                    if ($arCode === 'AR_REIMBURSABLE') { return strpos($name, 'reimbursable') !== false && strpos($name, strtolower($currency)) !== false; }
                    $bank = $arCode === 'AR_TRADE_SOAA' ? 'metro' : 'bdo';
                    return strpos($name, 'a/r') !== false && strpos($name, $bank) !== false
                        && strpos($name, strtolower($currency)) !== false;
                }) ?: $byId->get($controls->get('ar_trade_billing'));
                if ($billing > 0) {
                    $this->add($lines, $invoice, 'sales_document', 'AR', -1000000 - $invoice->id,
                        $ar, 'Accounts Receivable', $billing * $rate, 0, $description, $invoice->class_code);
                }
                if ($reimbursable > 0) {
                    $reimbursableAr = $accounts->first(function ($account) use ($currency) {
                        return stripos($account->name, 'reimbursable') !== false
                            && stripos($account->name, $currency) !== false;
                    }) ?: $byId->get($controls->get('ar_reimbursable'));
                    $this->add($lines, $invoice, 'sales_document', 'AR', -1000000 - $invoice->id,
                        $reimbursableAr, 'A/R Reimbursable', $reimbursable * $rate, 0, $description, $invoice->class_code);
                    $this->add($lines, $invoice, 'sales_document', 'AR', -1000000 - $invoice->id,
                        $byLabel['reimbursable charges'] ?? $byId->get($controls->get('reimbursable_recovery')),
                        'Reimbursable charges', 0, $reimbursable * $rate, $description, $invoice->class_code);
                }
                $revenue = max(0, $billing - $tax);
                if ($revenue > 0) {
                    $name = $tax > 0 ? 'Service Income- Vatable' : 'Service Income-Zero rated';
                    $this->add($lines, $invoice, 'sales_document', 'AR', -1000000 - $invoice->id,
                        $byLabel[strtolower($name)] ?? $byId->get($controls->get('service_revenue')),
                        $name, 0, $revenue * $rate, $description, $invoice->class_code);
                }
                if ($tax > 0) {
                    $this->add($lines, $invoice, 'sales_document', 'AR', -1000000 - $invoice->id,
                        $byId->get($controls->get('output_vat')), 'Output VAT', 0, $tax * $rate,
                        $description, $invoice->class_code);
                }
            }
        }

        return app(BooksOfAccounts::class)->annotate($lines, $companyId, $bank, false);
    }

    private function rate($document)
    {
        if (strtoupper((string) ($document->currency ?: 'PHP')) !== 'USD') { return 1; }
        $rate = (float) ($document->usd_to_php_rate ?? 0);
        return $rate > 0 ? $rate : max(1, (float) ($document->exchange_rate ?? 1));
    }

    private function add($lines, $document, $sourceType, $module, $journalId, $account, $fallbackName,
        $debit, $credit, $description, $classCode = null)
    {
        $label = trim((string) $fallbackName);
        $parts = explode(' - ', $label, 2);
        $lines->push((object) [
            'journal_entry_id' => $journalId,
            'journal_date' => $document->document_date,
            'journal_no' => $document->document_no,
            'reference_no' => $document->document_no,
            'payee' => '',
            'memo' => $document->memo ?? $document->remarks ?? '',
            'source_type' => $sourceType,
            'source_id' => $document->id,
            'source_module' => $module,
            'customer_id' => $sourceType === 'sales_document' ? $document->customer_id : null,
            'supplier_id' => $sourceType === 'purchase_document' ? $document->supplier_id : null,
            'account_id' => $account->id ?? null,
            'account_code' => $account->code ?? (count($parts) === 2 ? $parts[0] : ''),
            'account_name' => $account->name ?? (count($parts) === 2 ? $parts[1] : $label),
            'description' => (string) $description,
            'report_bill_line_description' => (string) $description,
            'class_code' => $classCode,
            'debit' => round($debit, 4),
            'credit' => round($credit, 4),
        ]);
    }
}
