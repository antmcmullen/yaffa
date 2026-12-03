@extends('template.layouts.page')

@section('title_postfix', __('Auditor'))

@section('content_container_classes', 'container-fluid')

@section('content_header', __('Auditor') . ' – ' . $client['name'])

@php
    $levelClass = ['ok' => 'success', 'warning' => 'warning', 'danger' => 'danger'];
    $statementLabels = [
        'ok' => __('Checkpoint and statement'),
        'misfiled' => __('Statement is in another storage path'),
        'missing_statement' => __('No statement'),
        'missing_checkpoint' => __('No checkpoint'),
        'missing_both' => __('No checkpoint and no statement'),
        'balance_mismatch' => __('Statement closing balance differs from the checkpoint'),
    ];
    $issueLabels = [
        'no_order' => __('No order number'),
        'no_invoice' => __('No invoice'),
        'cost_centre_missing' => __('Cost centre not set'),
        'cost_centre_mismatch' => __('Cost centre differs'),
        'cost_centre_split' => __('Split invoice'),
        'date_close' => __('Date differs'),
        'date_mismatch' => __('Date differs'),
    ];
    $currencyJson = json_encode($baseCurrency);
@endphp

@section('content')
    <form method="GET" action="{{ route('reports.auditor') }}" class="card mb-3">
        <div class="card-body d-flex flex-wrap gap-3 align-items-end">
            <div>
                <label for="auditor-from" class="form-label">{{ __('From') }}</label>
                <input type="date" id="auditor-from" name="from" class="form-control" value="{{ $from->toDateString() }}">
            </div>
            <div>
                <label for="auditor-to" class="form-label">{{ __('To') }}</label>
                <input type="date" id="auditor-to" name="to" class="form-control" value="{{ $to->toDateString() }}">
            </div>
            <div>
                <div class="form-label" id="auditor-financial-year-label">{{ __('Financial year') }}</div>
                <div class="d-flex flex-wrap gap-1" role="group" aria-labelledby="auditor-financial-year-label" dusk="auditor-financial-years">
                    @foreach ($financialYears as $year)
                        @php
                            $yearTo = min($year->end->toDateString(), now()->toDateString());
                            $selected = $from->toDateString() === $year->start->toDateString() && $to->toDateString() === $yearTo;
                        @endphp
                        <a href="{{ route('reports.auditor', array_filter(['from' => $year->start->toDateString(), 'to' => $yearTo, 'show_matched' => $showMatched ? 1 : null])) }}"
                            @class(['btn btn-outline-secondary', 'active' => $selected])
                            @if ($selected) aria-current="true" @endif>{{ $year->label() }}</a>
                    @endforeach
                </div>
            </div>
            @unless ($client['statements_only'])
                <div class="form-check mb-2">
                    <input type="checkbox" id="auditor-show-matched" name="show_matched" value="1" class="form-check-input" @checked($showMatched)>
                    <label for="auditor-show-matched" class="form-check-label">{{ __('Show matched spend and income') }}</label>
                </div>
            @endunless
            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary">{{ __('Apply') }}</button>
                <button type="submit" name="refresh" value="1" class="btn btn-outline-secondary" dusk="auditor-refresh">
                    <i class="fa fa-rotate"></i>
                    {{ __('Reload from Paperless') }}
                </button>
                <a href="{{ route('reports.auditor.sync') }}" class="btn btn-outline-primary" dusk="auditor-sync">
                    <i class="fa fa-cloud-arrow-up"></i>
                    {{ __('Sync to Paperless') }}
                </a>
            </div>
            @isset($fetchedAt)
                <div class="text-muted small mb-2 ms-auto">
                    {{ __('Paperless data from :time', ['time' => $fetchedAt]) }}
                </div>
            @endisset
        </div>
    </form>

    @if ($error)
        <div class="alert alert-danger" dusk="auditor-error">
            <i class="fa fa-triangle-exclamation"></i>
            {{ __('Paperless could not be read.') }}
            <div class="small">{{ $error }}</div>
        </div>
    @else
        @php
            $statementProblems = collect($statements)->where('level', '!=', 'ok')->count();
        @endphp

        <div class="row g-3 mb-3">
            <div class="col-md-6 col-xl-3">
                <a href="#auditor-statements" class="card text-decoration-none h-100">
                    <div class="card-body">
                        <div class="text-muted small">{{ __('Months to check') }}</div>
                        <div class="fs-3 {{ $statementProblems ? 'text-danger' : 'text-success' }}" dusk="auditor-statement-problems">{{ $statementProblems }}</div>
                        <div class="small">{{ __('Bank statements and checkpoints') }}</div>
                    </div>
                </a>
            </div>
            @unless ($client['statements_only'])
            @php
                $proofProblems = collect($proofs['proofs'])->where('level', '!=', 'ok')->count();
                // Spend and income to check: nothing matched, or only some of the lines.
                $unmatched = collect($spend)->whereNotIn('status', ['matched', 'exempt']);
                $matched = collect($spend)->where('status', 'matched');
                $incomeUnmatched = collect($income)->whereNotIn('status', ['matched', 'exempt']);
                $incomeMatched = collect($income)->where('status', 'matched');
            @endphp
            <div class="col-md-6 col-xl-3">
                <a href="#auditor-proofs" class="card text-decoration-none h-100">
                    <div class="card-body">
                        <div class="text-muted small">{{ __('Proofs to check') }}</div>
                        <div class="fs-3 {{ $proofProblems ? 'text-danger' : 'text-success' }}" dusk="auditor-proof-problems">{{ $proofProblems }}</div>
                        <div class="small">{{ __(':count artwork proofs', ['count' => count($proofs['proofs'])]) }}</div>
                    </div>
                </a>
            </div>
            <div class="col-md-6 col-xl-3">
                <a href="#auditor-spend" class="card text-decoration-none h-100">
                    <div class="card-body">
                        <div class="text-muted small">{{ __('Spend without a document') }}</div>
                        <div class="fs-3 {{ $unmatched->isNotEmpty() ? 'text-danger' : 'text-success' }}" dusk="auditor-unmatched-spend">{{ $unmatched->count() }}</div>
                        <div class="small">{{ __(':matched of :total withdrawals matched', ['matched' => $matched->count(), 'total' => count($spend)]) }}</div>
                    </div>
                </a>
            </div>
            <div class="col-md-6 col-xl-3">
                <a href="#auditor-income" class="card text-decoration-none h-100">
                    <div class="card-body">
                        <div class="text-muted small">{{ __('Income without a document') }}</div>
                        <div class="fs-3 {{ $incomeUnmatched->isNotEmpty() ? 'text-danger' : 'text-success' }}" dusk="auditor-unmatched-income">{{ $incomeUnmatched->count() }}</div>
                        <div class="small">{{ __(':matched of :total deposits matched', ['matched' => $incomeMatched->count(), 'total' => count($income)]) }}</div>
                    </div>
                </a>
            </div>
            @endunless
        </div>

        {{-- Bank statements and checkpoints --}}
        @php
            $statementAccounts = collect($statements)->unique('account_id')->values();
        @endphp
        <div class="card mb-3" id="auditor-statements">
            <div class="card-header">
                <div class="card-title">{{ __('Bank statements and checkpoints') }}</div>
            </div>
            <div class="card-body">
                <p class="text-muted small">
                    {{ __('Each account should have a balance checkpoint in YAFFA and a bank statement in Paperless every month.') }}
                </p>
                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle" dusk="table-auditor-statements">
                        <thead>
                            <tr>
                                <th>{{ __('Month') }}</th>
                                @foreach ($statementAccounts as $account)
                                    <th>{{ $account['account_name'] }} <span class="text-muted small">({{ $account['account_label'] }})</span></th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($statementYears as $statementYear)
                                <tr class="table-secondary" data-financial-year="{{ $statementYear['year']->label() }}">
                                    <th colspan="{{ $statementAccounts->count() + 1 }}" scope="rowgroup">
                                        {{ $statementYear['year']->label() }}
                                        @unless ($statementYear['year']->isCalendarYear())
                                            <span class="fw-normal small">
                                                (<span data-date="{{ $statementYear['year']->start->toDateString() }}">{{ $statementYear['year']->start->toDateString() }}</span>
                                                – <span data-date="{{ $statementYear['year']->end->toDateString() }}">{{ $statementYear['year']->end->toDateString() }}</span>)
                                            </span>
                                        @endunless
                                        <span class="fw-normal small ms-2">{{ __('Months to check') }}: {{ $statementYear['problems'] }}</span>
                                    </th>
                                </tr>
                                @foreach ($statementYear['months'] as $month => $cells)
                                <tr data-month="{{ $month }}">
                                    <td class="text-nowrap">{{ \Carbon\Carbon::parse($month . '-01')->isoFormat('MMMM YYYY') }}</td>
                                    @foreach ($statementAccounts as $account)
                                        @php $cell = collect($cells)->firstWhere('account_id', $account['account_id']); @endphp
                                        <td class="table-{{ $levelClass[$cell['level']] }}" data-status="{{ $cell['status'] }}">
                                            <div class="small fw-semibold">
                                                @if ($cell['level'] === 'ok')
                                                    <i class="fa fa-check text-success"></i>
                                                @else
                                                    <i class="fa fa-triangle-exclamation"></i>
                                                    {{ $statementLabels[$cell['status']] }}
                                                @endif
                                            </div>
                                            @foreach ($cell['checkpoints'] as $checkpoint)
                                                <div class="small">
                                                    <i class="fa fa-flag-checkered text-muted"></i>
                                                    <span data-date="{{ $checkpoint['date'] }}">{{ $checkpoint['date'] }}</span>:
                                                    <span data-money-amount="{{ $checkpoint['balance'] }}" data-money-currency="{{ $currencyJson }}">{{ $checkpoint['balance'] }}</span>
                                                </div>
                                            @endforeach
                                            @foreach ($cell['statements'] as $statement)
                                                <div class="small">
                                                    <i class="fa fa-file-lines text-muted"></i>
                                                    <a href="{{ $statement['url'] }}" target="_blank" rel="noopener">{{ $statement['title'] }}</a>
                                                    @if ($statement['misfiled'])
                                                        <span class="badge text-bg-warning">{{ __('Other storage path') }}</span>
                                                    @endif
                                                    @if ($statement['closing_balance'] !== null)
                                                        (<span data-money-amount="{{ $statement['closing_balance'] }}" data-money-currency="{{ $currencyJson }}">{{ $statement['closing_balance'] }}</span>)
                                                    @endif
                                                    <div class="ms-3" data-balance-check="{{ $statement['balance_check'] }}">
                                                        @if ($statement['balance_check'] === 'equal')
                                                            <span class="text-success"><i class="fa fa-check"></i> {{ __('Closing balance matches the checkpoint') }}</span>
                                                        @elseif ($statement['balance_check'] === 'differs')
                                                            <span class="text-danger">
                                                                <i class="fa fa-xmark"></i>
                                                                {{ __('Checkpoint of :date is', ['date' => $statement['checkpoint']['date']]) }}
                                                                <span data-money-amount="{{ $statement['checkpoint']['balance'] }}" data-money-currency="{{ $currencyJson }}">{{ $statement['checkpoint']['balance'] }}</span>;
                                                                {{ __('difference') }}
                                                                <span data-money-amount="{{ $statement['difference'] }}" data-money-currency="{{ $currencyJson }}">{{ $statement['difference'] }}</span>
                                                            </span>
                                                        @elseif ($statement['balance_check'] === 'no_balance')
                                                            <span class="text-muted">{{ __('No closing balance in Paperless') }}</span>
                                                        @endif
                                                        @if ($statement['checkpoint_candidate'])
                                                            <form method="POST" action="{{ route('reports.auditor.checkpoints.store') }}" class="d-inline">
                                                                @csrf
                                                                <input type="hidden" name="paperless_document_id" value="{{ $statement['id'] }}">
                                                                <button type="submit" class="btn btn-sm btn-outline-success py-0" dusk="button-auditor-add-checkpoint-{{ $statement['id'] }}"
                                                                    title="{{ __('Add a checkpoint on :date with this closing balance, linked to the statement', ['date' => $statement['date']]) }}">
                                                                    <i class="fa fa-flag-checkered"></i>
                                                                    {{ __('Add checkpoint') }}
                                                                </button>
                                                            </form>
                                                        @endif
                                                    </div>
                                                </div>
                                            @endforeach
                                        </td>
                                    @endforeach
                                </tr>
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        @unless ($client['statements_only'])
        {{-- Artwork proofs and invoices --}}
        @php
            $proofRows = collect($proofs['proofs']);
            $problemProofs = $proofRows->where('level', '!=', 'ok');
            $okProofs = $proofRows->where('level', 'ok');
        @endphp
        <div class="card mb-3" id="auditor-proofs">
            <div class="card-header">
                <div class="card-title">{{ __('Artwork proofs and invoices') }}</div>
            </div>
            <div class="card-body">
                <p class="text-muted small">
                    {{ __('Each artwork proof should have an invoice with the same order number, the same cost centre and the same date. An invoice tagged as split covers several cost centres, so any proof cost centre matches it. A date up to :days days apart is a warning.', ['days' => $tolerance]) }}
                </p>
                @if ($proofRows->isEmpty())
                    <div class="text-muted">{{ __('No artwork proofs in this period.') }}</div>
                @else
                    @foreach (['problem' => $problemProofs, 'ok' => $okProofs] as $group => $rows)
                        @continue($rows->isEmpty())
                        @if ($group === 'ok')
                            <details class="mb-2">
                                <summary>{{ __(':count proofs match their invoice', ['count' => $rows->count()]) }}</summary>
                        @endif
                        <div class="table-responsive">
                            <table class="table table-striped table-bordered table-sm align-middle" dusk="table-auditor-proofs-{{ $group }}">
                                <thead>
                                    <tr>
                                        <th>{{ __('Proof') }}</th>
                                        <th>{{ __('Order') }}</th>
                                        <th>{{ __('Proof cost centre') }}</th>
                                        <th>{{ __('Invoice') }}</th>
                                        <th>{{ __('Invoice cost centre') }}</th>
                                        <th>{{ __('Issues') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        <tr data-proof-id="{{ $row['proof']['id'] }}">
                                            <td>
                                                <a href="{{ $row['proof']['url'] }}" target="_blank" rel="noopener">{{ $row['proof']['title'] }}</a>
                                                <div class="small text-muted" data-date="{{ $row['proof']['date'] }}">{{ $row['proof']['date'] }}</div>
                                            </td>
                                            <td>{{ $row['proof']['order'] ?? '–' }}</td>
                                            <td>{{ $row['proof']['cost_centre'] ?? '–' }}</td>
                                            <td>
                                                @if ($row['invoice'])
                                                    <a href="{{ $row['invoice']['url'] }}" target="_blank" rel="noopener">{{ $row['invoice']['title'] }}</a>
                                                    <div class="small text-muted" data-date="{{ $row['invoice']['date'] }}">{{ $row['invoice']['date'] }}</div>
                                                @else
                                                    –
                                                @endif
                                            </td>
                                            <td>{{ $row['invoice']['cost_centre'] ?? '–' }}</td>
                                            <td>
                                                @forelse ($row['issues'] as $issue)
                                                    <span class="badge text-bg-{{ $levelClass[$issue['level']] }}">
                                                        {{ $issueLabels[$issue['code']] }}
                                                        @if (in_array($issue['code'], ['date_close', 'date_mismatch'], true))
                                                            ({{ trans_choice(':count day|:count days', $row['invoice']['gap_days'], ['count' => $row['invoice']['gap_days']]) }})
                                                        @endif
                                                    </span>
                                                @empty
                                                    <i class="fa fa-check text-success"></i>
                                                @endforelse
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @if ($group === 'ok')
                            </details>
                        @endif
                    @endforeach
                @endif

                @if ($proofs['invoices_without_proof'] !== [])
                    <h6 class="mt-3">{{ __('Invoices with an order number but no artwork proof') }}</h6>
                    <ul class="small" dusk="auditor-invoices-without-proof">
                        @foreach ($proofs['invoices_without_proof'] as $invoice)
                            <li>
                                <a href="{{ $invoice['url'] }}" target="_blank" rel="noopener">{{ $invoice['title'] }}</a>
                                – {{ __('Order') }} {{ $invoice['order'] }},
                                <span data-date="{{ $invoice['date'] }}">{{ $invoice['date'] }}</span>
                                @if ($invoice['cost_centre'])
                                    , {{ $invoice['cost_centre'] }}
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>

        {{-- Spend and income, and their supporting documents --}}
        @include('reports.auditor.money-card', [
            'kind' => 'spend',
            'title' => __('Spend and supporting documents'),
            'intro' => __('Every line of a withdrawal needs a document: one linked to the line or found by a reference number in the line\'s comment, or one for the whole transaction (linked, or found by a reference number in its comment). A reference number is a document\'s order number or appears in its title. Suggestions are documents within :days days of the payment (by created date or Late Claim Date) that contain the amount.', ['days' => $tolerance]),
            'rows' => $spend,
            'counterpartyLabel' => __('Payee'),
            'allMatchedText' => __('Every withdrawal has a supporting document.'),
            'matchedTitle' => __('Matched spend'),
            'exemptions' => $client['exemptions'],
            'exemptionTotals' => $spendExemptions,
        ])
        @include('reports.auditor.money-card', [
            'kind' => 'income',
            'title' => __('Income and supporting documents'),
            'intro' => __('Every line of a deposit needs a document too (a remittance advice, a donation record, an invoice raised), found the same way as for spend. Suggestions are documents within :days days of the payment that contain the amount.', ['days' => $tolerance]),
            'rows' => $income,
            'counterpartyLabel' => __('From'),
            'allMatchedText' => __('Every deposit has a supporting document.'),
            'matchedTitle' => __('Matched income'),
            'exemptions' => $client['exemptions'],
            'exemptionTotals' => $incomeExemptions,
        ])
        @endunless
    @endif
@stop
