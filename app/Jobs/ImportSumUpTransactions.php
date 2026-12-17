<?php

namespace App\Jobs;

use App\Models\SumUpConnection;
use App\Services\SumUp\SumUpException;
use App\Services\SumUp\SumUpImportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Runs one user's SumUp import in the background (the "Import now" button). The outcome is stored on
 * the connection (last_run_summary / last_error) for the settings page to show.
 */
#[Tries(1)]
#[Timeout(900)]
class ImportSumUpTransactions implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(public int $connectionId)
    {
    }

    public function handle(SumUpImportService $importService): void
    {
        $connection = SumUpConnection::find($this->connectionId);
        if ($connection === null || ! $connection->enabled) {
            return;
        }

        try {
            $importService->run($connection);
        } catch (SumUpException) {
            // Already stored on the connection as last_error.
        }
    }
}
