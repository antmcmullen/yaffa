<?php

namespace App\Services\Auditor;

use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\AccountBalanceCheckpoint;
use App\Models\AccountEntity;
use App\Models\AuditorSetting;
use App\Models\Category;
use App\Models\PaperlessDocumentLink;
use App\Models\Transaction;
use App\Models\TransactionDetailStandard;
use App\Models\User;
use App\Services\Paperless\PaperlessClient;
use App\Services\Paperless\PaperlessException;
use App\Support\FinancialYear;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Cache;

/**
 * Compares a client's YAFFA records with the documents in its Paperless NGX storage path:
 *
 * - statements: every configured bank account should have, per month, a balance checkpoint in
 *   YAFFA and a bank statement in Paperless (statements found outside the storage path are flagged);
 * - proofs: every artwork proof should have an invoice with the same order number, the same cost centre
 *   and the same date (a gap within the date tolerance is a warning);
 * - spend: every withdrawal should have a supporting document, either confirmed on the page
 *   (PaperlessDocumentLink) or found by a reference number in the transaction comment that is the
 *   document's order number or appears in its title. Unmatched spend gets suggestions: documents
 *   within the date tolerance whose text contains the amount.
 *
 * A user can limit the audit to the statements (AuditorSetting::$statements_only).
 *
 * Each user's Paperless token and mappings are their AuditorSetting (the user's Auditor settings
 * page); the Paperless URL and tolerances are server settings in config/auditor.php.
 */
class AuditorService
{
    public const LEVEL_OK = 'ok';

    public const LEVEL_WARNING = 'warning';

    public const LEVEL_DANGER = 'danger';

    private const MAX_SUGGESTIONS = 3;

    /** How many financial years the page offers as a date range. */
    private const FINANCIAL_YEARS = 5;

    /** How far (days) a statement date and its checkpoint may be apart across a month end. */
    private const STATEMENT_CHECKPOINT_DAYS = 3;

    /**
     * The user's auditor client, built from their AuditorSetting, or null when the auditor is off for
     * them: no Paperless URL on the server, or the setting is disabled, has no token or no storage path
     * (which a statements-only audit can do without).
     *
     * @return array<string, mixed>|null
     */
    public function clientFor(User $user): ?array
    {
        if (! config('auditor.paperless_url')) {
            return null;
        }

        /** @var AuditorSetting|null $setting */
        $setting = $user->relationLoaded('auditorSetting') ? $user->auditorSetting : $user->auditorSetting()->first();
        if ($setting === null || ! $setting->enabled || ! $setting->hasToken()) {
            return null;
        }
        if ($setting->storage_path_id === null && ! $setting->statements_only) {
            return null;
        }

        $accounts = [];
        foreach ($setting->statement_accounts ?? [] as $row) {
            if ($row['label'] !== '') {
                $accounts[(string) $row['label']] = (int) $row['account_entity_id'];
            }
        }

        // "No document needed" rules, with the payee or category name for display.
        $rules = array_values(array_filter(
            $setting->exemptions ?? [],
            fn (array $rule) => in_array($rule['match'] ?? null, ['payee', 'category'], true) && isset($rule['id']),
        ));
        $payeeNames = AccountEntity::query()->where('user_id', $user->id)
            ->whereIn('id', array_column(array_filter($rules, fn ($rule) => $rule['match'] === 'payee'), 'id'))
            ->pluck('name', 'id');
        $categoryNames = Category::query()->where('user_id', $user->id)->with('parent')
            ->whereIn('id', array_column(array_filter($rules, fn ($rule) => $rule['match'] === 'category'), 'id'))
            ->get()
            ->mapWithKeys(fn (Category $category) => [$category->id => $category->full_name]);
        $exemptions = array_map(fn (array $rule) => [
            'match' => $rule['match'],
            'id' => (int) $rule['id'],
            'applies_to' => in_array($rule['applies_to'] ?? null, ['income', 'spend', 'both'], true) ? $rule['applies_to'] : 'both',
            'note' => (string) ($rule['note'] ?? ''),
            'label' => ($rule['match'] === 'payee' ? $payeeNames : $categoryNames)[(int) $rule['id']] ?? '#' . $rule['id'],
        ], $rules);

        return [
            'key' => 'user-' . $user->id,
            'exemptions' => $exemptions,
            'name' => $user->name,
            'token' => $setting->paperless_token,
            'statements_only' => $setting->statements_only,
            'storage_path_id' => $setting->storage_path_id,
            'late_claim_date_field_id' => $setting->late_claim_date_field_id,
            'yaffa_ids_field_name' => $setting->yaffa_ids_field_name ?: AuditorSetting::DEFAULT_YAFFA_IDS_FIELD_NAME,
            'statements' => [
                'document_type_id' => $setting->statement_document_type_id,
                'account_field_id' => $setting->statement_account_field_id,
                'closing_balance_field_id' => $setting->statement_closing_balance_field_id,
                'title_pattern' => $setting->statementTitlePattern(),
                'accounts' => $accounts,
            ],
            'proofs' => [
                'proof_document_type_id' => $setting->proof_document_type_id,
                'invoice_document_type_id' => $setting->invoice_document_type_id,
                'order_field_id' => $setting->order_field_id,
                'cost_centre_field_id' => $setting->cost_centre_field_id,
                'split_cost_centre_labels' => $setting->split_cost_centre_labels ?: AuditorSetting::DEFAULT_SPLIT_COST_CENTRE_LABELS,
            ],
        ];
    }

    /**
     * The client's Paperless documents (cached), ready for the checks.
     *
     * @param  array<string, mixed>  $client
     * @return array{documents: list<array<string, mixed>>, statements: list<array<string, mixed>>, fields: array<int, array<string, mixed>>, tags: array<int, array<string, mixed>>, fetched_at: string}
     */
    public function paperlessData(array $client, bool $refresh = false): array
    {
        $cacheKey = $this->cacheKey($client);
        if ($refresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, now()->addMinutes((int) config('auditor.cache_minutes', 10)), function () use ($client) {
            $paperless = $this->paperlessClient($client);

            $statementType = $client['statements']['document_type_id'] ?? null;
            $warnings = [];

            // A token that may not list custom fields or tags still gets the checks that need neither.
            try {
                $fields = $paperless->customFields();
            } catch (PaperlessException $e) {
                $fields = [];
                $warnings[] = 'fields_unreadable';
            }
            try {
                $tags = $paperless->tags();
            } catch (PaperlessException $e) {
                $tags = [];
                $warnings[] = 'tags_unreadable';
            }

            return [
                'documents' => $client['statements_only']
                    ? []
                    : $paperless->documents(['storage_path__id' => $client['storage_path_id']], withContent: true),
                // Statements are fetched from every storage path, so misfiled ones can be pointed out.
                'statements' => $statementType === null ? [] : $paperless->documents(['document_type__id' => $statementType]),
                'fields' => $fields,
                'tags' => $tags,
                'warnings' => $warnings,
                'fetched_at' => now()->toDateTimeString(),
            ];
        });
    }

    /**
     * Drop the cached Paperless data, e.g. after writing to Paperless.
     *
     * @param  array<string, mixed>  $client
     */
    public function forgetPaperlessData(array $client): void
    {
        Cache::forget($this->cacheKey($client));
    }

    /**
     * @param  array<string, mixed>  $client
     */
    private function cacheKey(array $client): string
    {
        // v3: per-user clients; documents carry their tags; the data includes tags and warnings
        return "auditor.{$client['key']}.paperless.v3";
    }

    /**
     * Whether a document id belongs to the client's storage path (only those can be linked).
     *
     * @param  array<string, mixed>  $data
     */
    public function isClientDocument(array $data, int $documentId): bool
    {
        foreach ($data['documents'] as $document) {
            if ($document['id'] === $documentId) {
                return true;
            }
        }

        return false;
    }

    public function documentUrl(int $documentId): string
    {
        return PaperlessClient::documentUrl((string) config('auditor.paperless_url'), $documentId);
    }

    /**
     * One row per configured account and month: checkpoints, statements and a status.
     *
     * @param  array<string, mixed>  $client
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    public function statementChecks(User $user, array $client, array $data, Carbon $from, Carbon $to): array
    {
        $config = $client['statements'];
        $accountMap = array_map('intval', $config['accounts']);
        if ($accountMap === [] || $config['document_type_id'] === null) {
            return [];
        }
        $months = $this->months($user, $from, $to);

        $accounts = AccountEntity::query()
            ->where('user_id', $user->id)
            ->whereIn('id', array_values($accountMap))
            ->pluck('name', 'id');

        $checkpoints = AccountBalanceCheckpoint::query()
            ->where('user_id', $user->id)
            ->whereIn('account_entity_id', array_values($accountMap))
            ->where('active', true)
            // a few days either side, so a statement can pair with a checkpoint across a month end
            ->whereBetween('checkpoint_date', [
                $from->copy()->startOfMonth()->subDays(self::STATEMENT_CHECKPOINT_DAYS)->toDateString(),
                $to->copy()->endOfMonth()->addDays(self::STATEMENT_CHECKPOINT_DAYS)->toDateString(),
            ])
            ->orderBy('checkpoint_date')
            ->get();

        $checkpointsByKey = [];
        $checkpointsByAccount = [];
        foreach ($checkpoints as $checkpoint) {
            $entry = [
                'id' => $checkpoint->id,
                'date' => $checkpoint->checkpoint_date->toDateString(),
                'balance' => (string) $checkpoint->balance,
            ];
            $checkpointsByKey[$checkpoint->account_entity_id][$checkpoint->checkpoint_date->format('Y-m')][] = $entry;
            $checkpointsByAccount[$checkpoint->account_entity_id][] = $entry;
        }

        $statementsByKey = [];
        foreach ($data['statements'] as $document) {
            [$label, $date] = $this->statementAccountAndDate($document, $config, $data['fields']);
            if ($label === null || $date === null || ! isset($accountMap[$label])) {
                continue;
            }

            $closingBalance = $this->parseAmount($document['custom_fields'][$config['closing_balance_field_id'] ?? 0] ?? null);
            $statementsByKey[$accountMap[$label]][mb_substr($date, 0, 7)][] = [
                'id' => $document['id'],
                'title' => $document['title'],
                'date' => $date,
                'url' => $this->documentUrl($document['id']),
                'misfiled' => $client['storage_path_id'] !== null && $document['storage_path'] !== $client['storage_path_id'],
                'closing_balance' => $closingBalance,
            ];
        }

        $rows = [];
        foreach ($accountMap as $label => $accountId) {
            foreach ($months as $month) {
                $monthCheckpoints = $checkpointsByKey[$accountId][$month] ?? [];
                $monthStatements = array_map(
                    fn (array $statement) => $this->compareWithCheckpoint(
                        $statement,
                        // the month's checkpoints, and any within a few days of the statement date
                        array_values(array_filter(
                            $checkpointsByAccount[$accountId] ?? [],
                            fn (array $checkpoint) => mb_substr($checkpoint['date'], 0, 7) === $month
                                || $this->dayGap($checkpoint['date'], $statement['date']) <= self::STATEMENT_CHECKPOINT_DAYS,
                        )),
                    ),
                    $statementsByKey[$accountId][$month] ?? [],
                );

                [$status, $level] = $this->statementStatus($monthCheckpoints, $monthStatements);

                $rows[] = [
                    'account_id' => $accountId,
                    'account_name' => $accounts[$accountId] ?? (string) $label,
                    'account_label' => (string) $label,
                    'month' => $month,
                    'checkpoints' => $monthCheckpoints,
                    'statements' => $monthStatements,
                    'status' => $status,
                    'level' => $level,
                ];
            }
        }

        return $rows;
    }

    /**
     * The statement checks grouped by the user's financial year, newest year and month first.
     *
     * @param  list<array<string, mixed>>  $rows  from statementChecks()
     * @return list<array{year: FinancialYear, problems: int, months: array<string, list<array<string, mixed>>>}>
     */
    public function statementsByFinancialYear(User $user, array $rows): array
    {
        $years = [];
        foreach (collect($rows)->groupBy('month')->sortKeysDesc() as $month => $monthRows) {
            $year = $this->financialYearOfMonth($user, (string) $month);
            $key = $year->start->toDateString();
            $years[$key] ??= ['year' => $year, 'problems' => 0, 'months' => []];
            $years[$key]['problems'] += $monthRows->where('level', '!=', self::LEVEL_OK)->count();
            $years[$key]['months'][$month] = $monthRows->all();
        }

        return array_values($years);
    }

    /**
     * The financial years to choose from: the current one and up to four earlier ones, back to the
     * user's start date. Newest first.
     *
     * @return list<FinancialYear>
     */
    public function financialYears(User $user): array
    {
        $years = [$user->financialYear()];
        while (count($years) < self::FINANCIAL_YEARS && end($years)->start->gt($user->start_date)) {
            $years[] = end($years)->previous();
        }

        return $years;
    }

    /**
     * Artwork proofs dated in the range, each with its best-matching invoice and any issues;
     * plus invoices in the range whose order number has no proof.
     *
     * @param  array<string, mixed>  $client
     * @param  array<string, mixed>  $data
     * @return array{proofs: list<array<string, mixed>>, invoices_without_proof: list<array<string, mixed>>}
     */
    public function proofChecks(array $client, array $data, Carbon $from, Carbon $to): array
    {
        $config = $client['proofs'];
        if ($config['proof_document_type_id'] === null || $config['invoice_document_type_id'] === null) {
            return ['proofs' => [], 'invoices_without_proof' => []];
        }
        $tolerance = (int) config('auditor.date_tolerance_days', 7);
        $costCentreOptions = $data['fields'][$config['cost_centre_field_id']]['options'] ?? [];
        $splitCostCentres = array_map(fn (string $label) => mb_strtoupper(mb_trim($label)), $config['split_cost_centre_labels'] ?? ['SPLIT']);

        $describe = function (array $document) use ($config, $costCentreOptions): array {
            $order = $document['custom_fields'][$config['order_field_id']] ?? null;
            $costCentre = $document['custom_fields'][$config['cost_centre_field_id']] ?? null;

            return [
                'id' => $document['id'],
                'title' => $document['title'],
                'date' => $document['created'],
                'url' => $this->documentUrl($document['id']),
                'order' => $order === null || $order === '' ? null : (int) $order,
                'cost_centre' => $costCentre === null ? null : ($costCentreOptions[(string) $costCentre] ?? (string) $costCentre),
            ];
        };

        $proofs = [];
        $invoicesByOrder = [];
        $invoicesInRange = [];
        foreach ($data['documents'] as $document) {
            if ($document['document_type'] === (int) $config['invoice_document_type_id']) {
                $invoice = $describe($document);
                if ($invoice['order'] !== null) {
                    $invoicesByOrder[$invoice['order']][] = $invoice;
                    if ($this->inRange($invoice['date'], $from, $to)) {
                        $invoicesInRange[] = $invoice;
                    }
                }
            } elseif ($document['document_type'] === (int) $config['proof_document_type_id'] && $this->inRange($document['created'], $from, $to)) {
                $proofs[] = $describe($document);
            }
        }

        $proofOrders = [];
        $rows = [];
        foreach ($proofs as $proof) {
            $issues = [];
            $invoice = null;

            if ($proof['order'] === null) {
                $issues[] = ['code' => 'no_order', 'level' => self::LEVEL_DANGER];
            } else {
                $proofOrders[$proof['order']] = true;
                $candidates = $invoicesByOrder[$proof['order']] ?? [];

                if ($candidates === []) {
                    $issues[] = ['code' => 'no_invoice', 'level' => self::LEVEL_DANGER];
                } else {
                    // Best invoice: same cost centre, then a split invoice, then any other; then the closest date.
                    $costCentreRank = fn (array $invoice) => match (true) {
                        $this->sameCostCentre($invoice, $proof) => 0,
                        $this->isSplitCostCentre($invoice, $splitCostCentres) => 1,
                        default => 2,
                    };
                    usort($candidates, fn (array $a, array $b) => [$costCentreRank($a), $this->dayGap($a['date'], $proof['date'])]
                        <=> [$costCentreRank($b), $this->dayGap($b['date'], $proof['date'])]);
                    $invoice = $candidates[0];
                    $invoice['gap_days'] = $this->dayGap($invoice['date'], $proof['date']);
                    $invoice['split'] = $this->isSplitCostCentre($invoice, $splitCostCentres);

                    if ($proof['cost_centre'] === null) {
                        $issues[] = ['code' => 'cost_centre_missing', 'level' => self::LEVEL_WARNING];
                    } elseif ($invoice['split']) {
                        // One invoice for several cost centres: each proof carries its own cost centre, so any cost centre is fine.
                        $issues[] = ['code' => 'cost_centre_split', 'level' => self::LEVEL_OK];
                    } elseif ($invoice['cost_centre'] === null) {
                        $issues[] = ['code' => 'cost_centre_missing', 'level' => self::LEVEL_WARNING];
                    } elseif (! $this->sameCostCentre($invoice, $proof)) {
                        $issues[] = ['code' => 'cost_centre_mismatch', 'level' => self::LEVEL_DANGER];
                    }

                    if ($invoice['gap_days'] > $tolerance) {
                        $issues[] = ['code' => 'date_mismatch', 'level' => self::LEVEL_DANGER];
                    } elseif ($invoice['gap_days'] > 0) {
                        $issues[] = ['code' => 'date_close', 'level' => self::LEVEL_WARNING];
                    }
                }
            }

            $rows[] = [
                'proof' => $proof,
                'invoice' => $invoice,
                'issues' => $issues,
                'level' => $this->worstLevel($issues),
            ];
        }

        usort($rows, fn (array $a, array $b) => [$this->levelRank($b['level']), $a['proof']['date']] <=> [$this->levelRank($a['level']), $b['proof']['date']]);

        $invoicesWithoutProof = array_values(array_filter(
            $invoicesInRange,
            fn (array $invoice) => ! isset($proofOrders[$invoice['order']]) && ! $this->orderHasProof($invoice['order'], $data, $config),
        ));
        usort($invoicesWithoutProof, fn (array $a, array $b) => $a['date'] <=> $b['date']);

        return [
            'proofs' => $rows,
            'invoices_without_proof' => $invoicesWithoutProof,
        ];
    }

    /**
     * Every withdrawal in the range, line by line, with the documents that support it (see moneyChecks()).
     *
     * @param  array<string, mixed>  $client
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    public function spendChecks(User $user, array $client, array $data, Carbon $from, Carbon $to): array
    {
        return $this->moneyChecks($user, $client, $data, $from, $to, TransactionType::WITHDRAWAL);
    }

    /**
     * Every deposit in the range, line by line, with the documents that support it (see moneyChecks()).
     *
     * @param  array<string, mixed>  $client
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    public function incomeChecks(User $user, array $client, array $data, Carbon $from, Carbon $to): array
    {
        return $this->moneyChecks($user, $client, $data, $from, $to, TransactionType::DEPOSIT);
    }

    /**
     * Every withdrawal or deposit in the range, line by line, with the documents that support it.
     * For a withdrawal the account is the one paid from and the counterparty the payee; for a
     * deposit the account is the one paid into and the counterparty the payer.
     *
     * A line is covered by a document found for the line itself (a link to the line, or a reference
     * number in the line's comment), or else by a document found for the whole transaction (a link
     * without a line, or a reference number in the transaction comment). A transaction is matched
     * when every line is covered, partial when some are, unmatched when none are.
     *
     * Suggestions (documents within the date tolerance that contain the amount, not claimed by any
     * other spend) are given for the whole transaction when nothing is covered, and per line for
     * uncovered lines of a transaction with several lines. A document's Late Claim Date, when set,
     * counts as its date as well as the created date: it is when the cost was claimed and repaid.
     *
     * @param  array<string, mixed>  $client
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function moneyChecks(User $user, array $client, array $data, Carbon $from, Carbon $to, TransactionType $type): array
    {
        $isDeposit = $type === TransactionType::DEPOSIT;
        $tolerance = (int) config('auditor.date_tolerance_days', 7);
        $orderField = (int) $client['proofs']['order_field_id'];
        $lateClaimField = isset($client['late_claim_date_field_id']) ? (int) $client['late_claim_date_field_id'] : null;

        $documents = [];
        $referenceIndex = [];
        foreach ($data['documents'] as $document) {
            // Bank statements of the audited accounts are never evidence for spend.
            if ($this->isAccountStatement($document, $client['statements'], $data['fields'])) {
                continue;
            }

            $lateClaim = $lateClaimField === null ? null : ($document['custom_fields'][$lateClaimField] ?? null);
            $document['late_claim_date'] = is_string($lateClaim) && $lateClaim !== '' ? mb_substr($lateClaim, 0, 10) : null;
            $documents[$document['id']] = $document;

            $order = $document['custom_fields'][$orderField] ?? null;
            if ($order !== null && $order !== '') {
                $referenceIndex[(string) (int) $order][$document['id']] = true;
            }
            foreach ($this->references($document['title']) as $reference) {
                $referenceIndex[$reference][$document['id']] = true;
            }
        }

        $describe = fn (int $documentId, string $via, ?int $linkId = null) => [
            'id' => $documentId,
            'title' => $documents[$documentId]['title'] ?? null,
            'date' => $documents[$documentId]['created'] ?? null,
            'late_claim_date' => $documents[$documentId]['late_claim_date'] ?? null,
            'url' => $this->documentUrl($documentId),
            'via' => $via,
            'link_id' => $linkId,
        ];

        $byReference = function (?string $text) use ($referenceIndex, $describe): array {
            $found = [];
            foreach ($this->references((string) $text) as $reference) {
                foreach (array_keys($referenceIndex[$reference] ?? []) as $documentId) {
                    $found[$documentId] ??= $describe($documentId, 'reference');
                }
            }

            return $found;
        };

        // An account entity's config is an Account (with a currency) or a Payee (without one).
        $withAccountCurrency = fn (Relation $relation) => $relation instanceof MorphTo
            ? $relation->morphWith([Account::class => ['currency']])
            : $relation;

        $transactions = Transaction::query()
            ->where('user_id', $user->id)
            ->where('transaction_type', $type->value)
            ->where('config_type', 'standard')
            ->where('schedule', false)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            // Everything the amounts' currencies and the category full names need, loaded up front:
            // one query per relation instead of one per row (the database can be a slow link away).
            ->with([
                'config.accountFrom.config' => $withAccountCurrency,
                'config.accountTo.config' => $withAccountCurrency,
                'currency',
                'transactionItems.category.parent',
            ])
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        $links = PaperlessDocumentLink::query()
            ->where('user_id', $user->id)
            ->whereIn('transaction_id', $transactions->pluck('id'))
            ->get()
            ->groupBy('transaction_id');

        // "No document needed" rules for this direction: by payee/payer, or by a line's category
        // (or its parent category). The first matching rule wins.
        $direction = $isDeposit ? 'income' : 'spend';
        $rules = array_filter(
            $client['exemptions'] ?? [],
            fn (array $rule) => in_array($rule['applies_to'] ?? 'both', [$direction, 'both'], true),
        );
        $payeeRule = function (?int $payeeId) use ($rules): ?int {
            foreach ($rules as $index => $rule) {
                if ($rule['match'] === 'payee' && $payeeId !== null && (int) $rule['id'] === $payeeId) {
                    return $index;
                }
            }

            return null;
        };
        $categoryRule = function (?Category $category) use ($rules): ?int {
            if ($category === null) {
                return null;
            }
            foreach ($rules as $index => $rule) {
                if ($rule['match'] === 'category' && in_array((int) $rule['id'], [$category->id, $category->parent_id], true)) {
                    return $index;
                }
            }

            return null;
        };

        $rows = [];
        $usedDocuments = [];
        foreach ($transactions as $transaction) {
            $transactionLinks = $links->get($transaction->id, collect());

            /** @var TransactionDetailStandard|null $config */
            $config = $transaction->config;
            $counterpartyId = $isDeposit ? $config?->account_from_id : $config?->account_to_id;
            $transactionRule = $payeeRule($counterpartyId);

            // Documents for the whole transaction
            $transactionDocuments = [];
            foreach ($transactionLinks->whereNull('transaction_item_id') as $link) {
                $transactionDocuments[$link->paperless_document_id] = $describe($link->paperless_document_id, 'link', $link->id);
            }
            $transactionDocuments += $byReference($transaction->comment);

            // Documents for each line
            $items = [];
            foreach ($transaction->transactionItems as $item) {
                $itemDocuments = [];
                foreach ($transactionLinks->where('transaction_item_id', $item->id) as $link) {
                    $itemDocuments[$link->paperless_document_id] = $describe($link->paperless_document_id, 'link', $link->id);
                }
                $itemDocuments += $byReference($item->comment);

                foreach (array_keys($itemDocuments) as $documentId) {
                    $usedDocuments[$documentId] = true;
                }

                $exemption = $transactionRule ?? $categoryRule($item->category);

                $items[] = [
                    'id' => $item->id,
                    'amount' => (string) $item->amount->getAmount()->toScale(2, RoundingMode::HalfUp),
                    'category' => $item->category->full_name ?? null,
                    'comment' => $item->comment,
                    'documents' => array_values($itemDocuments),
                    'covered_by' => match (true) {
                        $itemDocuments !== [] => 'item',
                        $transactionDocuments !== [] => 'transaction',
                        $exemption !== null => 'exempt',
                        default => null,
                    },
                    'exemption' => $exemption,
                    'suggestions' => [],
                ];
            }

            foreach (array_keys($transactionDocuments) as $documentId) {
                $usedDocuments[$documentId] = true;
            }

            $covered = count(array_filter($items, fn (array $item) => $item['covered_by'] !== null));
            $exempt = count(array_filter($items, fn (array $item) => $item['covered_by'] === 'exempt'));
            $status = match (true) {
                $items === [] && $transactionDocuments !== [] => 'matched',
                $items === [] => $transactionRule !== null ? 'exempt' : 'unmatched',
                $covered === count($items) => $exempt === count($items) ? 'exempt' : 'matched',
                $covered > 0 => 'partial',
                default => 'unmatched',
            };

            $money = $isDeposit ? $config?->amount_to : $config?->amount_from;
            $amount = $money?->getAmount()->toScale(2, RoundingMode::HalfUp);

            $rows[] = [
                'id' => $transaction->id,
                'date' => $transaction->date?->toDateString(),
                'amount' => $amount === null ? null : (string) $amount,
                'account' => $isDeposit ? $config?->accountTo?->name : $config?->accountFrom?->name,
                'payee' => $isDeposit ? $config?->accountFrom?->name : $config?->accountTo?->name,
                'comment' => $transaction->comment,
                'items' => $items,
                'documents' => array_values($transactionDocuments),
                'suggestions' => [],
                'exemption' => $transactionRule,
                'status' => $status,
            ];
        }

        // Suggestions use only documents that no other spend already claims.
        $searchable = [];
        $suggest = function (?string $amount, ?string $date) use ($documents, $usedDocuments, $tolerance, &$searchable): array {
            if ($amount === null || $date === null || (float) $amount === 0.0) {
                return [];
            }

            $pattern = '/(?<![\d.])' . preg_quote($amount, '/') . '(?!\d)/';
            $suggestions = [];
            foreach ($documents as $documentId => $document) {
                if (isset($usedDocuments[$documentId])) {
                    continue;
                }
                $gaps = array_map(
                    fn (string $documentDate) => $this->dayGap($documentDate, $date),
                    array_filter([$document['created'], $document['late_claim_date']]),
                );
                $gap = $gaps === [] ? PHP_INT_MAX : min($gaps);
                if ($gap > $tolerance) {
                    continue;
                }
                $searchable[$documentId] ??= preg_replace('/(?<=\d),(?=\d{3}(?!\d))/', '', $document['content']) ?? '';
                if (preg_match($pattern, $searchable[$documentId]) === 1) {
                    $suggestions[] = [
                        'id' => $documentId,
                        'title' => $document['title'],
                        'date' => $document['created'],
                        'late_claim_date' => $document['late_claim_date'],
                        'url' => $this->documentUrl($documentId),
                        'gap_days' => $gap,
                    ];
                }
            }

            usort($suggestions, fn (array $a, array $b) => $a['gap_days'] <=> $b['gap_days']);

            return array_slice($suggestions, 0, self::MAX_SUGGESTIONS);
        };

        foreach ($rows as &$row) {
            if ($row['status'] === 'unmatched') {
                $row['suggestions'] = $suggest($row['amount'], $row['date']);
            }
            if (count($row['items']) > 1) {
                foreach ($row['items'] as &$item) {
                    if ($item['covered_by'] === null) {
                        $item['suggestions'] = $suggest($item['amount'], $row['date']);
                    }
                }
                unset($item);
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * Whether a document is a bank statement of one of the audited accounts.
     *
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $config  the client's statements config
     * @param  array<int, array<string, mixed>>  $fields
     */
    private function isAccountStatement(array $document, array $config, array $fields): bool
    {
        if ($document['document_type'] !== (int) $config['document_type_id']) {
            return false;
        }

        return $this->statementAccountAndDate($document, $config, $fields)[0] !== null;
    }

    /**
     * Per exemption rule: how many transactions and how much it exempted (from moneyChecks() rows),
     * so the exempt balance can be reviewed. Keyed by rule index; amounts are 2-decimal strings.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<int, array{transactions: int, amount: string}>
     */
    public function exemptionTotals(array $rows): array
    {
        $totals = [];
        foreach ($rows as $row) {
            $seen = [];
            $lines = $row['items'] === [] && $row['status'] === 'exempt'
                ? [['covered_by' => 'exempt', 'exemption' => $row['exemption'], 'amount' => $row['amount'] ?? '0']]
                : $row['items'];
            foreach ($lines as $line) {
                if ($line['covered_by'] !== 'exempt') {
                    continue;
                }
                $index = (int) $line['exemption'];
                $totals[$index] ??= ['transactions' => 0, 'amount' => BigDecimal::zero()];
                $totals[$index]['amount'] = $totals[$index]['amount']->plus(BigDecimal::of($line['amount']));
                if (! isset($seen[$index])) {
                    $totals[$index]['transactions']++;
                    $seen[$index] = true;
                }
            }
        }

        ksort($totals);

        return array_map(fn (array $total) => [
            'transactions' => $total['transactions'],
            'amount' => (string) $total['amount']->toScale(2, RoundingMode::HalfUp),
        ], $totals);
    }

    /**
     * Reference numbers (4+ digits) in a text, e.g. an order or invoice number in a transaction
     * comment ("10001", "INV-0472"). A 4-digit year (19xx/20xx) is not a reference, so a date in a
     * comment or title never matches. Leading zeros are dropped ("0472" and "472" match).
     *
     * @return list<string>
     */
    public function references(string $text): array
    {
        preg_match_all('/(?<!\d)\d{4,}(?!\d)/', $text, $matches);

        $references = array_filter($matches[0], fn (string $number) => preg_match('/^(19|20)\d\d$/', $number) !== 1);

        return array_values(array_unique(array_map(fn (string $number) => mb_ltrim($number, '0') ?: '0', $references)));
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $config
     * @param  array<int, array<string, mixed>>  $fields
     * @return array{0: string|null, 1: string|null} configured account label (or null) and statement date (Y-m-d)
     */
    private function statementAccountAndDate(array $document, array $config, array $fields): array
    {
        $titleMatch = [];
        preg_match($config['title_pattern'], $document['title'], $titleMatch);

        // The Account custom field wins; the account number in the title is the fallback when the
        // field is empty or its option can't be resolved to a configured account.
        $candidates = [];
        $value = $document['custom_fields'][$config['account_field_id']] ?? null;
        if ($value !== null) {
            $candidates[] = mb_trim($fields[$config['account_field_id']]['options'][(string) $value] ?? (string) $value);
        }
        $candidates[] = $titleMatch['account'] ?? null;

        $label = null;
        foreach ($candidates as $candidate) {
            if ($candidate !== null && $candidate !== '' && isset($config['accounts'][$candidate])) {
                $label = $candidate;
                break;
            }
        }

        // The title date is the statement date; Paperless' "created" is often the scan date.
        $date = $titleMatch['date'] ?? ($document['created'] ?: null);

        return [$label, $date];
    }

    /**
     * @param  list<array<string, mixed>>  $checkpoints
     * @param  list<array<string, mixed>>  $statements
     * @return array{0: string, 1: string}
     */
    private function statementStatus(array $checkpoints, array $statements): array
    {
        $filed = array_filter($statements, fn (array $statement) => ! $statement['misfiled']);

        if ($checkpoints === [] && $statements === []) {
            return ['missing_both', self::LEVEL_DANGER];
        }
        if ($statements === []) {
            return ['missing_statement', self::LEVEL_DANGER];
        }
        if ($checkpoints === []) {
            return ['missing_checkpoint', self::LEVEL_DANGER];
        }

        foreach ($statements as $statement) {
            if ($statement['balance_check'] === 'differs') {
                return ['balance_mismatch', self::LEVEL_DANGER];
            }
        }

        if ($filed === []) {
            return ['misfiled', self::LEVEL_WARNING];
        }

        return ['ok', self::LEVEL_OK];
    }

    /**
     * Pair a statement with a checkpoint and compare the balances. Candidates are the checkpoints of
     * the statement's month and any within STATEMENT_CHECKPOINT_DAYS of its date (a statement dated
     * the 1st often closes the previous month). The checkpoint on the statement date wins; otherwise
     * one with the same balance, otherwise the nearest by date.
     *
     * balance_check: equal | differs | no_checkpoint | no_balance (the statement has no Closing
     * Balance). A statement with a closing balance in a month without any checkpoint is a
     * checkpoint candidate: the page offers to add the checkpoint from it.
     *
     * @param  array<string, mixed>  $statement
     * @param  list<array<string, mixed>>  $checkpoints  of the statement's account and month
     * @return array<string, mixed>
     */
    private function compareWithCheckpoint(array $statement, array $checkpoints): array
    {
        $closing = $statement['closing_balance'];
        $checkpoint = null;
        foreach ($checkpoints as $candidate) {
            if ($candidate['date'] === $statement['date']) {
                $checkpoint = $candidate;
                break;
            }
        }
        if ($checkpoint === null && $closing !== null) {
            foreach ($checkpoints as $candidate) {
                if ($this->parseAmount($candidate['balance']) === $closing) {
                    $checkpoint = $candidate;
                    break;
                }
            }
        }
        if ($checkpoint === null && $checkpoints !== []) {
            $sorted = $checkpoints;
            usort($sorted, fn (array $a, array $b) => $this->dayGap($a['date'], $statement['date']) <=> $this->dayGap($b['date'], $statement['date']));
            $checkpoint = $sorted[0];
        }

        $checkpointBalance = $checkpoint === null ? null : $this->parseAmount($checkpoint['balance']);
        $check = match (true) {
            $closing === null => 'no_balance',
            $checkpoint === null => 'no_checkpoint',
            $checkpointBalance === $closing => 'equal',
            default => 'differs',
        };

        return [
            ...$statement,
            'checkpoint' => $checkpoint,
            'balance_check' => $check,
            'difference' => $check === 'differs'
                ? (string) BigDecimal::of($closing)->minus(BigDecimal::of((string) $checkpointBalance))->toScale(2, RoundingMode::HalfUp)
                : null,
            'checkpoint_candidate' => $check === 'no_checkpoint',
        ];
    }

    /**
     * The checkpoint a statement would add: the statement's account, date and closing balance.
     * Null unless the document is a statement of an audited account with a closing balance and the
     * account has no active checkpoint on that date yet.
     *
     * @param  array<string, mixed>  $client
     * @param  array<string, mixed>  $data
     * @return array{account_entity_id: int, date: string, balance: string, title: string}|null
     */
    public function checkpointFromStatement(User $user, array $client, array $data, int $documentId): ?array
    {
        $config = $client['statements'];
        $accountMap = array_map('intval', $config['accounts']);

        foreach ($data['statements'] as $document) {
            if ($document['id'] !== $documentId) {
                continue;
            }
            [$label, $date] = $this->statementAccountAndDate($document, $config, $data['fields']);
            $balance = $this->parseAmount($document['custom_fields'][$config['closing_balance_field_id'] ?? 0] ?? null);
            if ($label === null || $date === null || $balance === null || ! isset($accountMap[$label])) {
                return null;
            }

            $exists = AccountBalanceCheckpoint::query()
                ->where('user_id', $user->id)
                ->where('account_entity_id', $accountMap[$label])
                ->where('active', true)
                ->whereDate('checkpoint_date', $date)
                ->exists();
            // like the page: only a statement without any checkpoint near it is a candidate
            $near = ! $exists && AccountBalanceCheckpoint::query()
                ->where('user_id', $user->id)
                ->where('account_entity_id', $accountMap[$label])
                ->where('active', true)
                ->where(fn ($query) => $query
                    ->whereBetween('checkpoint_date', [Carbon::parse($date)->startOfMonth()->toDateString(), Carbon::parse($date)->endOfMonth()->toDateString()])
                    ->orWhereBetween('checkpoint_date', [
                        Carbon::parse($date)->subDays(self::STATEMENT_CHECKPOINT_DAYS)->toDateString(),
                        Carbon::parse($date)->addDays(self::STATEMENT_CHECKPOINT_DAYS)->toDateString(),
                    ]))
                ->exists();
            $exists = $exists || $near;

            return $exists ? null : [
                'account_entity_id' => $accountMap[$label],
                'date' => $date,
                'balance' => $balance,
                'title' => $document['title'],
            ];
        }

        return null;
    }

    /**
     * A monetary value as a 2-decimal string ("GBP1234.5" => "1234.50"), or null.
     */
    private function parseAmount(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $number = preg_replace('/[^\d.\-]/', '', (string) $value);
        if ($number === null || ! is_numeric($number)) {
            return null;
        }

        return number_format((float) $number, 2, '.', '');
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $data
     */
    private function orderHasProof(int $order, array $data, array $config): bool
    {
        foreach ($data['documents'] as $document) {
            if ($document['document_type'] === (int) $config['proof_document_type_id']
                && (int) ($document['custom_fields'][$config['order_field_id']] ?? 0) === $order) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function sameCostCentre(array $a, array $b): bool
    {
        return $a['cost_centre'] !== null && $b['cost_centre'] !== null && strcasecmp(mb_trim($a['cost_centre']), mb_trim($b['cost_centre'])) === 0;
    }

    /**
     * Whether an invoice's cost centre is one of the "split" labels (one invoice covering several cost centres).
     *
     * @param  array<string, mixed>  $invoice
     * @param  list<string>  $splitCostCentres  upper-case labels
     */
    private function isSplitCostCentre(array $invoice, array $splitCostCentres): bool
    {
        return $invoice['cost_centre'] !== null && in_array(mb_strtoupper(mb_trim($invoice['cost_centre'])), $splitCostCentres, true);
    }

    private function dayGap(string $a, string $b): int
    {
        if ($a === '' || $b === '') {
            return PHP_INT_MAX;
        }

        return (int) abs(Carbon::parse($a)->diffInDays(Carbon::parse($b)));
    }

    private function inRange(string $date, Carbon $from, Carbon $to): bool
    {
        return $date !== '' && $date >= $from->toDateString() && $date <= $to->toDateString();
    }

    /**
     * The financial year a calendar month is listed under. The month in which a year starts is that
     * year's first month, so a year from 6 April lists April to March.
     */
    private function financialYearOfMonth(User $user, string $month): FinancialYear
    {
        return $user->financialYear(Carbon::parse("{$month}-01")->endOfMonth());
    }

    /**
     * The months of a date range. The last one is left out when the range ends before that month's
     * financial year starts: a year to 5 April ends with March.
     *
     * @return list<string> months as Y-m
     */
    private function months(User $user, Carbon $from, Carbon $to): array
    {
        $months = [];
        foreach (CarbonPeriod::create($from->copy()->startOfMonth(), '1 month', $to->copy()->startOfMonth()) as $month) {
            $months[] = $month->format('Y-m');
        }
        if (count($months) > 1 && $this->financialYearOfMonth($user, end($months))->start->gt($to)) {
            array_pop($months);
        }

        return $months;
    }

    /**
     * @param  list<array{code: string, level: string}>  $issues
     */
    private function worstLevel(array $issues): string
    {
        $levels = array_column($issues, 'level');

        return match (true) {
            in_array(self::LEVEL_DANGER, $levels, true) => self::LEVEL_DANGER,
            in_array(self::LEVEL_WARNING, $levels, true) => self::LEVEL_WARNING,
            default => self::LEVEL_OK,
        };
    }

    private function levelRank(string $level): int
    {
        return match ($level) {
            self::LEVEL_DANGER => 2,
            self::LEVEL_WARNING => 1,
            default => 0,
        };
    }

    /**
     * @param  array<string, mixed>  $client
     */
    public function paperlessClient(array $client): PaperlessClient
    {
        return new PaperlessClient(
            (string) config('auditor.paperless_url'),
            (string) $client['token'],
            (bool) config('auditor.verify_ssl', true),
        );
    }
}
