{{-- A folded document-id form to link one more document to a transaction ($itemId null) or one line of it that
     already has one, e.g. an invoice and its rebate: $transactionId, $itemId, $label --}}
<details class="mb-1">
    <summary class="text-muted">{{ $label }}</summary>
    <div class="mt-1">
        @include('reports.auditor.link-forms', ['transactionId' => $transactionId, 'itemId' => $itemId, 'suggestions' => []])
    </div>
</details>
