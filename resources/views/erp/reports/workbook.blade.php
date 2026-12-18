@extends('erp.layout')

@section('title', 'Workbook Reports')
@section('page-title', 'Workbook Reports')

@push('styles')
<style>
    .report-tabs {
        overflow-x: auto;
        white-space: nowrap;
    }
    .report-tabs .nav-link {
        border-radius: 6px;
        color: #334155;
        font-weight: 600;
    }
    .report-tabs .nav-link.active {
        background: #1d4ed8;
        color: #fff;
    }
    .workbook-paper {
        background: #fff;
        border: 1px solid #d8dde6;
        box-shadow: 0 14px 36px rgba(15, 23, 42, .08);
        color: #111;
    }
    .workbook-header {
        text-align: center;
        line-height: 1.2;
        padding: 22px 18px 12px;
        font-family: "Times New Roman", Times, serif;
    }
    .workbook-company {
        font-weight: 700;
        font-size: 14px;
        text-transform: uppercase;
    }
    .workbook-title {
        font-weight: 700;
        font-size: 18px;
        text-transform: uppercase;
    }
    .workbook-subtitle {
        font-weight: 700;
        font-size: 13px;
        text-transform: uppercase;
    }
    .workbook-table {
        min-width: 980px;
        font-size: 12px;
        font-family: Arial, sans-serif;
    }
    .workbook-table th {
        background: #f8fafc;
        border: 1px solid #cbd5e1;
        vertical-align: middle;
        text-align: center;
        white-space: nowrap;
    }
    .workbook-table td {
        border: 1px solid #e2e8f0;
        vertical-align: top;
        white-space: nowrap;
    }
    .workbook-table .amount {
        text-align: right;
        font-variant-numeric: tabular-nums;
    }
    .quickbooks-paper .workbook-table { min-width: 1300px; font-size: 11px; font-family: Arial, sans-serif; }
    .quickbooks-paper .workbook-table th { background: #fff; border: 0; border-bottom: 1px solid #999; font-weight: 700; }
    .quickbooks-paper .workbook-table td { border: 0; }
    .quickbooks-paper .workbook-table tr.table-secondary td { background: #fff; }
    .quickbooks-paper .workbook-table tr.table-secondary td:first-child { background: #ffff00; font-weight: 700; }
    .quickbooks-paper .workbook-table tr.table-light td { border-top: 1px solid #aaa; background: #fff; }
    .quickbooks-paper .workbook-table tr.report-warning-row td { background: #fee2e2; color: #991b1b; font-weight: 700; }
    .quickbooks-paper .workbook-table td.report-warning-cell { white-space: normal; min-width: 320px; }
    .sales-history-link { color: #1d4ed8; text-decoration: underline; }
    .workbook-trial-balance { padding: 0 24px 24px; max-width: 1000px; margin: 0 auto; border: 0; box-shadow: none; }
    .workbook-trial-balance .workbook-header { font-family: Arial, sans-serif; }
    .workbook-trial-balance .workbook-table { min-width: 640px; }
    .workbook-trial-balance th { background: #fff; border: 0; border-top: 2px solid #323232; border-bottom: 2px solid #323232; }
    .workbook-trial-balance th:first-child { text-align: left; }
    .workbook-trial-balance td { border: 0; padding: 3px 8px; vertical-align: middle; }
    .workbook-trial-balance td:first-child { font-weight: 700; width: 52%; white-space: normal; }
    .workbook-trial-balance tr.table-light td { background: #fff; border-top: 2px solid #323232; border-bottom: 3px double #323232; }
    @media print {
        .sales-history-link { color: inherit; text-decoration: none; }
        @page { size: A4 {{ $report === 'trial-balance' ? 'portrait' : 'landscape' }}; margin: 8mm; }
        .no-print, .erp-sidebar, .erp-topbar { display: none !important; }
        .erp-shell, .erp-main, .erp-content, main, section {
            display: block !important;
            margin: 0 !important;
            padding: 0 !important;
            width: 100% !important;
        }
        .workbook-paper {
            border: 0;
            box-shadow: none;
        }
    }
</style>
@endpush

@section('content')
@php
    $companyName = $company && !empty($company->name) ? $company->name : 'SEA-JET INTERNATIONAL FORWARDERS, INC.';
    $money = function ($value) {
        if (!is_numeric($value)) {
            return $value;
        }
        $amount = (float) $value;
        if (abs($amount) < .005) {
            return '-';
        }
        return $amount < 0 ? '(' . number_format(abs($amount), 2) . ')' : number_format($amount, 2);
    };
    $periodLabel = preg_match('/^\d{4}-\d{2}$/', $period) ? strtoupper(date('F t, Y', strtotime($period . '-01'))) : strtoupper($period);
    $reportWarnings = $report === 'transaction-detail-by-account'
        ? collect($rows)->pluck('_warning_reason')->filter()->unique()->values() : collect();
@endphp

    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4 no-print">
        <div>
            <h1 class="h3 fw-bold mb-1">Workbook Reports</h1>
            <p class="text-muted mb-0">Report tabs copied from REPORTS.xlsx and connected to live ERP data.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="{{ route('erp.reports.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Reports</a>
            <a href="{{ route('erp.reports.workbook-excel', ['report' => $report, 'period' => $period, 'bank' => request('bank'), 'bank_account_ids' => $selectedBanks->pluck('id')->all()]) }}" class="btn btn-success"><i class="bi bi-file-earmark-excel me-1"></i>Download Excel</a>
            <a href="{{ route('erp.reports.workbook-excel', ['report' => 'all', 'period' => $period, 'bank' => request('bank'), 'bank_account_ids' => $selectedBanks->pluck('id')->all()]) }}" class="btn btn-outline-success"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Download All</a>
            <button class="btn btn-primary" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
        </div>
    </div>

    <div class="row g-3 mb-4 no-print">
        @foreach($summaryCards as $card)
            <div class="col-md-6 col-xl-3">
                <div class="erp-card kpi-card p-3 h-100">
                    <div class="d-flex align-items-start justify-content-between gap-3">
                        <div>
                            <div class="text-muted small">{{ $card['label'] }}</div>
                            <div class="h4 fw-bold mb-0">{{ $card['value'] }}</div>
                        </div>
                        <span class="kpi-icon bg-{{ $card['tone'] }}"><i class="bi {{ $card['icon'] }}"></i></span>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <form class="erp-card p-3 mb-3 no-print" method="get" action="{{ route('erp.reports.workbook', $report) }}">
        <div class="row g-3 align-items-end">
            <div class="col-md-3">
                <label class="form-label">{{ $report === 'transaction-detail-by-account' ? 'Month' : 'Period' }}</label>
                <input type="month" name="period" class="form-control" value="{{ $period }}">
            </div>
            @if(in_array($report, ['trial-balance', 'soa', 'transaction-detail-by-account'], true))
            <div class="col-md-3"><label class="form-label">Bank</label><select name="bank" class="form-select"><option value="">All Banks</option><option value="BDO" {{ request('bank') === 'BDO' ? 'selected' : '' }}>BDO</option><option value="METROBANK" {{ request('bank') === 'METROBANK' ? 'selected' : '' }}>Metrobank</option></select></div>
            @endif
            @if($report === 'disbursement')
                <div class="col-md-6">
                    <label class="form-label">Bank Accounts</label>
                    <details class="border rounded p-2">
                        <summary>{{ $selectedBanks->isEmpty() ? 'All Banks' : $selectedBanks->count().' bank accounts selected' }}</summary>
                        <div class="small text-muted my-2">Select one or more accounts. Leave all unchecked for All Banks.</div>
                        @foreach($bankAccounts as $bank)
                            <label class="d-block py-1"><input type="checkbox" name="bank_account_ids[]" value="{{ $bank->id }}" {{ $selectedBanks->contains('id', $bank->id) ? 'checked' : '' }}> {{ $bank->bank_name }} - {{ $bank->account_no }} ({{ $bank->currency }})</label>
                        @endforeach
                    </details>
                </div>
            @endif
            <div class="col-md-3 d-grid">
                <button class="btn btn-primary"><i class="bi bi-funnel me-1"></i>Apply</button>
            </div>
        </div>
    </form>

    <div class="erp-card p-2 mb-3 no-print">
        <div class="report-tabs">
            <ul class="nav nav-pills flex-nowrap gap-1">
                @foreach($reports as $slug => $item)
                    <li class="nav-item">
                        <a class="nav-link {{ $slug === $report ? 'active' : '' }}" href="{{ route('erp.reports.workbook', ['report' => $slug, 'period' => $period, 'bank' => request('bank')]) }}">
                            <i class="bi {{ $item['icon'] }} me-1"></i>{{ $item['label'] }}
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    </div>

    @if($reportWarnings->isNotEmpty())
        <div class="alert alert-danger" role="alert">
            <strong><i class="bi bi-exclamation-triangle me-1"></i>Debit and Credit warning</strong>
            <ul class="mb-0 mt-2" style="max-height: 220px; overflow-y: auto">
                @foreach($reportWarnings as $warning)<li>{{ $warning }}</li>@endforeach
            </ul>
        </div>
    @endif

    <div class="workbook-paper {{ $report === 'trial-balance' ? 'workbook-trial-balance' : ($report === 'transaction-detail-by-account' ? 'quickbooks-paper' : '') }}">
        @if($report !== 'transaction-detail-by-account')
        <div class="workbook-header">
            <div class="workbook-company">{{ $companyName }}</div>
            <div class="workbook-title">{{ $activeReport['title'] }}</div>
            @if(strpos($report, 'sales-') === 0)<div class="workbook-subtitle">CWT is recognized at collection in the Cash Receipts Book.</div>@endif
            @if(in_array($report, ['trial-balance', 'soa', 'transaction-detail-by-account'], true))<div class="workbook-subtitle">{{ request('bank') ?: 'All Banks' }} · Amounts in PHP</div>@endif
            @if($report === 'trial-balance')<div class="small text-muted">Includes posted entries and approved, unposted vendor bills.</div>@endif
            @if($report === 'disbursement' || strpos($report, 'sales-') === 0 || strpos($report, 'crb-') === 0)
                <div class="workbook-subtitle">All amounts in PHP. USD transactions use their recorded exchange rate.</div>
            @endif
            @if($report === 'disbursement' && $selectedBanks->isNotEmpty())
                @foreach($selectedBanks as $bank)
                    <div class="workbook-subtitle">{{ $bank->bank_name }} - {{ $bank->account_no }} ({{ $bank->currency }})</div>
                @endforeach
            @endif
            <div class="workbook-subtitle">
                @if($report === 'trial-balance')
                    AS OF {{ $periodLabel }}
                @elseif($report === 'bank-recon')
                    {{ $activeReport['subtitle'] }}
                @else
                    FOR THE PERIOD ENDED {{ $periodLabel }}
                    @if(!empty($activeReport['subtitle']))
                        - {{ $activeReport['subtitle'] }}
                    @endif
                @endif
            </div>
        </div>
        @endif

        <div class="table-responsive">
            <table class="table workbook-table mb-0">
                <thead>
                <tr>
                    @foreach($activeReport['columns'] as $column)
                        <th>{{ $report === 'transaction-detail-by-account' && $column === 'ACCOUNT' ? '' : $column }}</th>
                    @endforeach
                </tr>
                </thead>
                <tbody>
                @forelse($rows as $row)
                    <tr class="{{ !empty($row['_group']) ? 'table-secondary fw-bold' : (!empty($row['_subtotal']) ? 'table-light fw-bold' : '') }} {{ !empty($row['_warning_reason']) ? 'report-warning-row' : '' }}">
                        @foreach($activeReport['columns'] as $column)
                            @php
                                $value = $report === 'transaction-detail-by-account' && $column === 'ACCOUNT' && empty($row['_group']) && empty($row['_subtotal'])
                                    ? '' : ($row[$column] ?? '');
                                $isAmount = is_numeric($value) && $column !== 'BILL #' && ($report !== 'transaction-detail-by-account' || in_array($column, ['DEBIT', 'CREDIT', 'AMOUNT', 'BALANCE'], true)) && !($report === 'disbursement' && in_array($column, ['DATE', 'CV#', 'CHECK#', 'PAYEE', 'PARTICULARS'], true));
                            @endphp
                            <td class="{{ $isAmount ? 'amount' : '' }} {{ $report === 'transaction-detail-by-account' && $column === 'WARNING' ? 'report-warning-cell' : '' }}">
                                @if(!empty($row['_history_url']) && in_array($column, ['BILLING INVOICE', 'STATEMENT OF ACCOUNT NUMBER'], true) && (string) $value !== '')
                                    <a class="sales-history-link" href="{{ $row['_history_url'] }}" data-bs-toggle="modal" data-bs-target="#salesHistoryModal" data-history-url="{{ $row['_history_url'] }}">{{ $value }}</a>
                                @elseif($report === 'transaction-detail-by-account' && $column === 'DATE' && $value)
                                    {{ date('n/j/Y', strtotime($value)) }}
                                @else
                                    {{ $report === 'trial-balance' && $isAmount && abs((float) $value) < .005 && empty($row['_subtotal']) ? '' : ($isAmount && ($report === 'transaction-detail-by-account' || ($row['STATUS'] ?? '') === 'Cancelled') ? number_format((float) $value, 2) : ($isAmount ? $money($value) : $value)) }}
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ count($activeReport['columns']) }}" class="text-center text-muted py-4">
                            No database records found for this report and period.
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
    @if(strpos($report, 'sales-') === 0)
        <div class="modal fade no-print" id="salesHistoryModal" tabindex="-1" aria-labelledby="salesHistoryTitle" aria-hidden="true">
            <div class="modal-dialog modal-xl modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header"><h2 class="modal-title fs-5" id="salesHistoryTitle">Document and Payment History</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                    <div class="modal-body" id="salesHistoryBody" aria-live="polite"></div>
                </div>
            </div>
        </div>
    @endif
@endsection

@push('scripts')
<script>
(function () {
    var modal = document.getElementById('salesHistoryModal');
    if (!modal) return;
    var requestNumber = 0;
    modal.addEventListener('show.bs.modal', function (event) {
        var url = event.relatedTarget && event.relatedTarget.getAttribute('data-history-url');
        if (!url) return;
        var current = ++requestNumber;
        var body = document.getElementById('salesHistoryBody');
        body.textContent = 'Loading history...';
        fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (response) {
                if (!response.ok || response.redirected) throw new Error('History could not be loaded. Please refresh and try again.');
                return response.text();
            }).then(function (html) {
                if (current === requestNumber) body.innerHTML = html;
            }).catch(function (error) {
                if (current === requestNumber) body.textContent = error.message;
            });
    });
    modal.addEventListener('hidden.bs.modal', function () { requestNumber++; });
}());
</script>
@endpush
