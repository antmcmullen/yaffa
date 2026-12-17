<?php

namespace App\Console\Commands;

use App\Models\SumUpConnection;
use App\Services\SumUp\SumUpException;
use App\Services\SumUp\SumUpImportService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:sumup:import {--user= : Only this user\'s connection} {--dry-run : Fetch from SumUp and list what would be recorded, without writing anything}')]
#[Description('Import SumUp card sales, refunds and daily fees for every enabled SumUp connection.')]
class ImportSumUp extends Command
{
    public function handle(SumUpImportService $importService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $connections = SumUpConnection::query()
            ->when($this->option('user'), fn ($query, $userId) => $query->where('user_id', (int) $userId))
            ->when(! $this->option('user'), fn ($query) => $query->where('enabled', true))
            ->get();

        if ($connections->isEmpty()) {
            $this->info('No SumUp connection to import.');

            return self::SUCCESS;
        }

        $failed = false;
        foreach ($connections as $connection) {
            if (! $connection->enabled && ! $dryRun) {
                $this->warn("User {$connection->user_id}: the SumUp import is turned off; only --dry-run works.");
                $failed = true;

                continue;
            }

            try {
                $summary = $importService->run($connection, $dryRun);
            } catch (SumUpException $exception) {
                $this->error("User {$connection->user_id}: {$exception->getMessage()}");
                $failed = true;

                continue;
            }

            $this->report($connection, $summary, $dryRun);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function report(SumUpConnection $connection, array $summary, bool $dryRun): void
    {
        $this->info(sprintf(
            'User %d, %s to %s%s: %d sales (%s), %d refunds (%s), %d fee entries (%s).',
            $connection->user_id,
            $summary['from'],
            $summary['until'],
            $dryRun ? ' [dry run, nothing written]' : '',
            $summary['sales'],
            $summary['sales_total'],
            $summary['refunds'],
            $summary['refunds_total'],
            $summary['fees'],
            $summary['fees_total'],
        ));
        $this->line(sprintf(
            'Default category used: %d. Skipped: %d cash, %d failed or cancelled, %d other currency. Waiting (pending or no fee yet): %d.',
            $summary['uncategorised'],
            $summary['skipped_cash'],
            $summary['skipped_failed'],
            $summary['skipped_currency'],
            $summary['waiting'],
        ));

        if ($dryRun && $summary['entries'] !== []) {
            $this->table(
                ['Date', 'Kind', 'Amount', 'Fee', 'Categories', 'Comment'],
                array_map(fn (array $entry) => [
                    $entry['date'],
                    $entry['kind'],
                    $entry['amount'],
                    $entry['fee'],
                    implode(', ', array_map(fn (array $item) => $item['category_id'] . '=' . $item['amount'], $entry['items'])),
                    $entry['comment'],
                ], $summary['entries']),
            );
        }
    }
}
