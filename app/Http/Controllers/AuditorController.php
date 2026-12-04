<?php

namespace App\Http\Controllers;

use App\Enums\CheckpointType;
use App\Http\Requests\AuditorReportRequest;
use App\Http\Requests\StoreAuditorCheckpointRequest;
use App\Http\Requests\StorePaperlessDocumentLinkRequest;
use App\Jobs\SyncAuditorPaperless;
use App\Models\AccountEntity;
use App\Models\PaperlessDocumentLink;
use App\Services\AdvancedReconcileService;
use App\Services\Auditor\AuditorService;
use App\Services\Auditor\PaperlessSyncService;
use App\Services\Paperless\PaperlessException;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Auditor page: the logged-in client's YAFFA records checked against its Paperless NGX documents.
 * Only users configured as a client in config/auditor.php get the page (404 otherwise).
 */
class AuditorController extends Controller implements HasMiddleware
{
    public function __construct(
        private readonly AuditorService $auditorService,
        private readonly PaperlessSyncService $paperlessSyncService,
    ) {
    }

    public static function middleware(): array
    {
        return [
            'auth',
            'verified',
            // Before any Form Request validation runs: the page does not exist for other users.
            function (Request $request, Closure $next) {
                abort_if(app(AuditorService::class)->clientFor($request->user()) === null, 404);

                return $next($request);
            },
        ];
    }

    public function index(AuditorReportRequest $request): View
    {
        /**
         * @get("/reports/auditor")
         * @name("reports.auditor")
         * @middlewares("web", "auth", "verified")
         */
        $client = $this->clientOrAbort($request);
        $user = $request->user();

        $to = $request->validated('to') ? Carbon::parse($request->validated('to')) : now()->startOfDay();
        $from = match (true) {
            (bool) $request->validated('from') => Carbon::parse($request->validated('from')),
            $user->financial_year_start !== null => Carbon::parse($user->financialYear($to)->start),
            default => $to->copy()->subMonths(11)->startOfMonth(),
        };

        $viewData = [
            'client' => $client,
            'from' => $from,
            'to' => $to,
            'financialYears' => $this->auditorService->financialYears($user),
            'showMatched' => $request->boolean('show_matched'),
            'tolerance' => (int) config('auditor.date_tolerance_days', 7),
            'baseCurrency' => $user->baseCurrency(),
            'error' => null,
        ];

        try {
            $data = $this->auditorService->paperlessData($client, $request->boolean('refresh'));
        } catch (PaperlessException $e) {
            report($e);

            return view('reports.auditor', [...$viewData, 'error' => $e->getMessage()]);
        }

        $statements = $this->auditorService->statementChecks($user, $client, $data, $from, $to);
        $viewData = [
            ...$viewData,
            'fetchedAt' => $data['fetched_at'],
            'statements' => $statements,
            'statementYears' => $this->auditorService->statementsByFinancialYear($user, $statements),
        ];
        if ($client['statements_only']) {
            return view('reports.auditor', $viewData);
        }

        $spend = $this->auditorService->spendChecks($user, $client, $data, $from, $to);
        $income = $this->auditorService->incomeChecks($user, $client, $data, $from, $to);

        return view('reports.auditor', [
            ...$viewData,
            'proofs' => $this->auditorService->proofChecks($client, $data, $from, $to),
            'spend' => $spend,
            'income' => $income,
            'spendExemptions' => $this->auditorService->exemptionTotals($spend),
            'incomeExemptions' => $this->auditorService->exemptionTotals($income),
        ]);
    }

    public function storeLink(StorePaperlessDocumentLinkRequest $request): RedirectResponse
    {
        /**
         * @post("/reports/auditor/links")
         * @name("reports.auditor.links.store")
         * @middlewares("web", "auth", "verified")
         */
        $client = $this->clientOrAbort($request);
        // A statements-only audit does not read the documents a transaction could be linked to.
        abort_if($client['statements_only'], 404);
        $documentId = (int) $request->validated('paperless_document_id');

        try {
            $data = $this->auditorService->paperlessData($client);
        } catch (PaperlessException $e) {
            report($e);
            self::addSimpleErrorMessage(__('Paperless could not be reached, so the document was not linked.'));

            return redirect()->back();
        }

        if (! $this->auditorService->isClientDocument($data, $documentId)) {
            throw ValidationException::withMessages([
                'paperless_document_id' => __('Paperless document :id is not in the :name storage path.', [
                    'id' => $documentId,
                    'name' => $client['name'],
                ]),
            ]);
        }

        PaperlessDocumentLink::firstOrCreate([
            'user_id' => $request->user()->id,
            'transaction_id' => (int) $request->validated('transaction_id'),
            'transaction_item_id' => $request->validated('transaction_item_id') ? (int) $request->validated('transaction_item_id') : null,
            'paperless_document_id' => $documentId,
        ]);

        self::addSimpleSuccessMessage(__('Document linked'));
        $this->syncDocument($request, $documentId);

        return redirect()->back();
    }

    public function storeCheckpoint(StoreAuditorCheckpointRequest $request, AdvancedReconcileService $reconcileService): RedirectResponse
    {
        /**
         * @post("/reports/auditor/checkpoints")
         * @name("reports.auditor.checkpoints.store")
         * @middlewares("web", "auth", "verified")
         */
        $client = $this->clientOrAbort($request);
        $user = $request->user();
        $documentId = (int) $request->validated('paperless_document_id');

        try {
            $data = $this->auditorService->paperlessData($client);
        } catch (PaperlessException $e) {
            report($e);
            self::addSimpleErrorMessage(__('Paperless could not be reached, so no checkpoint was added.'));

            return redirect()->back();
        }

        $candidate = $this->auditorService->checkpointFromStatement($user, $client, $data, $documentId);
        if ($candidate === null) {
            throw ValidationException::withMessages([
                'paperless_document_id' => __('Paperless document :id is not a statement of an audited account with a closing balance, or that account already has a checkpoint on its date.', ['id' => $documentId]),
            ]);
        }

        $account = AccountEntity::query()->where('user_id', $user->id)->findOrFail($candidate['account_entity_id']);
        $reconcileService->storeCheckpoint($user, $account, [
            'checkpoint_date' => $candidate['date'],
            'checkpoint_type' => CheckpointType::CASH->value,
            'balance' => $candidate['balance'],
            'note' => __('From Paperless statement :title (#:id)', ['title' => $candidate['title'], 'id' => $documentId]),
            'source' => 'paperless',
            'source_document_id' => (string) $documentId,
        ]);

        self::addSimpleSuccessMessage(__('Checkpoint added for :account on :date', ['account' => $account->name, 'date' => $candidate['date']]));
        // The statement is now matched: its Inbox tag can go.
        $this->syncDocument($request, $documentId);

        return redirect()->back();
    }

    public function destroyLink(Request $request, PaperlessDocumentLink $link): RedirectResponse
    {
        /**
         * @delete("/reports/auditor/links/{link}")
         * @name("reports.auditor.links.destroy")
         * @middlewares("web", "auth", "verified")
         */
        $this->clientOrAbort($request);
        abort_unless($link->user_id === $request->user()->id, 404);

        $link->delete();
        self::addSimpleSuccessMessage(__('Document unlinked'));
        $this->syncDocument($request, $link->paperless_document_id);

        return redirect()->back();
    }

    public function syncPreview(Request $request): View
    {
        /**
         * @get("/reports/auditor/sync")
         * @name("reports.auditor.sync")
         * @middlewares("web", "auth", "verified")
         */
        $client = $this->clientOrAbort($request);
        $status = $this->paperlessSyncService->status($request->user()->id);

        // First visit: start preparing a preview straight away.
        if ($status === null) {
            $status = $this->queueSync($request, SyncAuditorPaperless::MODE_PREVIEW);
        }

        return view('reports.auditor-sync', [
            'client' => $client,
            'status' => $status,
            'queue' => (string) config('auditor.queue', 'auditor'),
        ]);
    }

    public function syncPrepare(Request $request): RedirectResponse
    {
        /**
         * @post("/reports/auditor/sync/prepare")
         * @name("reports.auditor.sync.prepare")
         * @middlewares("web", "auth", "verified")
         */
        $this->clientOrAbort($request);
        $this->queueSync($request, SyncAuditorPaperless::MODE_PREVIEW);

        return redirect()->route('reports.auditor.sync');
    }

    public function syncApply(Request $request): RedirectResponse
    {
        /**
         * @post("/reports/auditor/sync")
         * @name("reports.auditor.sync.apply")
         * @middlewares("web", "auth", "verified")
         */
        $this->clientOrAbort($request);

        // The job plans again from fresh data, so only what is still needed is written.
        $this->queueSync($request, SyncAuditorPaperless::MODE_APPLY);

        return redirect()->route('reports.auditor.sync');
    }

    /**
     * Queue a preview or apply job, unless one is already queued or running for the user.
     *
     * @return array<string, mixed> the status now shown
     */
    private function queueSync(Request $request, string $mode): array
    {
        $userId = $request->user()->id;
        $status = $this->paperlessSyncService->status($userId);
        // A job queued or running in the last 30 minutes is still in progress; an older one was lost
        // (no worker, or the worker was stopped) and is queued again.
        if ($status !== null
            && in_array($status['state'], ['queued', 'running'], true)
            && Carbon::parse($status['updated_at'])->gt(now()->subMinutes(30))) {
            return $status;
        }

        $this->paperlessSyncService->setStatus($userId, ['mode' => $mode, 'state' => 'queued']);
        SyncAuditorPaperless::dispatch($userId, $mode);

        return $this->paperlessSyncService->status($userId) ?? [];
    }

    /**
     * Queue the update of one document's YAFFA ids and Inbox tag in Paperless after a link change.
     */
    private function syncDocument(Request $request, int $documentId): void
    {
        SyncAuditorPaperless::dispatch($request->user()->id, SyncAuditorPaperless::MODE_DOCUMENTS, [$documentId]);
    }

    /**
     * @return array<string, mixed>
     */
    private function clientOrAbort(Request $request): array
    {
        $client = $this->auditorService->clientFor($request->user());
        abort_if($client === null, 404);

        return $client;
    }
}
