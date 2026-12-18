<?php

declare(strict_types=1);

namespace App\Services\Reports;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BooksOfAccounts
{
    public function bankName($name)
    {
        $name = strtolower((string) $name);
        if (strpos($name, 'bdo') !== false || strpos($name, 'banco de oro') !== false) {
            return 'BDO';
        }
        return strpos($name, 'metro') !== false ? 'METROBANK' : null;
    }

    public function annotate($lines, $companyId, $bank = null, $projectSettlements = true)
    {
        $lines = $this->expandPostedBillExpenses($lines, $companyId);
        $sources = [];
        foreach (['sales_documents', 'receipts', 'payments'] as $table) {
            $types = $table === 'sales_documents'
                ? ['sales_document', 'invoice', 'billing_invoice', 'soa', 'soa_a', 'statement_of_account', 'statement_of_account_a']
                : ($table === 'receipts' ? ['receipt', 'customer_receipt', 'collection'] : ['payment', 'supplier_payment', 'ap_payment']);
            $ids = $lines->filter(function ($line) use ($types) { return in_array(strtolower((string) $line->source_type), $types, true); })->pluck('source_id')->filter()->unique()->all();
            $sources[$table] = Schema::hasTable($table)
                ? DB::table($table)->where('company_id', $companyId)->whereIn('id', $ids)->get()->keyBy('id') : collect();
        }
        $banks = Schema::hasTable('bank_accounts')
            ? DB::table('bank_accounts')->where('company_id', $companyId)->get()->keyBy('id') : collect();
        $billIds = $lines->filter(function ($line) { return in_array(strtolower((string) $line->source_type), ['purchase_document', 'vendor_bill', 'bill'], true); })->pluck('source_id')->filter()->unique()->all();
        $paymentApplications = Schema::hasTable('payment_applications')
            ? DB::table('payment_applications')
                ->whereIn('payment_id', $sources['payments']->keys()->all())
                ->whereNotNull('purchase_document_id')
                ->where('amount_applied', '>', 0)
                ->get()->groupBy('payment_id') : collect();
        $billIds = array_values(array_unique(array_merge($billIds, $paymentApplications->flatten(1)->pluck('purchase_document_id')->all())));
        $paymentBillNumbers = $sources['payments']->pluck('bill_no')->filter()->unique()->all();
        $bills = Schema::hasTable('purchase_documents')
            ? DB::table('purchase_documents')->where('company_id', $companyId)->where(function ($query) use ($billIds, $paymentBillNumbers) {
                $query->whereIn('id', $billIds)->orWhereIn('document_no', $paymentBillNumbers);
            })->get()->keyBy('id') : collect();
        $billsByNumber = $bills->keyBy('document_no');
        $billVouchers = collect();
        $billBanks = collect();
        if ($bills->isNotEmpty() && Schema::hasTable('payments')) {
            $appliedPayments = Schema::hasTable('payment_applications')
                ? DB::table('payment_applications')->whereIn('purchase_document_id', $bills->keys()->all())
                    ->where('amount_applied', '>', 0)->get()->groupBy('payment_id') : collect();
            $linkedPaymentQuery = DB::table('payments')->where('company_id', $companyId)
                ->where(function ($query) use ($bills, $appliedPayments) {
                    $query->whereIn('bill_no', $bills->pluck('document_no')->all())
                        ->orWhereIn('id', $appliedPayments->keys()->all());
                })
                ->whereNotIn(DB::raw('LOWER(status)'), ['cancelled', 'canceled', 'voided', 'void', 'deleted'])
                ->where(function ($query) {
                    $query->whereIn(DB::raw('LOWER(status)'), ['released', 'posted', 'paid'])
                        ->orWhereIn(DB::raw('LOWER(approval_status)'), ['released', 'posted']);
                });
            if (Schema::hasTable('check_issuances')) {
                $linkedPaymentQuery->whereNotExists(function ($checks) {
                    $checks->select(DB::raw(1))->from('check_issuances')
                        ->whereColumn('check_issuances.payment_id', 'payments.id')
                        ->whereColumn('check_issuances.company_id', 'payments.company_id')
                        ->whereColumn('check_issuances.check_no', 'payments.check_no')
                        ->whereIn(DB::raw('LOWER(check_issuances.status)'), ['cancelled', 'canceled', 'voided', 'void']);
                });
            }
            $linkedPayments = $linkedPaymentQuery->get();
            foreach ($linkedPayments as $linkedPayment) {
                $voucher = trim((string) ($linkedPayment->voucher_no ?: $linkedPayment->payment_no));
                $matchedIds = $appliedPayments->get($linkedPayment->id, collect())->pluck('purchase_document_id')->all();
                if (!$matchedIds && $billsByNumber->has($linkedPayment->bill_no)) {
                    $matchedIds[] = $billsByNumber->get($linkedPayment->bill_no)->id;
                }
                foreach (array_unique($matchedIds) as $billId) {
                    if ($voucher !== '') {
                        $billVouchers->put($billId, $billVouchers->get($billId, collect())->push($voucher));
                    }
                    $paymentBank = $banks->get($linkedPayment->bank_account_id ?? null);
                    $bankName = $paymentBank ? $this->bankName($paymentBank->bank_name) : null;
                    if ($bankName) {
                        $billBanks->put($billId, $billBanks->get($billId, collect())->push($bankName));
                    }
                }
            }
        }
        $billDescriptions = collect();
        if (!$projectSettlements) {
            $lineTable = Schema::hasTable('vendor_bill_lines') ? 'vendor_bill_lines'
                : (Schema::hasTable('purchase_document_lines') ? 'purchase_document_lines' : null);
            $billLines = $lineTable ? DB::table($lineTable)->whereIn('purchase_document_id', $bills->keys()->all())
                ->orderBy('id')->get()->groupBy('purchase_document_id') : collect();
            $billDescriptions = $bills->map(function ($bill) use ($billLines) {
                $parts = collect([$bill->memo ?? '', $bill->description ?? '', $bill->remarks ?? '']);
                foreach ($billLines->get($bill->id, collect()) as $billLine) {
                    $parts->push($this->reportText($billLine, ['memo', 'description']));
                }
                return $parts->map(function ($text) { return trim((string) $text); })
                    ->filter(function ($text) { return $text !== ''; })->unique()->implode('; ');
            });
        }
        $receiptDocuments = !$projectSettlements && Schema::hasTable('receipt_applications') && Schema::hasTable('sales_documents')
            ? DB::table('receipt_applications')->join('sales_documents', 'sales_documents.id', '=', 'receipt_applications.sales_document_id')
                ->where('sales_documents.company_id', $companyId)->whereIn('receipt_applications.receipt_id', $sources['receipts']->keys()->all())
                ->get(['receipt_applications.receipt_id', 'sales_documents.*'])->groupBy('receipt_id') : collect();
        $vendors = Schema::hasTable('suppliers') ? DB::table('suppliers')->where('company_id', $companyId)->get()->keyBy('id') : collect();
        $customers = Schema::hasTable('customers') ? DB::table('customers')->where('company_id', $companyId)->get()->keyBy('id') : collect();
        foreach ($lines as $line) {
            $bill = in_array(strtolower((string) $line->source_type), ['purchase_document', 'vendor_bill', 'bill'], true) ? $bills->get($line->source_id) : null;
            $payment = in_array(strtolower((string) $line->source_type), ['payment', 'supplier_payment', 'ap_payment'], true)
                ? $sources['payments']->get($line->source_id) : null;
            $relatedBills = $payment
                ? $paymentApplications->get($payment->id, collect())->map(function ($application) use ($bills) {
                    return $bills->get($application->purchase_document_id);
                })->filter()->values() : collect();
            if ($payment && $relatedBills->isEmpty()) {
                $relatedBillByNumber = $billsByNumber->get($payment->bill_no ?? null);
                if ($relatedBillByNumber) { $relatedBills->push($relatedBillByNumber); }
            }
            $line->report_bill_no = $bill ? (string) $bill->document_no
                : $relatedBills->pluck('document_no')->filter()->unique()->implode(', ');
            if ($line->report_bill_no === '' && $payment) {
                $line->report_bill_no = trim((string) ($payment->bill_no ?? ''));
            }
            $line->report_cv_no = $payment
                ? trim((string) ($payment->voucher_no ?: $payment->payment_no))
                : ($bill ? $billVouchers->get($bill->id, collect())->unique()->implode(', ') : '');
            $line->report_ap_bank = ($bill ? collect([$bill]) : $relatedBills)
                ->map(function ($relatedBill) { return $this->bankName($relatedBill->ap_account ?? ''); })
                ->filter()->unique()->implode(', ');
            $paymentBank = $payment ? $banks->get($payment->bank_account_id ?? null) : null;
            $line->report_cv_bank = $paymentBank ? ($this->bankName($paymentBank->bank_name) ?: '')
                : ($bill ? $billBanks->get($bill->id, collect())->unique()->implode(', ') : '');
            $line->report_num = $payment
                ? trim((string) ($payment->check_no ?: ($payment->voucher_no ?: $payment->payment_no)))
                : ($bill ? (string) $bill->document_no : ($line->reference_no ?? $line->journal_no ?? ''));
            $sourceType = strtolower((string) $line->source_type);
            $line->report_type = $bill ? 'Bill' : ($payment
                ? (stripos((string) ($payment->payment_method ?? ''), 'che') !== false ? 'Bill Pmt -Cheque' : 'Bill Pmt')
                : (in_array($sourceType, ['receipt', 'customer_receipt', 'collection'], true) ? 'Payment'
                    : (in_array($sourceType, ['sales_document', 'invoice', 'billing_invoice'], true) ? 'Invoice'
                        : ($line->source_module ?: ($line->source_type ?: 'Journal')))));
            $vendor = $bill ? $vendors->get($bill->supplier_id) : null;
            $line->report_payee = $vendor ? $vendor->name : ($bill->supplier_name ?? $line->payee ?? '');
            $line->report_description = $line->report_bill_line_description ?? ($bill ? (trim((string) ($bill->memo ?? '')) ?: trim((string) ($bill->remarks ?? ''))) : '');
            if (!$projectSettlements) {
                $type = strtolower((string) $line->source_type);
                $source = $bill;
                $sourceTable = null;
                foreach (['sales_documents', 'receipts', 'payments'] as $table) {
                    $types = $table === 'sales_documents'
                        ? ['sales_document', 'invoice', 'billing_invoice', 'soa', 'soa_a', 'statement_of_account', 'statement_of_account_a']
                        : ($table === 'receipts' ? ['receipt', 'customer_receipt', 'collection'] : ['payment', 'supplier_payment', 'ap_payment']);
                    if (in_array($type, $types, true)) {
                        $source = $sources[$table]->get($line->source_id);
                        $sourceTable = $table;
                        break;
                    }
                }
                $relatedBill = $relatedBills->first();
                $party = $vendors->get($source->supplier_id ?? null)
                    ?: $vendors->get($relatedBill->supplier_id ?? null)
                    ?: $vendors->get($line->supplier_id ?? null)
                    ?: $customers->get($source->customer_id ?? null)
                    ?: $customers->get($line->customer_id ?? null);
                $line->report_payee = $this->reportText($source, ['payee_snapshot'])
                    ?: ($party ? $party->name : ($relatedBill->supplier_name ?? $line->payee ?? ''));
                $fields = $sourceTable === 'sales_documents' ? ['description', 'remarks', 'memo'] : ['voucher_description', 'description', 'memo', 'remarks'];
                $line->report_description = $this->reportText($source, $fields);
                if ($line->report_description === '' && $relatedBill) {
                    $line->report_description = $this->reportText($relatedBill, ['description', 'memo', 'remarks']);
                }
                $vendorBills = $bill ? collect([$bill]) : $relatedBills;
                $billDescription = $vendorBills->map(function ($vendorBill) use ($billDescriptions) {
                    return $billDescriptions->get($vendorBill->id, '');
                })->filter()->unique()->implode('; ');
                if ($billDescription !== '' && empty($line->report_bill_line_description)) {
                    $paymentDescription = $sourceTable === 'payments'
                        ? $this->reportText($source, $fields) : '';
                    $line->report_description = $paymentDescription !== '' && $paymentDescription !== $billDescription
                        ? $billDescription.'; '.$paymentDescription : $billDescription;
                }
                if ($line->report_description === '' && $sourceTable === 'receipts' && $source) {
                    $documents = $receiptDocuments->get($source->id, collect());
                    // Application lines describe their own invoice; cash lines describe the receipt as a whole.
                    if (strpos((string) ($line->description ?? ''), 'Applied to ') === 0) {
                        $number = substr($line->description, strlen('Applied to '));
                        $documents = $documents->where('document_no', $number);
                    }
                    $line->report_description = $documents->map(function ($document) {
                        return $this->reportText($document, ['description', 'remarks', 'memo']);
                    })->filter()->unique()->implode('; ');
                }
                if (!$source) {
                    $line->report_description = $line->description ?: ($line->memo ?? '');
                }
                if (!empty($line->report_bill_line_description)) {
                    $line->report_description = $line->report_bill_line_description;
                }
            }
            $line->book_column = $this->column($line, $sources['sales_documents']->get($line->source_id));
        }
        if ($projectSettlements) {
            $lines = $this->moveSameMonthSettlements($lines, $bills, $sources['payments']);
        }
        $result = collect();
        foreach ($lines->groupBy(function ($line) {
            // An import journal can contain unrelated balances for both banks.
            // Each balance's debit/credit pair shares its own description.
            return $line->journal_entry_id.(isset($line->report_payment_id) ? '|payment:'.$line->report_payment_id : '')
                .($line->source_type === 'opening_balance_import' ? '|'.($line->description ?? '') : '');
        }) as $journalLines) {
            $first = $journalLines->first();
            $sourceType = strtolower((string) $first->source_type);
            $table = in_array($sourceType, ['receipt', 'customer_receipt', 'collection'], true) ? 'receipts'
                : (in_array($sourceType, ['payment', 'supplier_payment', 'ap_payment'], true) ? 'payments' : null);
            $source = isset($first->report_payment_id) ? $sources['payments']->get($first->report_payment_id)
                : ($table ? $sources[$table]->get($first->source_id) : null);
            $receivingBank = $source ? $banks->get($source->bank_account_id ?? null) : null;
            // The receiving/payment bank takes priority over the receivable's bank.
            $paidBillBanks = in_array($sourceType, ['purchase_document', 'vendor_bill', 'bill'], true)
                ? $billBanks->get($first->source_id, collect())->unique() : collect();
            $accountBanks = $journalLines->map(function ($line) { return $this->bankName($line->account_name); })->filter()->unique();
            $journalBanks = $receivingBank ? collect([$this->bankName($receivingBank->bank_name)])
                : ($accountBanks->isNotEmpty() ? $accountBanks : $paidBillBanks);
            if ($bank && !$journalBanks->contains($bank)) {
                continue;
            }
            foreach ($journalLines as $line) {
                $result->push($line);
            }
        }
        return $result;
    }

    private function reportText($source, array $fields)
    {
        foreach ($fields as $field) {
            $text = trim((string) ($source->$field ?? ''));
            if ($text !== '') {
                return $text;
            }
        }
        return '';
    }

    private function expandPostedBillExpenses($lines, $companyId)
    {
        $tables = collect(['vendor_bill_lines', 'purchase_document_lines'])->filter(function ($table) {
            return Schema::hasTable($table) && Schema::hasColumn($table, 'account_id');
        });
        if ($tables->isEmpty()) { return $lines; }
        $candidates = $lines->filter(function ($line) {
            return in_array(strtolower((string) $line->source_type), ['purchase_document', 'vendor_bill', 'bill'], true)
                && strpos((string) ($line->description ?? ''), 'Shipment/vendor cost - ') === 0
                && (float) ($line->debit_total ?? $line->debit ?? 0) > 0;
        });
        if ($candidates->isEmpty()) { return $lines; }
        $missingIds = $candidates->pluck('source_id')->unique()->all();
        $billLines = collect();
        foreach ($tables as $table) {
            if (!$missingIds) { break; }
            $found = DB::table($table)->whereIn('purchase_document_id', $missingIds)
                ->where('amount', '>', 0)->orderBy('id')->get()->groupBy('purchase_document_id');
            foreach ($found as $billId => $details) { $billLines->put($billId, $details); }
            $missingIds = array_values(array_diff($missingIds, $found->keys()->all()));
        }
        $accounts = DB::table('accounts')->where('company_id', $companyId)
            ->whereIn('id', $billLines->flatten(1)->pluck('account_id')->filter()->unique()->all())
            ->get(['id', 'code', 'name'])->keyBy('id');
        $candidateCounts = $candidates->groupBy('journal_entry_id')->map->count();
        $candidateHashes = array_fill_keys($candidates->map(function ($line) { return spl_object_hash($line); })->all(), true);
        $expanded = collect();
        foreach ($lines as $line) {
            $details = $billLines->get($line->source_id ?? null, collect());
            $isCandidate = isset($candidateHashes[spl_object_hash($line)]);
            if (!$isCandidate || ($candidateCounts->get($line->journal_entry_id) !== 1) || $details->isEmpty()) {
                $expanded->push($line);
                continue;
            }
            $total = (float) $details->sum('amount');
            $remaining = (float) ($line->debit_total ?? $line->debit);
            foreach ($details->values() as $index => $detail) {
                $amount = $index === $details->count() - 1
                    ? $remaining : round((float) ($line->debit_total ?? $line->debit) * (float) $detail->amount / $total, 4);
                $remaining -= $amount;
                if ($amount <= 0) { continue; }
                $part = clone $line;
                $account = $accounts->get($detail->account_id);
                if ($account) {
                    $part->account_id = $account->id;
                    $part->account_code = $account->code;
                    $part->account_name = $account->name;
                }
                if (property_exists($part, 'debit')) { $part->debit = $amount; }
                if (property_exists($part, 'debit_total')) { $part->debit_total = $amount; }
                $part->report_bill_line_description = trim((string) ($detail->memo ?: ($detail->description ?? '')));
                $expanded->push($part);
            }
        }
        return $expanded;
    }

    private function isPayable($line)
    {
        $name = strtolower((string) $line->account_name);
        return strpos($name, 'accounts payable') !== false || strpos($name, 'a/p') !== false;
    }

    private function amounts($line)
    {
        return [(float) ($line->debit_total ?? $line->debit ?? 0), (float) ($line->credit_total ?? $line->credit ?? 0)];
    }

    private function setAmounts($line, $debit, $credit)
    {
        $line->debit = $line->debit_total = round($debit, 4);
        $line->credit = $line->credit_total = round($credit, 4);
    }

    private function moveSameMonthSettlements($lines, $bills, $payments)
    {
        $result = collect();
        $billGroups = $lines->filter(function ($line) { return in_array(strtolower((string) $line->source_type), ['purchase_document', 'vendor_bill', 'bill'], true); })->groupBy('source_id');
        $paymentGroups = $lines->filter(function ($line) { return in_array(strtolower((string) $line->source_type), ['payment', 'supplier_payment', 'ap_payment'], true); })->groupBy('source_id');
        $movedBillIds = [];
        foreach ($billGroups as $billId => $billLines) {
            $bill = $bills->get($billId);
            if (!$bill || empty($bill->document_date)) { continue; }
            $payable = $billLines->sum(function ($line) { return $this->isPayable($line) ? max(0, $this->amounts($line)[1] - $this->amounts($line)[0]) : 0; });
            if ($payable < .00005) { continue; }
            $remaining = $payable;
            $allocations = [];
            foreach ($paymentGroups as $paymentId => $paymentLines) {
                $payment = $payments->get($paymentId);
                if (!$payment || ($payment->bill_no ?? null) !== $bill->document_no
                    || substr((string) $payment->payment_date, 0, 7) !== substr((string) $bill->document_date, 0, 7)) { continue; }
                $debit = $paymentLines->sum(function ($line) { return $this->isPayable($line) ? max(0, $this->amounts($line)[0] - $this->amounts($line)[1]) : 0; });
                $allocated = min($remaining, $debit);
                if ($allocated < .00005) { continue; }
                $allocations[$paymentId] = $allocated;
                $remaining -= $allocated;
                // Net only the matched A/P settlement, keeping FX/other residuals.
                $toRemove = $allocated;
                foreach ($paymentLines as $line) {
                    if (!$this->isPayable($line)) { continue; }
                    list($dr, $cr) = $this->amounts($line);
                    $remove = min($toRemove, max(0, $dr - $cr));
                    $this->setAmounts($line, $dr - $remove, $cr);
                    $toRemove -= $remove;
                }
            }
            if (!$allocations) { continue; }
            $movedBillIds[] = $billId;
            foreach ($billLines as $line) {
                list($dr, $cr) = $this->amounts($line);
                $remainingDr = $dr;
                $remainingCr = $cr;
                foreach ($allocations as $paymentId => $allocated) {
                    $partDr = round($dr * $allocated / $payable, 4);
                    $partCr = round($cr * $allocated / $payable, 4);
                    $remainingDr -= $partDr;
                    $remainingCr -= $partCr;
                    if ($this->isPayable($line)) { continue; }
                    $part = clone $line;
                    $this->setAmounts($part, $partDr, $partCr);
                    $part->book_column = 'CASH DISBURSEMENT BOOK';
                    $part->report_payment_id = $paymentId;
                    $part->report_projection = 'Same-month bill settlement';
                    $part->report_origin = spl_object_hash($line);
                    $result->push($part);
                }
                $unpaid = clone $line;
                $unpaid->report_origin = spl_object_hash($line);
                $this->setAmounts($unpaid, $remainingDr, $remainingCr);
                $result->push($unpaid);
            }
            foreach ($allocations as $paymentId => $allocated) {
                $parts = $result->filter(function ($part) use ($paymentId) { return ($part->report_payment_id ?? null) == $paymentId; });
                $net = $parts->sum(function ($part) { list($dr, $cr) = $this->amounts($part); return $dr - $cr; });
                $delta = round($allocated - $net, 4);
                if (abs($delta) < .00005) { continue; }
                $part = $parts->first(function ($part) { return $this->amounts($part)[0] > 0; });
                $unpaid = $part ? $result->first(function ($candidate) use ($part) {
                    return !isset($candidate->report_payment_id) && ($candidate->report_origin ?? null) === $part->report_origin;
                }) : null;
                if ($part && $unpaid) {
                    list($dr, $cr) = $this->amounts($part);
                    $this->setAmounts($part, $dr + $delta, $cr);
                    list($dr, $cr) = $this->amounts($unpaid);
                    $this->setAmounts($unpaid, $dr - $delta, $cr);
                }
            }
        }
        foreach ($lines as $line) {
            if (in_array(strtolower((string) $line->source_type), ['purchase_document', 'vendor_bill', 'bill'], true)
                && in_array($line->source_id, $movedBillIds)) { continue; }
            $result->push($line);
        }
        return $result->filter(function ($line) {
            list($dr, $cr) = $this->amounts($line);
            return abs($dr) + abs($cr) >= .00005;
        })->values();
    }

    public function column($line, $document = null)
    {
        $type = strtolower((string) $line->source_type);
        if (in_array($type, ['receipt', 'customer_receipt', 'collection'], true)) {
            return 'CASH RECEIPTS BOOK';
        }
        if (in_array($type, ['payment', 'supplier_payment', 'ap_payment'], true)) {
            return 'CASH DISBURSEMENT BOOK';
        }
        if (in_array($type, ['purchase_document', 'vendor_bill', 'bill', 'opening_balance_import', 'opening_balance_row'], true)) {
            return 'JOURNAL BOOK';
        }
        if (in_array($type, ['sales_document', 'invoice', 'billing_invoice', 'soa', 'soa_a', 'statement_of_account', 'statement_of_account_a'], true)) {
            $documentType = strtolower((string) ($document->document_type ?? $type));
            $template = strtoupper((string) ($document->template_code ?? ''));
            if (in_array($documentType, ['soa', 'soa_a', 'soa_b', 'statement_of_account', 'statement_of_account_a'], true)
                || in_array($template, ['SOA_A', 'SOA_B'], true)) {
                return 'SOA';
            }
            // A billing invoice can carry both service and reimbursable components.
            $name = strtolower((string) $line->account_name);
            if (strpos($name, 'reimburs') !== false || strpos($name, 'soa a') !== false
                || strpos(strtolower((string) ($line->description ?? '')), 'reimbursable') !== false) {
                return 'SOA';
            }
            return 'SALES BOOK';
        }
        $module = strtolower((string) $line->source_module);
        if (strpos($module, 'receipt') !== false || strpos($module, 'collection') !== false || $module === 'or') {
            return 'CASH RECEIPTS BOOK';
        }
        if (strpos($module, 'disbursement') !== false || strpos($module, 'payment') !== false) {
            return 'CASH DISBURSEMENT BOOK';
        }
        if (strpos($module, 'soa') !== false || strpos($module, 'statement') !== false) {
            return 'SOA';
        }
        if (strpos($module, 'sale') !== false || strpos($module, 'invoice') !== false || strpos($module, 'billing') !== false) {
            return 'SALES BOOK';
        }
        return 'JOURNAL BOOK';
    }
}
