{{-- One withdrawal or deposit on the auditor page: $row, $currencyJson, $exemptions --}}
@php
    $multiLine = count($row['items']) > 1;
    $statusBadge = [
        'matched' => ['success', __('Matched')],
        'partial' => ['warning', __('Some lines missing')],
        'unmatched' => ['danger', __('No document')],
        'exempt' => ['secondary', __('No document needed')],
    ][$row['status']];
    $exemptionText = fn (?int $index) => $index === null ? '' : ($exemptions[$index]['note'] ?: $exemptions[$index]['label']);
@endphp
<tr data-transaction-id="{{ $row['id'] }}" data-status="{{ $row['status'] }}">
    <td class="text-nowrap">
        <a href="{{ route('transaction.open', ['transaction' => $row['id'], 'action' => 'show']) }}" data-date="{{ $row['date'] }}">{{ $row['date'] }}</a>
        <div><span class="badge text-bg-{{ $statusBadge[0] }}">{{ $statusBadge[1] }}</span></div>
    </td>
    <td class="text-end text-nowrap">
        <span data-money-amount="{{ $row['amount'] }}" data-money-currency="{{ $currencyJson }}">{{ $row['amount'] }}</span>
    </td>
    <td>
        {{ $row['payee'] ?? '–' }}
        <div class="small text-muted">{{ $row['account'] }}</div>
    </td>
    <td class="small">
        @if ($row['comment'])
            <div class="mb-1">{{ $row['comment'] }}</div>
        @endif

        {{-- Documents for the whole transaction --}}
        @include('reports.auditor.documents', ['documents' => $row['documents']])

        @if ($multiLine)
            <table class="table table-sm table-borderless mb-1">
                <tbody>
                    @foreach ($row['items'] as $item)
                        <tr data-item-id="{{ $item['id'] }}" class="border-top">
                            <td class="text-end text-nowrap" style="width: 1%">
                                <span data-money-amount="{{ $item['amount'] }}" data-money-currency="{{ $currencyJson }}">{{ $item['amount'] }}</span>
                            </td>
                            <td>
                                <div class="text-muted">
                                    {{ $item['category'] }}@if ($item['comment']) – {{ $item['comment'] }}@endif
                                </div>
                                @if ($item['covered_by'] === 'item')
                                    @include('reports.auditor.documents', ['documents' => $item['documents']])
                                    @include('reports.auditor.another-document', ['transactionId' => $row['id'], 'itemId' => $item['id'], 'label' => __('Add another document')])
                                @elseif ($item['covered_by'] === 'exempt')
                                    <span class="text-muted"><i class="fa fa-ban"></i> {{ __('No document needed') }}: {{ $exemptionText($item['exemption']) }}</span>
                                @elseif ($item['covered_by'] === 'transaction')
                                    <span class="text-success"><i class="fa fa-check"></i> {{ __('Covered by the transaction\'s document') }}</span>
                                @else
                                    <div class="text-danger mb-1"><i class="fa fa-triangle-exclamation"></i> {{ __('No document for this line') }}</div>
                                    @include('reports.auditor.link-forms', ['transactionId' => $row['id'], 'itemId' => $item['id'], 'suggestions' => $item['suggestions']])
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @else
            @foreach ($row['items'] as $item)
                <div class="text-muted">
                    {{ $item['category'] }}@if ($item['comment']) – {{ $item['comment'] }}@endif
                </div>
                @include('reports.auditor.documents', ['documents' => $item['documents']])
                @if ($item['covered_by'] === 'exempt')
                    <div class="text-muted"><i class="fa fa-ban"></i> {{ __('No document needed') }}: {{ $exemptionText($item['exemption']) }}</div>
                @endif
            @endforeach
            @if ($row['items'] === [] && $row['status'] === 'exempt')
                <div class="text-muted"><i class="fa fa-ban"></i> {{ __('No document needed') }}: {{ $exemptionText($row['exemption']) }}</div>
            @endif
        @endif

        @if ($row['status'] === 'unmatched')
            <div class="mt-1">
                @if ($multiLine)
                    <div class="text-muted">{{ __('Or one document for the whole transaction:') }}</div>
                @endif
                @include('reports.auditor.link-forms', ['transactionId' => $row['id'], 'itemId' => null, 'suggestions' => $row['suggestions']])
            </div>
        @elseif (in_array($row['status'], ['matched', 'partial'], true) && (! $multiLine || $row['documents'] !== []))
            {{-- e.g. a cost and its rebate netted into one line: one more document for the whole transaction --}}
            @include('reports.auditor.another-document', [
                'transactionId' => $row['id'],
                'itemId' => null,
                'label' => $multiLine ? __('Add another document for the whole transaction') : __('Add another document'),
            ])
        @endif
    </td>
</tr>
