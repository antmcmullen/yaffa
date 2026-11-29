<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Auditor\AuditorService;
use App\Services\Auditor\PaperlessSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * The auditor's Paperless write-back, run on the queue because it can take minutes: it rebuilds the
 * spend matches over all dates and, when applying, sends one bulk edit per distinct field value.
 *
 * Modes:
 * - preview: plan only, and store the changes for the sync page (writes nothing to Paperless);
 * - apply: plan from fresh data and write it;
 * - documents: plan and write only the given documents (after a link or unlink).
 *
 * preview and apply report their state through PaperlessSyncService::status(); documents runs quietly.
 * Runs on its own queue (config auditor.queue), so a worker without this code never picks it up.
 */
class SyncAuditorPaperless implements ShouldQueue
{
    use Queueable;

    public const MODE_PREVIEW = 'preview';

    public const MODE_APPLY = 'apply';

    public const MODE_DOCUMENTS = 'documents';

    public int $tries = 1;

    public int $timeout = 1800;

    /**
     * @param  list<int>  $documentIds  for MODE_DOCUMENTS
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $mode,
        public readonly array $documentIds = [],
    ) {
        $this->onQueue((string) config('auditor.queue', 'auditor'));
    }

    public function handle(AuditorService $auditorService, PaperlessSyncService $syncService): void
    {
        $user = User::query()->find($this->userId);
        $client = $user ? $auditorService->clientFor($user) : null;
        if ($client === null) {
            return;
        }

        if ($this->mode === self::MODE_DOCUMENTS) {
            $data = $auditorService->paperlessData($client);
            $syncService->apply($client, $data, $syncService->plan($user, $client, $data, $this->documentIds));

            return;
        }

        $syncService->setStatus($this->userId, ['mode' => $this->mode, 'state' => 'running', 'step' => 'reading']);

        $data = $auditorService->paperlessData($client, refresh: true);
        $changes = $syncService->plan($user, $client, $data);
        $inboxVisible = $syncService->inboxTagIds($data) !== [];

        if ($this->mode === self::MODE_PREVIEW) {
            $syncService->setStatus($this->userId, [
                'mode' => $this->mode,
                'state' => 'ready',
                'changes' => $changes,
                'inbox_visible' => $inboxVisible,
                'prepared_at' => now()->toDateTimeString(),
            ]);

            return;
        }

        $count = $syncService->apply($client, $data, $changes, function (int $done, int $total) {
            app(PaperlessSyncService::class)->setStatus($this->userId, [
                'mode' => $this->mode,
                'state' => 'running',
                'step' => 'writing',
                'done' => $done,
                'total' => $total,
            ]);
        });

        $syncService->setStatus($this->userId, [
            'mode' => $this->mode,
            'state' => 'done',
            'count' => $count,
            'inbox_visible' => $inboxVisible,
            'finished_at' => now()->toDateTimeString(),
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        if ($this->mode === self::MODE_DOCUMENTS) {
            return;
        }

        app(PaperlessSyncService::class)->setStatus($this->userId, [
            'mode' => $this->mode,
            'state' => 'failed',
            'error' => $exception?->getMessage() ?? 'Unknown error',
        ]);
    }
}
