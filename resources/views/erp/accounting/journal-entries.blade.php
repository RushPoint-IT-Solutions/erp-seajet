@extends('erp.layout')

@section('title', 'Journal Entry')
@section('page-title', 'Journal Entry')

@section('content')
    @php
        $oldAccounts = old('line_account', $editing ? $editingLines->pluck('account_id')->all() : ['', '']);
        $oldDescriptions = old('line_description', $editing ? $editingLines->pluck('description')->all() : ['', '']);
        $oldTaxCategories = old('line_tax_category', $editing ? $editingLines->pluck('tax_category')->all() : ['', '']);
        $oldWithholdingRates = old('line_withholding_tax_rate', $editing ? $editingLines->pluck('withholding_tax_rate')->all() : ['', '']);
        $oldDebits = old('line_debit', $editing ? $editingLines->pluck('debit')->all() : ['', '']);
        $oldCredits = old('line_credit', $editing ? $editingLines->pluck('credit')->all() : ['', '']);
        $journalRowCount = max(2, count($oldAccounts));
        $journalSort = request('sort', 'journal_date');
        $journalSort = in_array($journalSort, ['journal_no', 'journal_date', 'payee', 'reference_no', 'shipment_job_id', 'memo', 'source', 'status', 'amount'], true) ? $journalSort : 'journal_date';
        $journalDirection = request('direction') === 'asc' ? 'asc' : 'desc';
    @endphp
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
        <div>
            <h1 class="h3 fw-bold mb-1">{{ $editing ? 'Edit Journal Entry' : 'Create Journal Entry' }}</h1>
            <p class="text-muted mb-0">Posts directly to the general ledger. Total debits must equal total credits before this entry can be saved.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="{{ route('erp.accounting.opening-balances.import') }}" class="btn btn-outline-primary"><i class="bi bi-upload me-1"></i> Import Opening Balances</a>
            <a href="{{ route('erp.accounting.coa') }}" class="btn btn-outline-secondary"><i class="bi bi-list-columns me-1"></i> Chart of Accounts</a>
        </div>
    </div>

    @if($errors->any())
        <div class="alert alert-danger">
            <ul class="mb-0">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif
    @if(session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif

    <form class="erp-card p-4" method="post" action="{{ $editing ? route('erp.accounting.journals.update', $editing->id) : route('erp.accounting.journals.review') }}" id="journalForm">
        {{ csrf_field() }}
        <div class="row g-3">
            <div class="col-lg-2 col-md-3">
                <label class="form-label">Journal No</label>
                <input name="journal_no" class="form-control" value="{{ old('journal_no', $editing->journal_no ?? $nextJournalNo) }}" required>
            </div>
            <div class="col-lg-2 col-md-3">
                <label class="form-label">Journal Date</label>
                <input name="journal_date" type="date" class="form-control" value="{{ old('journal_date', $editing->journal_date ?? date('Y-m-d')) }}" required>
            </div>
            <div class="col-lg-3 col-md-6">
                <label class="form-label">Shipment Job ID</label>
                <input name="shipment_job_id" class="form-control" value="{{ old('shipment_job_id', $editing->shipment_job_id ?? '') }}">
            </div>
            <div class="col-lg-2 col-md-6">
                <label class="form-label">Reference No</label>
                <input name="reference_no" class="form-control" value="{{ old('reference_no', $editing->reference_no ?? '') }}">
            </div>
            <div class="col-lg-3 col-md-6">
                <label class="form-label">Payee</label>
                <select name="payee_supplier_id" id="journalPayee" class="form-select erp-select">
                    <option value=""></option>
                    @foreach($suppliers as $supplier)
                        <option value="{{ $supplier['id'] }}"
                                data-name="{{ $supplier['name'] }}"
                                {{ (string) old('payee_supplier_id', $editingSupplierId) === (string) $supplier['id'] ? 'selected' : '' }}>
                            {{ $supplier['supplier_id'] }} - {{ $supplier['name'] }}
                        </option>
                    @endforeach
                </select>
                <input type="hidden" name="payee" id="journalPayeeName" value="{{ old('payee', $editing->payee ?? '') }}">
            </div>
        </div>

        <div class="alert alert-light border small text-muted mt-3 mb-0">
            VAT and EWT are calculated from the amount on each tagged line. Apply tax only to the underlying taxable line and leave balancing tax/payable lines untagged.
        </div>

        <div class="table-responsive mt-4">
            <table class="table align-middle" id="journalLines">
                <thead>
                <tr>
                    <th style="min-width: 260px">Account</th>
                    <th>Description</th>
                    <th style="min-width: 135px">VAT</th>
                    <th style="min-width: 105px">EWT</th>
                    <th class="text-end" style="width: 150px">Debit</th>
                    <th class="text-end" style="width: 150px">Credit</th>
                    <th class="text-center no-print" style="width: 52px"></th>
                </tr>
                </thead>
                <tbody>
                @for($i = 0; $i < $journalRowCount; $i++)
                    <tr>
                        <td>
                            <select name="line_account[]" class="form-select journal-account-search">
                                <option value=""></option>
                                @foreach($accounts as $account)
                                    <option value="{{ $account->id }}" {{ (string) ($oldAccounts[$i] ?? '') === (string) $account->id ? 'selected' : '' }}>{{ $account->label }}</option>
                                @endforeach
                            </select>
                        </td>
                        <td><input name="line_description[]" class="form-control" value="{{ $oldDescriptions[$i] ?? '' }}"></td>
                        <td>
                            <select name="line_tax_category[]" class="form-select line-tax-category">
                                <option value="">No VAT</option>
                                <option value="VAT12" {{ ($oldTaxCategories[$i] ?? '') === 'VAT12' ? 'selected' : '' }}>VAT 12%</option>
                                <option value="ZERO" {{ ($oldTaxCategories[$i] ?? '') === 'ZERO' ? 'selected' : '' }}>Zero-rated</option>
                                <option value="EXEMPT" {{ ($oldTaxCategories[$i] ?? '') === 'EXEMPT' ? 'selected' : '' }}>VAT-exempt</option>
                            </select>
                        </td>
                        <td>
                            <select name="line_withholding_tax_rate[]" class="form-select line-ewt-rate">
                                @foreach([0, 2, 5, 10] as $rate)
                                    <option value="{{ $rate }}" {{ (float) ($oldWithholdingRates[$i] ?? 0) === (float) $rate ? 'selected' : '' }}>{{ $rate ? $rate.'% EWT' : 'No EWT' }}</option>
                                @endforeach
                            </select>
                        </td>
                        <td><input name="line_debit[]" class="form-control text-end line-debit" value="{{ $oldDebits[$i] ?? '' }}"></td>
                        <td><input name="line_credit[]" class="form-control text-end line-credit" value="{{ $oldCredits[$i] ?? '' }}"></td>
                        <td class="text-center no-print"><button type="button" class="btn btn-sm btn-outline-danger remove-line"><i class="bi bi-trash"></i></button></td>
                    </tr>
                @endfor
                </tbody>
                <tfoot>
                <tr class="fw-bold">
                    <td colspan="4" class="text-end">Totals</td>
                    <td class="text-end" id="totalDebit">0.00</td>
                    <td class="text-end" id="totalCredit">0.00</td>
                    <td class="no-print"></td>
                </tr>
                <tr>
                    <td colspan="7" class="text-end small">
                        <span class="text-muted me-3">Input VAT: <strong id="totalVat">0.00</strong></span>
                        <span class="text-muted">EWT: <strong id="totalEwt">0.00</strong></span>
                    </td>
                </tr>
                <tr>
                    <td colspan="7" id="balanceWarning" class="text-danger small no-print" style="display:none;">Total debits must equal total credits before this entry can be posted.</td>
                </tr>
                </tfoot>
            </table>
        </div>
        <button type="button" class="btn btn-outline-secondary btn-sm no-print" id="addJournalLine"><i class="bi bi-plus-circle me-1"></i>Add Line</button>

        <div class="col-12 mt-4">
            <label class="form-label">Memo</label>
            <textarea name="memo" class="form-control" rows="3">{{ old('memo', $editing->memo ?? '') }}</textarea>
        </div>
        <div class="d-flex justify-content-end gap-2 mt-4">
            <a href="{{ route('erp.modules.show', 'accounting') }}" class="btn btn-outline-secondary">Cancel</a>
            <a href="{{ route('erp.accounting.journals') }}" class="btn btn-outline-secondary" onclick="return confirm('Clear all unsaved Journal Entry values?')"><i class="bi bi-arrow-counterclockwise me-1"></i>Clear Form</a>
            <button class="btn btn-primary" id="postJournalBtn"><i class="bi bi-check2 me-1"></i> {{ $editing ? 'Save Changes' : 'Post Journal Entry' }}</button>
        </div>
    </form>

    <div class="erp-card p-4 mt-4">
        <div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
            <h2 class="h6 fw-bold">Journal Entries <small class="text-muted">Recently Posted Journal Entries</small></h2>
            <form method="get" action="{{ route('erp.accounting.journals') }}" class="d-flex gap-2">
                <input type="hidden" name="sort" value="{{ $journalSort }}">
                <input type="hidden" name="direction" value="{{ $journalDirection }}">
                <input name="search" class="form-control form-control-sm" placeholder="Search journal entries" aria-label="Search journal entries" value="{{ request('search') }}">
                <button class="btn btn-sm btn-outline-primary">Search</button>
                <a class="btn btn-sm btn-outline-secondary" href="{{ route('erp.accounting.journals') }}">Reset</a>
            </form>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                <tr>
                    @foreach(['journal_no' => 'Journal No', 'journal_date' => 'Date', 'payee' => 'Payee', 'reference_no' => 'Reference No', 'shipment_job_id' => 'Shipment Job ID', 'memo' => 'Memo', 'source' => 'Source', 'status' => 'Status', 'amount' => 'Amount'] as $column => $label)
                        <th class="{{ $column === 'amount' ? 'text-end' : '' }}" aria-sort="{{ $journalSort === $column ? ($journalDirection === 'asc' ? 'ascending' : 'descending') : 'none' }}">
                            <a class="journal-sort text-decoration-none text-reset d-inline-flex align-items-center gap-2" href="{{ route('erp.accounting.journals', ['search' => request('search'), 'sort' => $column, 'direction' => $journalSort === $column && $journalDirection === 'asc' ? 'desc' : 'asc']) }}" aria-label="Sort {{ $label }} {{ $journalSort === $column && $journalDirection === 'asc' ? 'descending' : 'ascending' }}">
                                {{ $label }}
                                <span class="journal-sort-arrows" aria-hidden="true"><span class="{{ $journalSort === $column && $journalDirection === 'asc' ? 'active' : '' }}">▲</span><span class="{{ $journalSort === $column && $journalDirection === 'desc' ? 'active' : '' }}">▼</span></span>
                            </a>
                        </th>
                    @endforeach
                    <th class="text-end">Action</th>
                </tr>
                </thead>
                <tbody>
                @forelse($recentEntries as $entry)
                    <tr>
                        <td>{{ $entry->journal_no }}</td>
                        <td>{{ $entry->journal_date }}</td>
                        <td>{{ $entry->payee ?: '-' }}</td>
                        <td>{{ $entry->reference_no ?: '-' }}</td>
                        <td>{{ $entry->shipment_job_id ?: '-' }}</td>
                        <td>{{ $entry->memo ?: '-' }}</td>
                        <td><span class="badge {{ $entry->manual ? 'text-bg-primary' : 'text-bg-secondary' }}">{{ $entry->manual ? 'Manually Encoded' : (stripos((string) $entry->source_type, 'opening_balance') !== false ? 'Imported / Opening Balance' : ($entry->source_type ?: ($entry->source_module ?: 'Unknown'))) }}</span></td>
                        <td><span class="badge text-bg-success text-uppercase">{{ $entry->status }}</span></td>
                        <td class="text-end">{{ number_format($entry->amount, 2) }}</td>
                        <td class="text-end"><a href="{{ route('erp.accounting.journals.show', $entry->id) }}" class="btn btn-sm btn-outline-secondary"><i class="bi bi-eye me-1"></i>View</a>
                            @if($entry->editable)
                                <a href="{{ route('erp.accounting.journals.edit', $entry->id) }}" class="btn btn-sm btn-outline-secondary" title="Edit manual journal"><i class="bi bi-pencil me-1"></i>Edit</a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="10" class="text-center text-muted py-4">No journal entries found.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
            <small class="text-muted">Showing {{ $recentEntries->firstItem() ?: 0 }} to {{ $recentEntries->lastItem() ?: 0 }} of {{ $recentEntries->total() }} entries</small>
            {{ $recentEntries->links() }}
        </div>
    </div>
@endsection

@push('styles')
<style>
    .journal-sort-arrows { display: inline-flex; flex-direction: column; font-size: 9px; line-height: 1; color: #dee2e6; }
    .journal-sort-arrows .active { color: #0d6efd; }
    .journal-sort:hover .journal-sort-arrows { color: #6c757d; }
</style>
@endpush

@push('scripts')
<script>
    $(function () {
        function numberValue(value) {
            var parsed = parseFloat(String(value || '').replace(/,/g, ''));
            return isNaN(parsed) ? 0 : parsed;
        }

        function recalc() {
            var totalDebit = 0;
            var totalCredit = 0;
            var totalVat = 0;
            var totalEwt = 0;
            $('#journalLines tbody tr').each(function () {
                var row = $(this);
                var debit = numberValue(row.find('.line-debit').val());
                var credit = numberValue(row.find('.line-credit').val());
                var taxBase = Math.max(debit, credit);
                totalDebit += debit;
                totalCredit += credit;
                if (row.find('.line-tax-category').val() === 'VAT12') {
                    totalVat += taxBase * 0.12;
                }
                totalEwt += taxBase * (numberValue(row.find('.line-ewt-rate').val()) / 100);
            });

            $('#totalDebit').text(totalDebit.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
            $('#totalCredit').text(totalCredit.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
            $('#totalVat').text(totalVat.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
            $('#totalEwt').text(totalEwt.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }));

            var balanced = Math.abs(totalDebit - totalCredit) < 0.005 && totalDebit > 0;
            $('#balanceWarning').toggle(!balanced);
            $('#postJournalBtn').prop('disabled', !balanced);
        }

        function initAccountSearch(scope) {
            $(scope || document).find('.journal-account-search').each(function () {
                var select = $(this);
                if (select.hasClass('select2-hidden-accessible')) {
                    return;
                }
                select.select2({ width: 'resolve', placeholder: 'Search account', allowClear: true });
            });
        }

        $('#journalLines').on('input change', '.line-debit, .line-credit, .line-tax-category, .line-ewt-rate', recalc);

        $('#journalPayee').on('change', function () {
            if ($(this).val()) { $('#journalPayeeName').val($(this).find(':selected').data('name') || ''); }
        }).trigger('change');

        $('#addJournalLine').on('click', function () {
            var source = $('#journalLines tbody tr:first');
            source.find('.journal-account-search.select2-hidden-accessible').select2('destroy');
            source.find('.select2-container').remove();

            var row = source.clone();
            row.find('input').val('');
            row.find('select').val('');
            row.find('.line-ewt-rate').val('0');
            $('#journalLines tbody').append(row);
            initAccountSearch(source);
            initAccountSearch(row);
        });

        $('#journalLines').on('click', '.remove-line', function () {
            if ($('#journalLines tbody tr').length > 2) {
                $(this).closest('tr').remove();
                recalc();
            }
        });

        initAccountSearch(document);
        recalc();
    });
</script>
@endpush
