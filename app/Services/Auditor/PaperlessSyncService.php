<?php

namespace App\Services\Auditor;

use App\Models\User;
use App\Services\Paperless\PaperlessException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Writes the auditor's spend matches back to Paperless NGX:
 *
 * - the client's "YAFFA Transactions" text custom field holds the ids of every YAFFA withdrawal or
 *   deposit a document supports, comma-separated and sorted ("56400,58116"); it is removed again from a
 *   document that no longer supports any;
 * - a document that supports at least one withdrawal or deposit loses the Inbox tag(s) visible to the token;
 * - so does a bank statement of an audited account that is matched to a balance checkpoint (its
 *   month has a checkpoint, and its closing balance, when set, equals one). Its YAFFA field is left
 *   alone, and a matched statement filed in another storage path only loses the Inbox tag.
 *
 * A statements-only audit does not know which documents support which transactions, so it only does the
 * last part and leaves every YAFFA field as it is.
 *
 * Nothing else on a document is changed. plan() only reads; apply() writes with bulk edits.
 */
class PaperlessSyncService
{
    /** Paperless' limit for a "string" custom field value. */
    public const MAX_VALUE_LENGTH = 128;

    private const STATUS_TTL_HOURS = 24;

    public function __construct(private readonly AuditorService $auditorService)
    {
    }

    /**
     * The id of the client's YAFFA ids custom field, or null when it does not exist in Paperless.
     *
     * @param  array<string, mixed>  $client
     * @param  array<string, mixed>  $data
     */
    public function fieldId(array $client, array $data): ?int
    {
        $name = (string) ($client['yaffa_ids_field_name'] ?? '');
        foreach ($data['fields'] as $id => $field) {
            if ($name !== '' && strcasecmp($field['name'], $name) === 0) {
                return (int) $id;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $client
     * @param  array<string, mixed>  $data
     */
    private function requiredFieldId(array $client, array $data): int
    {
        return $this->fieldId($client, $data)
            ?? throw new PaperlessException("The Paperless custom field \"{$client['yaffa_ids_field_name']}\" does not exist.");
    }

    /**
     * Ids of the Inbox tags the token can see.
     *
     * @param  array<string, mixed>  $data
     * @return list<int>
     */
    public function inboxTagIds(array $data): array
    {
        $ids = [];
        foreach ($data['tags'] ?? [] as $id => $tag) {
            if ($tag['is_inbox_tag']) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * The transaction ids each document supports, over all of the user's spend and income.
     *
     * @param  array<string, mixed>  $client
     * @param  array<string, mixed>  $data
     * @return array<int, list<int>> document id => sorted transaction ids
     */
    public function supportedTransactions(User $user, array $client, array $data): array
    {
        $from = Carbon::create(1900);
        $to = now()->addYears(10);
        $rows = [
            ...$this->auditorService->spendChecks($user, $client, $data, $from, $to),
            ...$this->auditorService->incomeChecks($user, $client, $data, $from, $to),
        ];

        $byDocument = [];
        foreach ($rows as $row) {
            $documents = $row['documents'];
            foreach ($row['items'] as $item) {
                $documents = [...$documents, ...$item['documents']];
            }
            foreach ($documents as $document) {
                $byDocument[$document['id']][$row['id']] = true;
            }
        }

        $result = [];
        foreach ($byDocument as $documentId => $transactionIds) {
            $ids = array_keys($transactionIds);
            sort($ids);
            $result[$documentId] = $ids;
        }

        return $result;
    }

    /**
     * Ids of the audited accounts' bank statements that are matched to a balance checkpoint, over all dates.
     *
     * @param  array<string, mixed>  $client
     * @param  array<string, mixed>  $data
     * @return array<int, true>
     */
    public function matchedStatementIds(User $user, array $client, array $data): array
    {
        $rows = $this->auditorService->statementChecks($user, $client, $data, Carbon::create(2000), now()->addMonth());

        $matched = [];
        foreach ($rows as $row) {
            if (in_array($row['status'], ['ok', 'misfiled'], true)) {
                foreach ($row['statements'] as $statement) {
                    $matched[$statement['id']] = true;
                }
            }
        }

        return $matched;
    }

    /**
     * The changes a sync would make, one entry per document that needs any.
     *
     * @param  array<string, mixed>  $client
     * @param  array<string, mixed>  $data
     * @param  list<int>|null  $onlyDocumentIds  limit the plan to these documents
     * @return list<array{id: int, title: string, url: string, current: string|null, desired: string|null, remove_inbox: list<int>, too_long: bool, matched_statement: bool}>
     */
    public function plan(User $user, array $client, array $data, ?array $onlyDocumentIds = null): array
    {
        $statementsOnly = $client['statements_only'];
        $fieldId = $statementsOnly ? null : $this->requiredFieldId($client, $data);
        $inboxTags = $this->inboxTagIds($data);
        $supported = $statementsOnly ? [] : $this->supportedTransactions($user, $client, $data);
        $matchedStatements = $this->matchedStatementIds($user, $client, $data);

        // The storage path's documents, plus matched statements filed elsewhere.
        $documents = [];
        foreach ($data['documents'] as $document) {
            $documents[$document['id']] = $document;
        }
        foreach ($data['statements'] as $document) {
            if (isset($matchedStatements[$document['id']])) {
                $documents[$document['id']] ??= $document;
            }
        }

        $changes = [];
        foreach ($documents as $document) {
            if ($onlyDocumentIds !== null && ! in_array($document['id'], $onlyDocumentIds, true)) {
                continue;
            }

            $current = $fieldId === null ? null : ($document['custom_fields'][$fieldId] ?? null);
            $current = $current === null || $current === '' ? null : (string) $current;
            $isStatement = isset($matchedStatements[$document['id']]);
            $inStoragePath = $document['storage_path'] === $client['storage_path_id'];

            // Outside the storage path, or in a statements-only audit, only the Inbox tag of a matched
            // statement is touched.
            $desired = $statementsOnly || ! $inStoragePath
                ? $current
                : (isset($supported[$document['id']]) ? implode(',', $supported[$document['id']]) : null);
            $removeInbox = isset($supported[$document['id']]) || $isStatement
                ? array_values(array_intersect($inboxTags, $document['tags'] ?? []))
                : [];

            if ($current === $desired && $removeInbox === []) {
                continue;
            }

            $changes[] = [
                'id' => $document['id'],
                'title' => $document['title'],
                'url' => $this->auditorService->documentUrl($document['id']),
                'current' => $current,
                'desired' => $desired,
                'remove_inbox' => $removeInbox,
                'too_long' => $desired !== null && $desired !== $current && mb_strlen($desired) > self::MAX_VALUE_LENGTH,
                'matched_statement' => $isStatement,
            ];
        }

        return $changes;
    }

    /**
     * Apply planned changes with as few bulk edits as possible. Changes whose value is too long for
     * the field are skipped. Returns the number of documents changed.
     *
     * @param  array<string, mixed>  $client
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $changes  from plan()
     * @param  (callable(int $done, int $total): void)|null  $progress  called after each bulk edit
     */
    public function apply(array $client, array $data, array $changes, ?callable $progress = null): int
    {
        $fieldId = $client['statements_only'] ? null : $this->requiredFieldId($client, $data);
        $paperless = $this->auditorService->paperlessClient($client);

        $setByValue = [];
        $remove = [];
        $removeTags = [];
        $changed = [];
        foreach ($changes as $change) {
            if ($change['too_long']) {
                continue;
            }
            if ($change['current'] !== $change['desired']) {
                if ($change['desired'] === null) {
                    $remove[] = $change['id'];
                } else {
                    $setByValue[$change['desired']][] = $change['id'];
                }
            }
            foreach ($change['remove_inbox'] as $tagId) {
                $removeTags[$tagId][] = $change['id'];
            }
            $changed[$change['id']] = true;
        }

        $total = count($setByValue) + ($remove === [] ? 0 : 1) + count($removeTags);
        $done = 0;
        $step = function () use (&$done, $total, $progress): void {
            $done++;
            if ($progress !== null) {
                $progress($done, $total);
            }
        };

        try {
            foreach ($setByValue as $value => $documentIds) {
                $paperless->bulkEdit($documentIds, 'modify_custom_fields', [
                    'add_custom_fields' => [(string) $fieldId => (string) $value],
                    'remove_custom_fields' => [],
                ]);
                $step();
            }
            if ($remove !== []) {
                $paperless->bulkEdit($remove, 'modify_custom_fields', [
                    'add_custom_fields' => (object) [],
                    'remove_custom_fields' => [$fieldId],
                ]);
                $step();
            }
            foreach ($removeTags as $tagId => $documentIds) {
                $paperless->bulkEdit($documentIds, 'remove_tag', ['tag' => $tagId]);
                $step();
            }
        } finally {
            // Whatever was written, the cached copy is now out of date.
            $this->auditorService->forgetPaperlessData($client);
        }

        return count($changed);
    }

    /**
     * The user's latest sync job status (see SyncAuditorPaperless), or null.
     *
     * @return array<string, mixed>|null
     */
    public function status(int $userId): ?array
    {
        $status = Cache::get($this->statusKey($userId));

        return is_array($status) ? $status : null;
    }

    /**
     * @param  array<string, mixed>  $status
     */
    public function setStatus(int $userId, array $status): void
    {
        Cache::put($this->statusKey($userId), [...$status, 'updated_at' => now()->toDateTimeString()], now()->addHours(self::STATUS_TTL_HOURS));
    }

    private function statusKey(int $userId): string
    {
        return "auditor.sync.status.{$userId}";
    }
}
