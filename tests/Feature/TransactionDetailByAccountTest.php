<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TransactionDetailByAccountTest extends TestCase
{
    public function test_paid_bill_uses_payment_bank_even_when_payable_account_names_another_bank()
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--seed' => true]);
        $this->actingAsAdmin();
        DB::table('journal_entry_lines')->delete();
        DB::table('journal_entries')->delete();
        $bill = DB::table('purchase_documents')->first();
        DB::table('purchase_documents')->where('id', $bill->id)->update([
            'document_date' => '2026-11-03', 'status' => 'paid', 'posting_status' => 'unposted',
            'ap_account' => 'A/P-Trade (BDO - PHP)', 'subtotal' => 100, 'gross_amount' => 100,
            'tax_total' => 0, 'withholding_tax_amount' => 0, 'grand_total' => 100,
        ]);
        $expense = DB::table('accounts')->insertGetId(['company_id' => $bill->company_id,
            'account_category_id' => DB::table('accounts')->value('account_category_id'),
            'code' => 'QA-MEAL', 'name' => 'Meal Expense', 'type' => 'Expense']);
        DB::table('vendor_bill_lines')->where('purchase_document_id', $bill->id)->delete();
        DB::table('vendor_bill_lines')->insert(['purchase_document_id' => $bill->id,
            'account_id' => $expense, 'amount' => 100]);
        $bank = (array) DB::table('bank_accounts')->first();
        unset($bank['id']);
        $metroBank = DB::table('bank_accounts')->insertGetId(array_merge($bank,
            ['bank_name' => 'Metrobank', 'account_no' => 'QA-METRO', 'currency' => 'PHP']));
        $payment = DB::table('payments')->first();
        DB::table('payments')->where('id', $payment->id)->update([
            'bill_no' => $bill->document_no, 'voucher_no' => 'CV-MB-08366',
            'payment_date' => '2026-11-03', 'bank_account_id' => $metroBank,
            'amount' => 100, 'status' => 'released', 'approval_status' => 'Released',
        ]);
        DB::table('payment_applications')->insert(['payment_id' => $payment->id,
            'purchase_document_id' => $bill->id, 'amount_applied' => 100]);
        $ap = DB::table('accounts')->insertGetId(['company_id' => $bill->company_id,
            'account_category_id' => DB::table('accounts')->value('account_category_id'),
            'code' => 'QA-BDO-AP', 'name' => 'A/P-Trade (BDO - PHP)', 'type' => 'Accounts Payable']);
        $cash = DB::table('accounts')->insertGetId(['company_id' => $bill->company_id,
            'account_category_id' => DB::table('accounts')->value('account_category_id'),
            'code' => 'QA-METRO-CASH', 'name' => 'Cash in Bank-Metro(PHP)', 'type' => 'Bank']);
        $paymentJournal = DB::table('journal_entries')->insertGetId(['company_id' => $bill->company_id,
            'journal_no' => 'QA-CV-METRO', 'journal_date' => '2026-11-03', 'source_module' => 'AP',
            'source_type' => 'payment', 'source_id' => $payment->id, 'status' => 'posted']);
        DB::table('journal_entry_lines')->insert([
            ['journal_entry_id' => $paymentJournal, 'account_id' => $ap, 'debit' => 100, 'credit' => 0],
            ['journal_entry_id' => $paymentJournal, 'account_id' => $cash, 'debit' => 0, 'credit' => 100],
        ]);

        $url = route('erp.reports.workbook', ['report' => 'transaction-detail-by-account', 'period' => '2026-11']);
        $bdo = collect($this->get($url.'&bank=BDO')->assertOk()->original->getData()['rows']);
        $metro = collect($this->get($url.'&bank=METROBANK')->assertOk()->original->getData()['rows']);
        $this->assertFalse($bdo->contains(function ($row) use ($bill) { return ($row['BILL #'] ?? '') === $bill->document_no; }));
        $this->assertTrue($metro->contains(function ($row) use ($bill) { return ($row['BILL #'] ?? '') === $bill->document_no; }));
        $billRow = $metro->first(function ($row) use ($bill) { return ($row['TYPE'] ?? '') === 'Bill' && ($row['BILL #'] ?? '') === $bill->document_no; });
        $cvRow = $metro->first(function ($row) use ($payment) { return ($row['CV#'] ?? '') === 'CV-MB-08366' && ($row['TYPE'] ?? '') !== 'Bill'; });
        $this->assertSame('BDO', $billRow['AP BANK']);
        $this->assertSame('METROBANK', $billRow['CV BANK']);
        $this->assertSame('BDO', $cvRow['AP BANK']);
        $this->assertSame('METROBANK', $cvRow['CV BANK']);
        $this->assertEquals($metro->last()['DEBIT'], $metro->last()['CREDIT']);
        $this->assertEquals(0, $metro->last()['AMOUNT']);
        $this->assertSame('', $metro->last()['WARNING']);
        $export = $this->get(route('erp.reports.workbook-excel', ['report' => 'transaction-detail-by-account',
            'period' => '2026-11', 'bank' => 'METROBANK']))->assertOk();
        $path = $export->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        try {
            $zip->open($path);
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $this->assertContains('AP BANK', $xml);
            $this->assertContains('CV BANK', $xml);
            $this->assertContains('<c r="O1" s="8" t="inlineStr"><is><t xml:space="preserve">DEBIT</t>', $xml);
            $this->assertContains('<c r="P1" s="8" t="inlineStr"><is><t xml:space="preserve">CREDIT</t>', $xml);
        } finally {
            $zip->close();
            @unlink($path);
        }
    }

    public function test_voided_invoice_number_inside_receipt_number_does_not_remove_debit_lines()
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--seed' => true]);
        $this->actingAsAdmin();
        DB::table('journal_entry_lines')->delete();
        DB::table('journal_entries')->delete();
        $invoice = DB::table('sales_documents')->first();
        DB::table('sales_documents')->where('id', $invoice->id)->update(['document_no' => '0046', 'status' => 'voided']);
        $receipt = DB::table('receipts')->first();
        DB::table('receipts')->where('id', $receipt->id)->update([
            'receipt_no' => 'OR-MNL-0046281', 'receipt_date' => '2026-11-05', 'status' => 'posted',
            'bank_account_id' => DB::table('bank_accounts')->value('id'),
        ]);
        $category = DB::table('accounts')->value('account_category_id');
        $cash = DB::table('accounts')->insertGetId(['company_id' => $receipt->company_id,
            'account_category_id' => $category, 'code' => 'QA-BDO-CASH', 'name' => 'Cash in Bank BDO', 'type' => 'Bank']);
        $ar = DB::table('accounts')->insertGetId(['company_id' => $receipt->company_id,
            'account_category_id' => $category, 'code' => 'QA-BDO-AR', 'name' => 'A/R Trade BDO', 'type' => 'Accounts Receivable']);
        $journal = DB::table('journal_entries')->insertGetId(['company_id' => $receipt->company_id,
            'journal_no' => 'QA-RECEIPT', 'reference_no' => 'OR-MNL-0046281',
            'journal_date' => '2026-11-05', 'source_module' => 'AR',
            'source_type' => 'receipt', 'source_id' => $receipt->id, 'status' => 'posted']);
        DB::table('journal_entry_lines')->insert([
            ['journal_entry_id' => $journal, 'account_id' => $cash,
                'description' => 'Collection OR-MNL-0046281', 'debit' => 100, 'credit' => 0],
            ['journal_entry_id' => $journal, 'account_id' => $ar,
                'description' => 'Applied to BI-1289', 'debit' => 0, 'credit' => 100],
        ]);
        $rows = collect($this->get(route('erp.reports.workbook', ['report' => 'transaction-detail-by-account',
            'period' => '2026-11', 'bank' => 'BDO']))->assertOk()->original->getData()['rows']);
        $this->assertCount(2, $rows->filter(function ($row) { return ($row['NUM'] ?? '') === 'OR-MNL-0046281'; }));
        $this->assertEquals(0, $rows->last()['AMOUNT']);
    }

    public function test_recorded_bills_and_invoices_without_journals_appear_once_with_expense_accounts()
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--seed' => true]);
        $this->actingAsAdmin();
        $bill = DB::table('purchase_documents')->first();
        $category = DB::table('accounts')->value('account_category_id');
        $rent = DB::table('accounts')->insertGetId(['company_id' => $bill->company_id, 'account_category_id' => $category,
            'code' => 'M-16', 'name' => 'M- Transportation', 'type' => 'Expenses']);
        $utilities = DB::table('accounts')->insertGetId(['company_id' => $bill->company_id, 'account_category_id' => $category,
            'code' => 'M-17', 'name' => 'M- Utilities', 'type' => 'Expenses']);
        $vat = DB::table('accounts')->insertGetId(['company_id' => $bill->company_id, 'account_category_id' => $category,
            'code' => 'QA-VAT', 'name' => 'Vat Input Tax', 'type' => 'Other Current Asset']);
        $depreciation = DB::table('accounts')->insertGetId(['company_id' => $bill->company_id, 'account_category_id' => $category,
            'code' => 'QA-DEP', 'name' => 'Acc. Depn-Furn & Equip', 'type' => 'Fixed Asset']);
        DB::table('accounting_control_accounts')->updateOrInsert(
            ['company_id' => $bill->company_id, 'control_key' => 'input_vat'], ['account_id' => $depreciation]
        );
        $ap = DB::table('accounts')->insertGetId(['company_id' => $bill->company_id, 'account_category_id' => $category,
            'code' => 'QA-AP-BDO', 'name' => 'A/P Trade BDO', 'type' => 'Liabilities']);
        DB::table('purchase_documents')->where('id', $bill->id)->update([
            'document_date' => '2026-11-05', 'status' => 'paid', 'posting_status' => 'unposted',
            'journal_entry_id' => null, 'ap_account' => 'A/P Trade BDO', 'gross_amount' => 112,
            'subtotal' => 100, 'tax_total' => 12, 'withholding_tax_amount' => 0, 'grand_total' => 112,
            'currency' => 'PHP', 'memo' => 'Recorded bill description',
        ]);
        DB::table('vendor_bill_lines')->where('purchase_document_id', $bill->id)->delete();
        DB::table('vendor_bill_lines')->insert([
            ['purchase_document_id' => $bill->id, 'account_name' => 'M-16 - M- Transportation', 'amount' => 60, 'memo' => 'Transport line'],
            ['purchase_document_id' => $bill->id, 'account_name' => 'M-17 - M- Utilities', 'amount' => 40, 'memo' => 'Utilities line'],
        ]);
        $payment = DB::table('payments')->first();
        DB::table('payments')->where('id', $payment->id)->update([
            'bill_no' => $bill->document_no, 'status' => 'released', 'approval_status' => 'Released',
        ]);
        $invoice = DB::table('sales_documents')->first();
        DB::table('sales_documents')->where('id', $invoice->id)->update([
            'document_date' => '2026-11-05', 'status' => 'paid', 'posting_status' => 'unposted',
            'journal_entry_id' => null, 'grand_total' => 112, 'freight_total' => 0,
            'tax_total' => 12, 'vatable_amount' => 100, 'currency' => 'PHP', 'ar_account_code' => 'AR_TRADE_BI',
        ]);

        $url = route('erp.reports.workbook', ['report' => 'transaction-detail-by-account', 'period' => '2026-11', 'bank' => 'BDO']);
        $rows = collect($this->get($url)->assertOk()->original->getData()['rows'])->filter(function ($row) { return isset($row['NUM']); });
        $this->assertEquals(60, $rows->firstWhere('ACCOUNT', 'M-16 - M- Transportation')['DEBIT']);
        $this->assertEquals(40, $rows->firstWhere('ACCOUNT', 'M-17 - M- Utilities')['DEBIT']);
        $this->assertEquals(12, $rows->firstWhere('ACCOUNT', 'QA-VAT - Vat Input Tax')['DEBIT']);
        $this->assertNull($rows->firstWhere('ACCOUNT', 'QA-DEP - Acc. Depn-Furn & Equip'));
        $this->assertSame('Transport line', $rows->firstWhere('ACCOUNT', 'M-16 - M- Transportation')['MEMO']);
        $this->assertSame($payment->voucher_no, $rows->firstWhere('ACCOUNT', 'M-16 - M- Transportation')['CV#']);
        $this->assertTrue($rows->contains(function ($row) use ($invoice) { return $row['NUM'] === $invoice->document_no && $row['TYPE'] === 'Invoice'; }));

        $controlAccount = new \ReflectionMethod(\App\Services\Accounting\PostingService::class, 'controlAccount');
        $controlAccount->setAccessible(true);
        $this->assertEquals($vat, $controlAccount->invoke(app(\App\Services\Accounting\PostingService::class), $bill->company_id, 'input_vat'));
        $this->assertEquals($vat, DB::table('accounting_control_accounts')->where('company_id', $bill->company_id)
            ->where('control_key', 'input_vat')->value('account_id'));

        $journal = DB::table('journal_entries')->insertGetId(['company_id' => $bill->company_id,
            'journal_no' => 'QA-POSTED-BILL', 'journal_date' => '2026-11-05', 'source_module' => 'AP',
            'source_type' => 'purchase_document', 'source_id' => $bill->id, 'status' => 'posted']);
        DB::table('journal_entry_lines')->insert([
            ['journal_entry_id' => $journal, 'account_id' => $rent, 'debit' => 100, 'credit' => 0],
            ['journal_entry_id' => $journal, 'account_id' => $ap, 'debit' => 0, 'credit' => 100],
        ]);
        $rows = collect($this->get($url)->assertOk()->original->getData()['rows'])->filter(function ($row) use ($bill) {
            return ($row['BILL #'] ?? '') === $bill->document_no;
        });
        $this->assertCount(2, $rows);
    }

    public function test_existing_bill_other_expenses_are_broken_out_by_account_and_line_description()
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--seed' => true]);
        $this->actingAsAdmin();
        DB::table('journal_entry_lines')->delete();
        DB::table('journal_entries')->delete();
        $bill = DB::table('purchase_documents')->first();
        DB::table('purchase_documents')->where('id', $bill->id)->update([
            'document_date' => '2026-11-05', 'status' => 'posted', 'memo' => 'Bill summary',
        ]);
        $category = DB::table('accounts')->value('account_category_id');
        $rent = DB::table('accounts')->insertGetId(['company_id' => $bill->company_id, 'account_category_id' => $category, 'code' => 'QA-RENT', 'name' => 'Rent Expense', 'type' => 'Expenses']);
        $utilities = DB::table('accounts')->insertGetId(['company_id' => $bill->company_id, 'account_category_id' => $category, 'code' => 'QA-UTIL', 'name' => 'Utilities Expense', 'type' => 'Expenses']);
        $payable = DB::table('accounts')->insertGetId(['company_id' => $bill->company_id, 'account_category_id' => $category, 'code' => 'QA-AP-BDO', 'name' => 'A/P Trade BDO', 'type' => 'Liabilities']);
        DB::table('vendor_bill_lines')->where('purchase_document_id', $bill->id)->delete();
        DB::table('vendor_bill_lines')->insert([
            ['purchase_document_id' => $bill->id, 'account_id' => $rent, 'amount' => 60, 'memo' => 'November rent'],
            ['purchase_document_id' => $bill->id, 'account_id' => $utilities, 'amount' => 40, 'memo' => 'November utilities'],
        ]);
        $journal = DB::table('journal_entries')->insertGetId([
            'company_id' => $bill->company_id, 'journal_no' => 'QA-MULTI-BILL', 'journal_date' => '2026-11-05',
            'source_module' => 'AP', 'source_type' => 'purchase_document', 'source_id' => $bill->id, 'status' => 'posted',
        ]);
        DB::table('journal_entry_lines')->insert([
            ['journal_entry_id' => $journal, 'account_id' => $rent, 'description' => 'Shipment/vendor cost - '.$bill->document_no, 'debit' => 100, 'credit' => 0],
            ['journal_entry_id' => $journal, 'account_id' => $payable, 'description' => 'Accounts payable - '.$bill->document_no, 'debit' => 0, 'credit' => 100],
        ]);

        $response = $this->get(route('erp.reports.workbook', ['report' => 'transaction-detail-by-account', 'period' => '2026-11', 'bank' => 'BDO']))->assertOk();
        $rows = collect($response->original->getData()['rows'])->filter(function ($row) { return isset($row['NUM']); });
        $this->assertEquals(60, $rows->firstWhere('ACCOUNT', 'QA-RENT - Rent Expense')['DEBIT']);
        $this->assertEquals(40, $rows->firstWhere('ACCOUNT', 'QA-UTIL - Utilities Expense')['DEBIT']);
        $this->assertSame('November rent', $rows->firstWhere('ACCOUNT', 'QA-RENT - Rent Expense')['MEMO']);
        $this->assertSame('November utilities', $rows->firstWhere('ACCOUNT', 'QA-UTIL - Utilities Expense')['MEMO']);
        $this->assertSame('', $rows->firstWhere('ACCOUNT', 'QA-RENT - Rent Expense')['CV#']);
        $trial = $this->get(route('erp.reports.trial-balance', ['period' => '2026-11', 'bank' => 'BDO']))->assertOk()->original->getData()['rows'];
        $this->assertEquals(60, collect($trial)->firstWhere('__account_id', $rent)['JOURNAL BOOK']);
        $this->assertEquals(40, collect($trial)->firstWhere('__account_id', $utilities)['JOURNAL BOOK']);
        $ledger = $this->get(route('erp.reports.workbook', ['report' => 'general-ledger', 'period' => '2026-11']))->assertOk()->original->getData()['rows'];
        $this->assertTrue(collect($ledger)->contains(function ($row) { return strpos($row['SOURCE'], 'Rent Expense November rent') !== false && $row['DEBIT'] == 60; }));
        $this->assertTrue(collect($ledger)->contains(function ($row) { return strpos($row['SOURCE'], 'Utilities Expense November utilities') !== false && $row['DEBIT'] == 40; }));
        $this->assertSame($bill->document_no, collect($ledger)->firstWhere('DEBIT', 60)['BILL #']);
        $journalRows = $this->get(route('erp.reports.workbook', ['report' => 'general-journal', 'period' => '2026-11']))->assertOk()->original->getData()['rows'];
        $this->assertSame($bill->document_no, collect($journalRows)->firstWhere('JV NO', 'QA-MULTI-BILL')['BILL #']);

        $payment = DB::table('payments')->first();
        DB::table('payments')->where('id', $payment->id)->update([
            'bill_no' => $bill->document_no, 'payment_date' => '2026-11-20', 'amount' => 100,
            'status' => 'released', 'approval_status' => 'Released',
        ]);
        $cash = DB::table('accounts')->insertGetId(['company_id' => $bill->company_id, 'account_category_id' => $category, 'code' => 'QA-CASH-BDO', 'name' => 'Cash in Bank BDO', 'type' => 'Assets']);
        $paymentJournal = DB::table('journal_entries')->insertGetId([
            'company_id' => $bill->company_id, 'journal_no' => 'QA-MULTI-PAY', 'journal_date' => '2026-11-20',
            'source_module' => 'AP', 'source_type' => 'payment', 'source_id' => $payment->id, 'status' => 'posted',
        ]);
        DB::table('journal_entry_lines')->insert([
            ['journal_entry_id' => $paymentJournal, 'account_id' => $payable, 'description' => 'Settlement of '.$bill->document_no, 'debit' => 100, 'credit' => 0],
            ['journal_entry_id' => $paymentJournal, 'account_id' => $cash, 'description' => 'Supplier payment', 'debit' => 0, 'credit' => 100],
        ]);
        $disbursement = $this->get(route('erp.reports.workbook', ['report' => 'disbursement', 'period' => '2026-11']))->assertOk()->original->getData();
        $paymentRow = collect($disbursement['rows'])->firstWhere('CV#', $payment->voucher_no);
        $this->assertEquals(60, $paymentRow['EXPENSE: QA-RENT - Rent Expense']);
        $this->assertEquals(40, $paymentRow['EXPENSE: QA-UTIL - Utilities Expense']);
        $this->assertContains('EXPENSE: QA-RENT - Rent Expense', $disbursement['activeReport']['columns']);
    }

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
            'remarks' => 'Vendor bill description',
        ]);
        DB::table('vendor_bill_lines')->where('purchase_document_id', $bill->id)->delete();
        DB::table('vendor_bill_lines')->insert([
            'purchase_document_id' => $bill->id, 'memo' => 'Freight handling details', 'amount' => 100,
        ]);
        $billMemo = 'November freight expense; Vendor bill description; Freight handling details';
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
        $billRow = $details->firstWhere('TYPE', 'Bill');
        $paymentRow = $details->first(function ($row) { return strpos($row['TYPE'], 'Bill Pmt') === 0; });
        $this->assertSame($bill->document_no, $billRow['NUM']);
        $this->assertSame($bill->document_no, $billRow['BILL #']);
        $this->assertSame($bill->document_no, $paymentRow['BILL #']);
        $this->assertSame($payment->voucher_no, $billRow['CV#']);
        $this->assertSame($payment->voucher_no, $paymentRow['CV#']);
        $this->assertSame($billMemo, $billRow['MEMO']);
        $this->assertSame($billMemo.'; Freight payment description', $paymentRow['MEMO']);
        $this->assertEquals(100, $details->firstWhere('ACCOUNT', 'QA-EXP - Freight Expense')['DEBIT']);

        DB::table('payments')->where('id', $payment->id)->update(['bill_no' => null]);
        DB::table('payment_applications')->where('payment_id', $payment->id)->delete();
        DB::table('payment_applications')->insert([
            'payment_id' => $payment->id, 'purchase_document_id' => $bill->id, 'amount_applied' => 100,
        ]);
        $response = $this->get(route('erp.reports.workbook', ['report' => 'transaction-detail-by-account', 'period' => '2026-11', 'bank' => 'BDO']))->assertOk();
        $paymentRow = collect($response->original->getData()['rows'])->first(function ($row) { return strpos($row['TYPE'] ?? '', 'Bill Pmt') === 0; });
        $billRow = collect($response->original->getData()['rows'])->firstWhere('TYPE', 'Bill');
        $this->assertSame($vendorName, $paymentRow['NAME']);
        $this->assertSame($bill->document_no, $paymentRow['BILL #']);
        $this->assertSame($payment->voucher_no, $paymentRow['CV#']);
        $this->assertSame($payment->voucher_no, $billRow['CV#']);
        $this->assertSame($billMemo.'; Freight payment description', $paymentRow['MEMO']);
        $disbursement = $this->get(route('erp.reports.workbook', ['report' => 'disbursement', 'period' => '2026-11']))->assertOk()->original->getData();
        $this->assertSame($bill->document_no, collect($disbursement['rows'])->firstWhere('CV#', $payment->voucher_no)['BILL #']);

        DB::table('payments')->where('id', $payment->id)->update([
            'voucher_description' => ' ', 'payee_snapshot' => 'Freight Payee Snapshot',
        ]);
        $response = $this->get(route('erp.reports.workbook', ['report' => 'transaction-detail-by-account', 'period' => '2026-11', 'bank' => 'BDO']))->assertOk();
        $paymentRow = collect($response->original->getData()['rows'])->first(function ($row) { return strpos($row['TYPE'] ?? '', 'Bill Pmt') === 0; });
        $this->assertSame('Freight Payee Snapshot', $paymentRow['NAME']);
        $this->assertSame($billMemo, $paymentRow['MEMO']);
        $export = $this->get(route('erp.reports.workbook-excel', ['report' => 'transaction-detail-by-account', 'period' => '2026-11', 'bank' => 'BDO']))->assertOk();
        $path = $export->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        try {
            $zip->open($path);
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $this->assertNotFalse(simplexml_load_string($xml));
            $this->assertNotFalse(simplexml_load_string($zip->getFromName('xl/styles.xml')));
            $this->assertContains('<pane xSplit="2" ySplit="1"', $xml);
            $this->assertContains('<c r="F1" s="8" t="inlineStr"><is><t xml:space="preserve">BILL #</t>', $xml);
            $this->assertContains('<c r="G1" s="8" t="inlineStr"><is><t xml:space="preserve">AP BANK</t>', $xml);
            $this->assertContains('<c r="H1" s="8" t="inlineStr"><is><t xml:space="preserve">CV#</t>', $xml);
            $this->assertContains('<c r="I1" s="8" t="inlineStr"><is><t xml:space="preserve">CV BANK</t>', $xml);
            $this->assertContains($billMemo, $xml);
            $this->assertContains($bill->document_no, $xml);
            $this->assertNotContains('Automatic settlement text', $xml);
        } finally {
            $zip->close();
            @unlink($path);
        }
    }

    public function test_receipts_show_customer_and_applied_invoice_description_in_screen_and_excel()
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--seed' => true]);
        $this->actingAsAdmin();
        DB::table('journal_entry_lines')->delete();
        DB::table('journal_entries')->delete();
        $receipt = DB::table('receipts')->first();
        $invoice = DB::table('sales_documents')->first();
        $customerName = DB::table('customers')->where('id', $receipt->customer_id)->value('name');
        DB::table('sales_documents')->where('id', $invoice->id)->update([
            'remarks' => 'Actual local freight description', 'memo' => 'Separate invoice memo',
        ]);
        DB::table('receipt_applications')->where('receipt_id', $receipt->id)->delete();
        DB::table('receipt_applications')->insert([
            'receipt_id' => $receipt->id, 'sales_document_id' => $invoice->id, 'amount_applied' => 100,
        ]);
        $journal = DB::table('journal_entries')->insertGetId([
            'company_id' => $receipt->company_id, 'journal_no' => 'QA-RECEIPT', 'reference_no' => 'QA-RECEIPT',
            'journal_date' => '2026-11-05', 'source_module' => 'AR', 'source_type' => 'receipt',
            'source_id' => $receipt->id, 'status' => 'posted',
        ]);
        $accounts = DB::table('accounts')->where('company_id', $receipt->company_id)->take(2)->pluck('id')->all();
        foreach ([['Collection QA-RECEIPT', 100, 0], ['Applied to '.$invoice->document_no, 0, 100]] as $index => $line) {
            DB::table('journal_entry_lines')->insert([
                'journal_entry_id' => $journal, 'account_id' => $accounts[$index],
                'description' => $line[0], 'debit' => $line[1], 'credit' => $line[2],
            ]);
        }
        $params = ['report' => 'transaction-detail-by-account', 'period' => '2026-11'];
        $response = $this->get(route('erp.reports.workbook', $params))->assertOk();
        $details = collect($response->original->getData()['rows'])->filter(function ($row) { return isset($row['NUM']); });
        $this->assertCount(2, $details);
        $this->assertSame([$customerName], $details->pluck('NAME')->unique()->values()->all());
        $this->assertSame(['Actual local freight description'], $details->pluck('MEMO')->unique()->values()->all());
        $export = $this->get(route('erp.reports.workbook-excel', $params))->assertOk();
        $path = $export->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        try {
            $zip->open($path);
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $this->assertContains(htmlspecialchars($customerName, ENT_XML1 | ENT_QUOTES, 'UTF-8'), $xml);
            $this->assertContains('Actual local freight description', $xml);
            $this->assertNotContains('Applied to ', $xml);
            $this->assertNotContains('Separate invoice memo', $xml);
        } finally {
            $zip->close();
            @unlink($path);
        }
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
            ->assertSee('Debit and Credit warning')->assertSee('QA-DETAIL-0')
            ->assertSee('difference PHP 125.00')->assertSee('The posted journal itself does not balance.')
            ->assertSee('report-warning-row')
            ->assertViewHas('period', '2026-11')
            ->assertViewHas('rows', function ($rows) {
                $details = collect($rows)->filter(function ($row) { return isset($row['NUM']) && strpos($row['NUM'], 'QA-DETAIL-') === 0; })->values();
                if ($details->count() !== 1 || $details[0]['AMOUNT'] !== 125.0 || $details[0]['BALANCE'] !== 125.0) {
                    return false;
                }
                $subtotal = collect($rows)->firstWhere('ACCOUNT', 'Total QA-BDO - QA Expense BDO');
                if (!$subtotal || $subtotal['AMOUNT'] !== 125.0) { return false; }
                $total = collect($rows)->last();
                if ($total['DEBIT'] != 125 || $total['CREDIT'] != 0 || $total['AMOUNT'] != 125) { return false; }
                foreach ($rows as $row) {
                    if (isset($row['DATE']) && substr($row['DATE'], 0, 7) !== '2026-11') {
                        return false;
                    }
                }
                return true;
            });
        $export = $this->get(route('erp.reports.workbook-excel', [
            'report' => 'transaction-detail-by-account', 'period' => '2026-11', 'bank' => 'BDO',
        ]))->assertOk();
        $path = $export->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        try {
            $zip->open($path);
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $this->assertTrue(strpos($xml, 'difference PHP 125.00') !== false);
            $this->assertTrue(strpos($xml, 's="12"') !== false);
            $this->assertTrue(strpos($zip->getFromName('xl/styles.xml'), 'FF991B1B') !== false);
        } finally {
            $zip->close();
            @unlink($path);
        }
        $this->get($url.'?period=2026-11&bank=INVALID')->assertStatus(302)->assertSessionHasErrors('bank');
        $this->get($url.'?period=2026-13')->assertStatus(302)->assertSessionHasErrors('period');
    }
}
