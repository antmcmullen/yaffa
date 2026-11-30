{{-- Spend or income and its supporting documents:
     $kind ('spend'|'income'), $title, $intro, $rows, $showMatched, $counterpartyLabel, $allMatchedText,
     $matchedTitle, $currencyJson, $exemptions (the client's rules), $exemptionTotals --}}
@php
    // To check: nothing matched, or only some of the lines. Exempt rows need no document.
    $toCheck = collect($rows)->whereNotIn('status', ['matched', 'exempt']);
    $matchedRows = collect($rows)->where('status', 'matched');
    $exemptRows = collect($rows)->where('status', 'exempt');
@endphp
<div class="card mb-3" id="auditor-{{ $kind }}">
    <div class="card-header">
        <div class="card-title">{{ $title }}</div>
    </div>
    <div class="card-body">
        <p class="text-muted small">{{ $intro }}</p>

        @if ($toCheck->isEmpty())
            <div class="text-success mb-3" dusk="auditor-{{ $kind }}-all-matched">
                <i class="fa fa-check"></i>
                {{ $allMatchedText }}
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-striped table-bordered table-sm align-middle" dusk="table-auditor-{{ $kind }}-unmatched">
                    <thead>
                        <tr>
                            <th>{{ __('Date') }}</th>
                            <th class="text-end">{{ __('Amount') }}</th>
                            <th>{{ $counterpartyLabel }}</th>
                            <th>{{ __('Lines and documents') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($toCheck as $row)
                            @include('reports.auditor.spend-row', ['row' => $row, 'currencyJson' => $currencyJson, 'exemptions' => $exemptions])
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($exemptionTotals !== [])
            <details class="mt-3" dusk="auditor-{{ $kind }}-exempt">
                <summary>
                    {{ trans_choice(':count transaction needs no document|:count transactions need no document', $exemptRows->count(), ['count' => $exemptRows->count()]) }}
                </summary>
                <p class="text-muted small mt-2 mb-1">
                    {{ __('Check that these totals are what you expect: they are not checked against any document. Lines of other transactions can be exempt too.') }}
                </p>
                <table class="table table-sm table-bordered align-middle w-auto">
                    <thead>
                        <tr>
                            <th>{{ __('No document needed for') }}</th>
                            <th>{{ __('Reason') }}</th>
                            <th class="text-center">{{ __('Transactions') }}</th>
                            <th class="text-end">{{ __('Total') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($exemptionTotals as $index => $total)
                            <tr data-exemption="{{ $index }}">
                                <td>
                                    {{ $exemptions[$index]['match'] === 'payee' ? __('Payee') : __('Category') }}:
                                    {{ $exemptions[$index]['label'] }}
                                </td>
                                <td class="small">{{ $exemptions[$index]['note'] ?: '–' }}</td>
                                <td class="text-center">{{ $total['transactions'] }}</td>
                                <td class="text-end">
                                    <span data-money-amount="{{ $total['amount'] }}" data-money-currency="{{ $currencyJson }}">{{ $total['amount'] }}</span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($exemptRows->isNotEmpty())
                    <div class="table-responsive">
                        <table class="table table-striped table-bordered table-sm align-middle" dusk="table-auditor-{{ $kind }}-exempt">
                            <thead>
                                <tr>
                                    <th>{{ __('Date') }}</th>
                                    <th class="text-end">{{ __('Amount') }}</th>
                                    <th>{{ $counterpartyLabel }}</th>
                                    <th>{{ __('Lines and documents') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($exemptRows as $row)
                                    @include('reports.auditor.spend-row', ['row' => $row, 'currencyJson' => $currencyJson, 'exemptions' => $exemptions])
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </details>
        @endif

        @if ($showMatched && $matchedRows->isNotEmpty())
            <h6 class="mt-3">{{ $matchedTitle }}</h6>
            <div class="table-responsive">
                <table class="table table-striped table-bordered table-sm align-middle" dusk="table-auditor-{{ $kind }}-matched">
                    <thead>
                        <tr>
                            <th>{{ __('Date') }}</th>
                            <th class="text-end">{{ __('Amount') }}</th>
                            <th>{{ $counterpartyLabel }}</th>
                            <th>{{ __('Lines and documents') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($matchedRows as $row)
                            @include('reports.auditor.spend-row', ['row' => $row, 'currencyJson' => $currencyJson, 'exemptions' => $exemptions])
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
