<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Erp\ModuleController;
use App\Services\Reports\XlsxReportExporter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DisbursementWorkbookTest extends TestCase
{
    protected function setUp()
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('companies', function (Blueprint $table) {
            $table->increments('id');
        });
        Schema::create('suppliers', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('code')->nullable();
        });
        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('company_id')->default(1);
            $table->string('bank_name');
            $table->string('account_no');
            $table->string('currency')->default('PHP');
        });
        Schema::create('payments', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('company_id')->default(1);
            $table->integer('supplier_id')->default(1);
            $table->integer('bank_account_id')->default(1);
            $table->string('payment_date')->default('2026-10-01');
            $table->string('payment_no')->default('CV-1');
            $table->string('check_no')->default('000471072');
            $table->decimal('amount', 18, 2)->default(6600);
            $table->string('currency')->default('PHP');
            $table->string('payment_method')->default('Cheque');
            $table->string('status')->default('released');
            $table->string('approval_status')->default('Released');
            $table->decimal('exchange_rate', 18, 6)->default(1);
            $table->text('voucher_description')->nullable();
            $table->string('bill_no')->nullable();
        });
        Schema::create('purchase_documents', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('company_id')->default(1);
            $table->integer('supplier_id')->default(1);
            $table->string('document_no');
            $table->text('memo')->nullable();
            $table->text('remarks')->nullable();
        });
        DB::table('companies')->insert(['id' => 1]);
        DB::table('suppliers')->insert(['id' => 1, 'name' => 'Vendor']);
        DB::table('bank_accounts')->insert([
            ['id' => 1, 'bank_name' => 'BDO', 'account_no' => '111'],
            ['id' => 2, 'bank_name' => 'Metrobank', 'account_no' => '222'],
        ]);
    }

    public function test_bank_and_period_filter_preserves_check_and_description()
    {
        foreach ([
            ['voucher_description' => 'Pest control'],
            ['bank_account_id' => 2, 'voucher_description' => 'Other bank'],
            ['company_id' => 2, 'voucher_description' => 'Other company'],
            ['payment_date' => '2026-09-01', 'voucher_description' => 'Other month'],
        ] as $payment) {
            DB::table('payments')->insert($payment);
        }
        request()->merge(['bank_account_id' => '1']);
        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame('000471072', $rows[0]['CHECK#']);
        $this->assertSame('Pest control', $rows[0]['PARTICULARS']);
        $this->assertEquals(6600, $rows[0]['CASH IN BANK- PESO']);

        $path = app(XlsxReportExporter::class)->create([[
            'columns' => array_keys($rows[0]), 'rows' => $rows,
        ]]);
        try {
            $zip = new \ZipArchive();
            $zip->open($path);
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();
            $this->assertContains('t="inlineStr"><is><t xml:space="preserve">000471072</t>', $xml);
            $this->assertContains('Pest control', $xml);
            $this->assertNotContains('Other bank', $xml);
        } finally {
            unlink($path);
        }
    }

    public function test_all_banks_and_vendor_bill_memo_fallback()
    {
        DB::table('purchase_documents')->insert(['document_no' => '000123', 'memo' => 'Freight charges']);
        DB::table('payments')->insert([
            ['bank_account_id' => 1, 'bill_no' => '000123'],
            ['bank_account_id' => 2, 'bill_no' => null],
        ]);
        $rows = $this->rows();
        $this->assertCount(2, $rows);
        $this->assertSame('000123', $rows[0]['BILL #']);
        $this->assertSame('', $rows[1]['BILL #']);
        $this->assertSame('Freight charges', $rows[0]['PARTICULARS']);
        $this->assertSame('', $rows[1]['PARTICULARS']);
        $path = app(XlsxReportExporter::class)->create([['columns' => ['BILL #'], 'rows' => $rows]]);
        try {
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($path) === true);
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();
            $this->assertContains('t="inlineStr"><is><t xml:space="preserve">000123</t>', $xml);
        } finally {
            @unlink($path);
        }
    }

    public function test_multiple_bank_accounts_include_both_currencies_and_exclude_other_banks()
    {
        DB::table('bank_accounts')->insert(['id' => 3, 'bank_name' => 'BDO', 'account_no' => '333', 'currency' => 'USD']);
        DB::table('payments')->insert([
            ['bank_account_id' => 1, 'currency' => 'PHP', 'exchange_rate' => 1],
            ['bank_account_id' => 2, 'currency' => 'PHP', 'exchange_rate' => 1],
            ['bank_account_id' => 3, 'currency' => 'USD', 'exchange_rate' => 56],
        ]);
        request()->merge(['bank_account_ids' => ['1', '3']]);
        $rows = $this->rows();
        $this->assertCount(2, $rows);
        $this->assertEquals(6600, array_sum(array_column($rows, 'CASH IN BANK- PESO')));
        $this->assertEquals(369600, array_sum(array_column($rows, 'CASH IN BANK-USD (PHP EQUIVALENT)')));
        $this->assertEquals(376200, array_sum(array_column($rows, 'ACCOUNTS PAYABLE- TRADE')));
    }

    public function test_invalid_bank_selection_is_rejected()
    {
        request()->merge(['bank_account_ids' => ['1', '999']]);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->rows();
    }

    public function test_draft_and_approved_but_unreleased_vouchers_are_not_cash_disbursements()
    {
        DB::table('payments')->insert([
            ['status' => 'draft', 'approval_status' => 'For Approval'],
            ['status' => 'approved', 'approval_status' => 'Approved'],
        ]);
        $this->assertCount(0, $this->rows());
    }

    public function test_cancelled_and_voided_vouchers_are_shown_with_zero_amounts()
    {
        foreach (['cancelled', 'voided', 'CANCELED', ' Cancelled ', 'void', 'deleted'] as $status) {
            DB::table('payments')->insert(['status' => $status, 'currency' => 'USD', 'exchange_rate' => 56]);
        }
        DB::table('payments')->insert(['approval_status' => 'Voided']);
        $rows = $this->rows();
        $this->assertCount(6, $rows);
        foreach ($rows as $row) {
            $this->assertSame('Cancelled', $row['STATUS']);
            $this->assertEquals(0, $row['CASH IN BANK-USD (PHP EQUIVALENT)']);
            $this->assertEquals(0, $row['CASH IN BANK- PESO']);
            $this->assertEquals(0, $row['ACCOUNTS PAYABLE- TRADE']);
        }
        $this->assertEquals(6600, DB::table('payments')->first()->amount);
    }

    public function test_excel_includes_cancelled_vouchers_and_preserves_released_vouchers()
    {
        DB::table('payments')->insert([
            ['payment_no' => 'CV-CANCELLED-QA', 'status' => 'cancelled'],
            ['payment_no' => 'CV-RELEASED-QA', 'status' => 'released'],
        ]);
        $rows = $this->rows();
        $this->assertCount(2, $rows);
        $this->assertSame('CV-CANCELLED-QA', $rows[0]['CV#']);
        $this->assertEquals(0, $rows[0]['CASH IN BANK- PESO']);
        $this->assertEquals(6600, $rows[1]['CASH IN BANK- PESO']);
        $path = app(XlsxReportExporter::class)->create([[
            'columns' => array_keys($rows[0]), 'rows' => $rows,
        ]]);
        try {
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($path) === true);
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $this->assertContains('CV-RELEASED-QA', $xml);
            $this->assertContains('CV-CANCELLED-QA', $xml);
            $this->assertContains('Cancelled', $xml);
            $zip->close();
        } finally {
            @unlink($path);
        }
    }

    public function test_voided_check_is_shown_even_when_payment_status_is_still_active()
    {
        Schema::create('check_issuances', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('company_id');
            $table->integer('payment_id');
            $table->string('check_no');
            $table->string('status');
        });
        $id = DB::table('payments')->insertGetId(['voucher_description' => 'Cancelled check']);
        DB::table('check_issuances')->insert([
            'company_id' => 1, 'payment_id' => $id, 'check_no' => '000471072', 'status' => 'voided',
        ]);
        $cancelled = $this->rows();
        $this->assertCount(1, $cancelled);
        $this->assertSame('Cancelled', $cancelled[0]['STATUS']);
        $this->assertEquals(0, $cancelled[0]['CASH IN BANK- PESO']);
        DB::table('check_issuances')->update(['check_no' => 'OLD-CHECK']);
        $row = $this->rows()[0];
        $this->assertNotSame('Cancelled', $row['STATUS']);
        $this->assertEquals(6600, $row['ACCOUNTS PAYABLE- TRADE']);
    }

    public function test_expense_account_columns_are_distinct_sorted_and_exported()
    {
        $controller = app(ModuleController::class);
        $expenseColumn = new \ReflectionMethod(ModuleController::class, 'disbursementExpenseColumn');
        $expenseColumn->setAccessible(true);
        $columnsMethod = new \ReflectionMethod(ModuleController::class, 'disbursementReportColumns');
        $columnsMethod->setAccessible(true);
        $rent = $expenseColumn->invoke($controller, (object) ['account_code' => '6100', 'account_name' => 'Rent']);
        $utilities = $expenseColumn->invoke($controller, (object) ['account_code' => '6200', 'account_name' => 'Utilities']);
        $this->assertNotSame($rent, $utilities);
        $rows = [
            ['CV#' => '88916', $utilities => 1200, $rent => 3000],
            ['CV#' => '88917', $rent => 500],
        ];
        $columns = $columnsMethod->invoke($controller, ['CV#', 'OTHER EXPENSE'], $rows);
        $this->assertSame(['CV#', 'EXPENSE: 6100 - Rent', 'EXPENSE: 6200 - Utilities'], $columns);
        $path = app(XlsxReportExporter::class)->create([['columns' => $columns, 'rows' => $rows]]);
        try {
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($path) === true);
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();
            $this->assertContains('EXPENSE: 6100 - Rent', $xml);
            $this->assertContains('EXPENSE: 6200 - Utilities', $xml);
            $this->assertContains('3000', $xml);
            $this->assertContains('1200', $xml);
            $this->assertNotContains('OTHER EXPENSE', $xml);
        } finally {
            unlink($path);
        }
    }

    private function rows()
    {
        $method = new \ReflectionMethod(ModuleController::class, 'disbursementWorkbookRows');
        $method->setAccessible(true);
        return $method->invoke(app(ModuleController::class), '2026-10');
    }
}
