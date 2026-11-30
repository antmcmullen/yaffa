{{-- Documents supporting a transaction or one line of it: $documents --}}
@foreach ($documents as $document)
    <div class="d-flex flex-wrap align-items-center gap-1 mb-1">
        <i class="fa fa-file-lines text-muted"></i>
        <a href="{{ $document['url'] }}" target="_blank" rel="noopener">{{ $document['title'] ?? '#' . $document['id'] }}</a>
        <span class="badge text-bg-light">{{ $document['via'] === 'link' ? __('Linked') : __('Reference') }}</span>
        @if ($document['late_claim_date'])
            <span class="text-muted">{{ __('Late claim') }} <span data-date="{{ $document['late_claim_date'] }}">{{ $document['late_claim_date'] }}</span></span>
        @endif
        @if ($document['link_id'])
            <form method="POST" action="{{ route('reports.auditor.links.destroy', $document['link_id']) }}">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-sm btn-outline-danger py-0" title="{{ __('Unlink') }}">
                    <i class="fa fa-link-slash"></i>
                </button>
            </form>
        @endif
    </div>
@endforeach
