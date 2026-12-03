@extends('template.layouts.page')

@section('title_postfix', __('Sync to Paperless'))

@section('content_container_classes', 'container-fluid')

@section('content_header', __('Sync to Paperless') . ' – ' . $client['name'])

@php
    $state = $status['state'] ?? null;
    $inProgress = in_array($state, ['queued', 'running'], true);
@endphp

@section('content')
    <div class="card mb-3">
        <div class="card-body">
            <p class="mb-2">
                @if ($client['statements_only'])
                    {{ __('Bank statements matched to a balance checkpoint (a checkpoint in the same month, with the same closing balance when the statement has one) lose their Inbox tag. Nothing else on the documents is changed.') }}
                @else
                    {{ __('Every Paperless document that supports a YAFFA withdrawal or deposit gets the transaction ids in its ":field" field and loses its Inbox tag. A document that no longer supports any transaction has the field removed. Nothing else on the documents is changed.', ['field' => $client['yaffa_ids_field_name']]) }}
                    {{ __('Bank statements matched to a balance checkpoint (a checkpoint in the same month, with the same closing balance when the statement has one) lose their Inbox tag too.') }}
                @endif
            </p>
            <p class="text-muted small mb-0">
                @if ($client['statements_only'])
                    {{ __('This runs in the background on the ":queue" queue, so a queue worker must be listening to it.', ['queue' => $queue]) }}
                @else
                    {{ __('This runs in the background on the ":queue" queue, so a queue worker must be listening to it. Linking or unlinking a document on the auditor page queues an update of that document.', ['queue' => $queue]) }}
                @endif
            </p>
        </div>
    </div>

    @if ($inProgress)
        <div class="alert alert-info d-flex align-items-center gap-2" dusk="auditor-sync-in-progress" data-state="{{ $state }}">
            <i class="fa fa-spinner fa-spin"></i>
            <div>
                @if ($state === 'queued')
                    {{ ($status['mode'] ?? '') === 'apply' ? __('The Paperless update is waiting for a queue worker.') : __('The preview is waiting for a queue worker.') }}
                @elseif (($status['step'] ?? '') === 'writing')
                    {{ __('Updating Paperless: :done of :total changes sent.', ['done' => $status['done'] ?? 0, 'total' => $status['total'] ?? 0]) }}
                @else
                    {{ __('Reading Paperless and matching documents to spend…') }}
                @endif
                <div class="small text-muted">{{ __('This page refreshes by itself.') }}</div>
            </div>
        </div>
        <script>
            setTimeout(() => window.location.reload(), 5000);
        </script>
    @elseif ($state === 'failed')
        <div class="alert alert-danger" dusk="auditor-sync-error">
            <i class="fa fa-triangle-exclamation"></i>
            {{ ($status['mode'] ?? '') === 'apply' ? __('Paperless could not be updated: :error', ['error' => $status['error'] ?? '']) : __('Paperless could not be read.') . ' ' . ($status['error'] ?? '') }}
        </div>
    @elseif ($state === 'done')
        <div class="alert alert-success" dusk="auditor-sync-done">
            <i class="fa fa-check"></i>
            {{ trans_choice(':count Paperless document updated|:count Paperless documents updated', $status['count'] ?? 0, ['count' => $status['count'] ?? 0]) }}
            <span class="text-muted small">({{ $status['finished_at'] ?? '' }})</span>
        </div>
    @endif

    @if (in_array($state, ['ready', 'done'], true) && ! ($status['inbox_visible'] ?? false))
        <div class="alert alert-warning" dusk="auditor-sync-no-inbox">
            <i class="fa fa-triangle-exclamation"></i>
            {{ __('The Paperless token cannot see an Inbox tag, so no Inbox tags will be removed. Give the Paperless user view and change permission on the Inbox tag, then reload this page.') }}
        </div>
    @endif

    @if ($state === 'ready')
        @php
            $changes = collect($status['changes'] ?? []);
            $tooLong = $changes->where('too_long', true);
        @endphp

        @if ($changes->isEmpty())
            <div class="alert alert-success" dusk="auditor-sync-nothing">
                <i class="fa fa-check"></i>
                {{ __('Paperless is up to date.') }}
            </div>
        @else
            <div class="card mb-3">
                <div class="card-header d-flex flex-wrap gap-2 justify-content-between align-items-center">
                    <div class="card-title">
                        {{ trans_choice(':count document to update|:count documents to update', $changes->count() - $tooLong->count(), ['count' => $changes->count() - $tooLong->count()]) }}
                        <span class="text-muted small">{{ __('Preview from :time', ['time' => $status['prepared_at'] ?? '']) }}</span>
                    </div>
                    <form method="POST" action="{{ route('reports.auditor.sync.apply') }}">
                        @csrf
                        <button type="submit" class="btn btn-primary" dusk="button-auditor-sync-apply">
                            <i class="fa fa-cloud-arrow-up"></i>
                            {{ __('Update Paperless') }}
                        </button>
                    </form>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-striped table-bordered table-sm align-middle" dusk="table-auditor-sync">
                            <thead>
                                <tr>
                                    <th>{{ __('Document') }}</th>
                                    <th>{{ __('YAFFA Transactions now') }}</th>
                                    <th>{{ __('YAFFA Transactions after') }}</th>
                                    <th class="text-center">{{ __('Remove Inbox tag') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($changes as $change)
                                    <tr data-document-id="{{ $change['id'] }}" @class(['table-danger' => $change['too_long']])>
                                        <td>
                                            <a href="{{ $change['url'] }}" target="_blank" rel="noopener">{{ $change['title'] }}</a>
                                            <span class="text-muted small">#{{ $change['id'] }}</span>
                                            @if ($change['matched_statement'] ?? false)
                                                <div><span class="badge text-bg-info">{{ __('Bank statement matched to a checkpoint') }}</span></div>
                                            @endif
                                        </td>
                                        <td class="text-muted">{{ $change['current'] ?? '–' }}</td>
                                        <td>
                                            @if ($change['desired'] === $change['current'])
                                                <span class="text-muted">{{ __('Unchanged') }}</span>
                                            @elseif ($change['desired'] === null)
                                                <span class="text-danger">{{ __('Field removed') }}</span>
                                            @else
                                                {{ $change['desired'] }}
                                            @endif
                                            @if ($change['too_long'])
                                                <div class="small text-danger">
                                                    {{ __('Longer than :max characters, so it will be skipped.', ['max' => \App\Services\Auditor\PaperlessSyncService::MAX_VALUE_LENGTH]) }}
                                                </div>
                                            @endif
                                        </td>
                                        <td class="text-center">
                                            @if ($change['remove_inbox'] !== [])
                                                <i class="fa fa-check text-success"></i>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif
    @endif

    <div class="d-flex gap-2">
        <a href="{{ route('reports.auditor') }}" class="btn btn-outline-secondary">{{ __('Back to the auditor') }}</a>
        @unless ($inProgress)
            <form method="POST" action="{{ route('reports.auditor.sync.prepare') }}">
                @csrf
                <button type="submit" class="btn btn-outline-primary" dusk="button-auditor-sync-prepare">
                    <i class="fa fa-rotate"></i>
                    {{ __('Prepare a new preview') }}
                </button>
            </form>
        @endunless
    </div>
@stop
