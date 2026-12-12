<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardDetailsTest extends TestCase
{
    protected function setUp()
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--seed' => true]);
        $this->actingAsAdmin();
    }

    public function test_card_details_match_dashboard_totals_and_export_all_records()
    {
        $dashboard = $this->get(route('erp.dashboard'))->assertOk()->assertSee('dashboardDetailsModal');
        foreach ($dashboard->original->getData()['kpis'] as $card) {
            $metric = strtolower(str_replace(' ', '-', $card['label']));
            $url = route('erp.dashboard.details', $metric);
            $details = $this->get($url)->assertOk()->json();
            $this->assertEquals($card['value'], $details['total'], '', 0.005);
            $this->assertSame($card['label'], $details['title']);
            $export = $this->get($url.'?format=xlsx')->assertOk();
            $path = $export->baseResponse->getFile()->getPathname();
            $zip = new \ZipArchive();
            try {
                $this->assertTrue($zip->open($path));
                $sheet = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
                $this->assertCount(count($details['rows']) + 5, $sheet->sheetData->row);
            } finally {
                $zip->close();
                @unlink($path);
            }
        }
    }

    public function test_details_enforce_card_permissions_for_data_and_export()
    {
        $user = User::where('role', 'accounts_payable')->first();
        if (!$user) {
            $user = User::where('role', 'admin')->first();
            $user->role = 'accounts_payable';
            $user->save();
        }
        $this->actingAs($user);
        $this->get(route('erp.dashboard.details', 'expenses'))->assertOk();
        foreach (['revenue', 'profit', 'cash-balance', 'current-vat-due'] as $metric) {
            $url = route('erp.dashboard.details', $metric);
            $this->get($url)->assertStatus(403);
            $this->get($url.'?format=xlsx')->assertStatus(403);
        }
    }

    public function test_bank_details_exclude_other_company_records()
    {
        $companyId = DB::table('companies')->insertGetId(['code' => 'PRIVATE', 'name' => 'Other company']);
        $bankId = DB::table('bank_accounts')->insertGetId([
            'company_id' => $companyId, 'bank_name' => 'PRIVATE BANK', 'account_name' => 'Private account',
            'account_no' => 'PRIVATE-ACCOUNT', 'book_balance' => 999999, 'is_active' => true,
        ]);
        DB::table('bank_transactions')->insert([
            'bank_account_id' => $bankId, 'transaction_date' => '2026-12-12',
            'transaction_type' => 'deposit', 'reference_no' => 'PRIVATE-DEPOSIT',
            'debit' => 999999, 'credit' => 0, 'is_reconciled' => false,
        ]);
        foreach (['cash-balance', 'bank-deposits'] as $metric) {
            $this->get(route('erp.dashboard.details', $metric))->assertOk()->assertDontSee('PRIVATE');
        }
    }
}
