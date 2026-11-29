{{-- Suggested documents and a document-id form, for a transaction ($itemId null) or one line of it:
     $transactionId, $itemId, $suggestions --}}
@foreach ($suggestions as $suggestion)
    <form method="POST" action="{{ route('reports.auditor.links.store') }}" class="d-flex flex-wrap align-items-center gap-1 mb-1">
        @csrf
        <input type="hidden" name="transaction_id" value="{{ $transactionId }}">
        @if ($itemId)
            <input type="hidden" name="transaction_item_id" value="{{ $itemId }}">
        @endif
        <input type="hidden" name="paperless_document_id" value="{{ $suggestion['id'] }}">
        <i class="fa fa-lightbulb text-warning" title="{{ __('Suggested documents') }}"></i>
        <a href="{{ $suggestion['url'] }}" target="_blank" rel="noopener">{{ $suggestion['title'] }}</a>
        <span class="text-muted" data-date="{{ $suggestion['date'] }}">{{ $suggestion['date'] }}</span>
        @if ($suggestion['late_claim_date'])
            <span class="text-muted">({{ __('Late claim') }} <span data-date="{{ $suggestion['late_claim_date'] }}">{{ $suggestion['late_claim_date'] }}</span>)</span>
        @endif
        <button type="submit" class="btn btn-sm btn-outline-success py-0" title="{{ __('Link this document') }}">
            <i class="fa fa-link"></i>
        </button>
    </form>
@endforeach
<form method="POST" action="{{ route('reports.auditor.links.store') }}" class="d-flex gap-1">
    @csrf
    <input type="hidden" name="transaction_id" value="{{ $transactionId }}">
    @if ($itemId)
        <input type="hidden" name="transaction_item_id" value="{{ $itemId }}">
    @endif
    <input type="number" name="paperless_document_id" min="1" class="form-control form-control-sm" style="width: 7em"
        placeholder="{{ __('Document ID') }}" aria-label="{{ __('Paperless document ID') }}" required>
    <button type="submit" class="btn btn-sm btn-outline-primary" title="{{ $itemId ? __('Link to this line') : __('Link to the whole transaction') }}">
        <i class="fa fa-link"></i>
    </button>
</form>
