<?php

namespace App\Services\SumUp;

use App\Models\Account;
use App\Models\AccountEntity;
use App\Models\SumUpConnection;
use App\Models\SumUpImportedItem;
use App\Services\TransactionCreationService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Imports a SumUp merchant account's card sales, refunds and fees into the YAFFA account that stands
 * for the SumUp balance:
 *
 * - each card sale is a deposit from the sale payee, split by category using the connection's rules
 *   against the SumUp item names (first match wins, otherwise the default category);
 * - each refund or chargeback is a withdrawal back to the sale payee;
 * - SumUp's fees are one withdrawal per day to the fee payee, topped up if a late sale adds to a day.
 *
 * Only whole days are imported (up to midnight UK time), so a day's fees are complete. Payouts to the
 * bank are not imported: they come in from the bank side as transfers. Cash sales recorded in the
 * SumUp app are skipped, because that money never passes through the SumUp balance.
 *
 * Every sale, refund and fee imported is recorded in sumup_imported_items, so a rerun never records
 * anything twice. A dry run fetches from SumUp and works everything out, but writes nothing.
 */
class SumUpImportService
{
    /** How far back each run looks again before the last imported sale, for sales that were pending. */
    private const int LOOKBACK_DAYS = 14;

    private const int COMMENT_LENGTH = 191;

    public function __construct(private readonly TransactionCreationService $creationService)
    {
    }

    public static function timezone(): string
    {
        return (string) config('services.sumup.timezone', 'Europe/London');
    }

    /**
     * @return array<string, mixed>  the run's summary; with $dryRun, also 'entries' (what would be recorded)
     *
     * @throws SumUpException
     */
    public function run(SumUpConnection $connection, bool $dryRun = false, ?CarbonInterface $until = null): array
    {
        if (! $connection->isComplete()) {
            throw new SumUpException(__('The SumUp settings are not complete.'));
        }

        $lock = Cache::lock('sumup-import:' . $connection->id, 900);
        if (! $lock->get()) {
            throw new SumUpException(__('A SumUp import is already running.'));
        }

        try {
            $summary = $this->import($connection, $dryRun, $until);
        } catch (Throwable $exception) {
            if (! $dryRun) {
                $message = $exception instanceof SumUpException
                    ? $exception->getMessage()
                    : __('The import stopped with an unexpected error. Whatever was recorded before it is kept.');
                $connection->forceFill(['last_run_at' => now(), 'last_error' => $message])->save();
            }
            throw $exception;
        } finally {
            $lock->release();
        }

        if (! $dryRun) {
            $stored = $summary;
            unset($stored['entries']);
            $connection->forceFill(['last_run_at' => now(), 'last_run_summary' => $stored, 'last_error' => null])->save();
        }

        return $summary;
    }

    /**
     * @return array<string, mixed>
     */
    private function import(SumUpConnection $connection, bool $dryRun, ?CarbonInterface $until): array
    {
        $timezone = self::timezone();
        $until = CarbonImmutable::instance($until ?? now())->setTimezone($timezone)->startOfDay();
        $from = $this->startFor($connection, $timezone);

        $summary = [
            'from' => $from->toDateString(),
            'until' => $until->subDay()->toDateString(),
            'sales' => 0,
            'sales_total' => '0.00',
            'refunds' => 0,
            'refunds_total' => '0.00',
            'fees' => 0,
            'fees_total' => '0.00',
            'uncategorised' => 0,
            'skipped_cash' => 0,
            'skipped_failed' => 0,
            'waiting' => 0,
            'skipped_currency' => 0,
            'entries' => [],
        ];

        if ($from->greaterThanOrEqualTo($until)) {
            return $summary;
        }

        $client = new SumUpClient((string) $connection->api_key);
        $merchantCode = (string) $connection->merchant_code;
        $currency = $this->accountCurrency($connection);
        $imported = [];
        $rows = $connection->importedItems()
            ->whereIn('kind', [SumUpImportedItem::KIND_SALE, SumUpImportedItem::KIND_REFUND])
            ->get(['kind', 'reference']);
        foreach ($rows as $row) {
            $imported[$row->kind . ':' . $row->reference] = true;
        }

        $entries = [];
        foreach ($client->history($merchantCode, $from, $until) as $item) {
            $entry = $this->entryFor($connection, $client, $item, $imported, $currency, $timezone, $summary);
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        $entries = [...$entries, ...$this->feeEntries($connection, $entries)];

        foreach ($entries as $entry) {
            $this->count($summary, $entry);
            if (! $dryRun) {
                $this->record($connection, $entry);
            }
        }

        $summary['entries'] = array_map(fn (array $entry) => [
            'kind' => $entry['kind'],
            'date' => $entry['date'],
            'amount' => $entry['amount'],
            'fee' => $entry['fee'],
            'comment' => $entry['comment'],
            'items' => $entry['items'],
        ], $entries);

        return $summary;
    }

    /**
     * The import_from day, or a few days before the last imported sale, whichever is later.
     */
    private function startFor(SumUpConnection $connection, string $timezone): CarbonImmutable
    {
        $from = CarbonImmutable::parse($connection->import_from->toDateString(), $timezone)->startOfDay();

        $lastSale = $connection->importedItems()
            ->where('kind', SumUpImportedItem::KIND_SALE)
            ->max('booked_on');
        if ($lastSale !== null) {
            $lookback = CarbonImmutable::parse((string) $lastSale, $timezone)->startOfDay()->subDays(self::LOOKBACK_DAYS);
            if ($lookback->greaterThan($from)) {
                return $lookback;
            }
        }

        return $from;
    }

    private function accountCurrency(SumUpConnection $connection): ?string
    {
        $account = AccountEntity::query()
            ->where('user_id', $connection->user_id)
            ->where('config_type', 'account')
            ->find($connection->account_entity_id);
        if ($account === null) {
            throw new SumUpException(__('The SumUp account chosen in YAFFA no longer exists.'));
        }

        $config = $account->config;

        return $config instanceof Account ? $config->currency->iso_code : null;
    }

    /**
     * The entry to record for one SumUp history item, or null when it is skipped or already imported.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, true>  $imported
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>|null
     */
    private function entryFor(
        SumUpConnection $connection,
        SumUpClient $client,
        array $item,
        array $imported,
        ?string $currency,
        string $timezone,
        array &$summary,
    ): ?array {
        $id = (string) ($item['id'] ?? '');
        $type = mb_strtoupper((string) ($item['type'] ?? 'PAYMENT'));
        $status = mb_strtoupper((string) ($item['status'] ?? ''));
        $kind = $type === 'PAYMENT' ? SumUpImportedItem::KIND_SALE : SumUpImportedItem::KIND_REFUND;

        if ($id === '' || ! in_array($type, ['PAYMENT', 'REFUND', 'CHARGE_BACK'], true)) {
            return null;
        }
        if (isset($imported[$kind . ':' . $id])) {
            return null;
        }
        if (mb_strtoupper((string) ($item['payment_type'] ?? '')) === 'CASH') {
            $summary['skipped_cash']++;

            return null;
        }
        if ($status === 'PENDING') {
            $summary['waiting']++;

            return null;
        }
        if (in_array($status, ['FAILED', 'CANCELLED'], true)) {
            $summary['skipped_failed']++;

            return null;
        }
        if ($currency !== null && isset($item['currency']) && mb_strtoupper((string) $item['currency']) !== mb_strtoupper($currency)) {
            $summary['skipped_currency']++;

            return null;
        }

        $amount = $this->money($item['amount'] ?? 0)->abs();
        if ($amount->isZero()) {
            return null;
        }

        $date = CarbonImmutable::parse((string) ($item['timestamp'] ?? 'now'))->setTimezone($timezone)->toDateString();
        $code = (string) ($item['transaction_code'] ?? $id);
        $summaryText = mb_trim((string) ($item['product_summary'] ?? ''));

        if ($kind === SumUpImportedItem::KIND_REFUND) {
            [$categoryId, $matched] = $this->categoryFor($connection, [$summaryText]);

            return [
                'kind' => SumUpImportedItem::KIND_REFUND,
                'reference' => $id,
                'date' => $date,
                'amount' => (string) $amount,
                'fee' => '0.00',
                'items' => [['category_id' => $categoryId, 'amount' => (string) $amount, 'comment' => null]],
                'uncategorised' => ! $matched,
                'comment' => $this->comment(($type === 'CHARGE_BACK' ? 'SumUp chargeback ' : 'SumUp refund ') . $code, $summaryText),
            ];
        }

        $detail = $client->transaction((string) $connection->merchant_code, $id);
        if (! array_key_exists('fee_amount', $detail) || $detail['fee_amount'] === null) {
            // The fee is not known yet: try the whole sale again on the next run.
            $summary['waiting']++;

            return null;
        }

        [$items, $uncategorised] = $this->saleItems($connection, $detail, $amount, $summaryText);

        return [
            'kind' => SumUpImportedItem::KIND_SALE,
            'reference' => $id,
            'date' => $date,
            'amount' => (string) $amount,
            'fee' => (string) $this->money($detail['fee_amount'])->abs(),
            'items' => $items,
            'uncategorised' => $uncategorised,
            'comment' => $this->comment('SumUp ' . $code, $summaryText !== '' ? $summaryText : $this->productNames($detail)),
        ];
    }

    /**
     * The sale's items: one per category when the SumUp products add up to the amount, otherwise one
     * item for the whole amount, categorised by the first rule that matches any product name or the
     * sale's description.
     *
     * @param  array<string, mixed>  $detail
     * @return array{0: list<array{category_id: int, amount: string, comment: null}>, 1: bool}
     */
    private function saleItems(SumUpConnection $connection, array $detail, BigDecimal $amount, string $summaryText): array
    {
        $products = array_values(array_filter((array) ($detail['products'] ?? []), 'is_array'));

        $byCategory = [];
        $productTotal = BigDecimal::zero();
        $uncategorised = false;
        foreach ($products as $product) {
            $total = $this->productTotal($product);
            $productTotal = $productTotal->plus($total);
            [$categoryId, $matched] = $this->categoryFor($connection, [(string) ($product['name'] ?? '')]);
            $uncategorised = $uncategorised || ! $matched;
            $byCategory[$categoryId] = ($byCategory[$categoryId] ?? BigDecimal::zero())->plus($total);
        }

        if ($products !== [] && $productTotal->isEqualTo($amount)) {
            $items = [];
            foreach ($byCategory as $categoryId => $total) {
                if ($total->isPositive()) {
                    $items[] = ['category_id' => (int) $categoryId, 'amount' => (string) $total, 'comment' => null];
                }
            }
            if ($items !== []) {
                return [$items, $uncategorised];
            }
        }

        $texts = array_map(fn (array $product) => (string) ($product['name'] ?? ''), $products);
        $texts[] = $summaryText;
        [$categoryId, $matched] = $this->categoryFor($connection, $texts);

        return [[['category_id' => $categoryId, 'amount' => (string) $amount, 'comment' => null]], ! $matched];
    }

    /**
     * @param  array<string, mixed>  $product
     */
    private function productTotal(array $product): BigDecimal
    {
        foreach (['total_with_vat', 'total_price'] as $key) {
            if (isset($product[$key]) && is_numeric($product[$key])) {
                return $this->money($product[$key]);
            }
        }

        return $this->money($product['price'] ?? 0)->multipliedBy((int) ($product['quantity'] ?? 1))
            ->toScale(2, RoundingMode::HalfUp);
    }

    /**
     * The first rule whose text appears (ignoring case) in any of the texts, or the default category.
     *
     * @param  list<string>  $texts
     * @return array{0: int, 1: bool}  [category id, whether a rule matched]
     */
    private function categoryFor(SumUpConnection $connection, array $texts): array
    {
        foreach ($connection->category_rules ?? [] as $rule) {
            $needle = mb_trim((string) $rule['match']);
            if ($needle === '' || empty($rule['category_id'])) {
                continue;
            }
            foreach ($texts as $text) {
                if ($text !== '' && Str::contains($text, $needle, ignoreCase: true)) {
                    return [(int) $rule['category_id'], true];
                }
            }
        }

        return [(int) $connection->default_category_id, false];
    }

    /**
     * One fee withdrawal per day that has new sales: the day's SumUp fees, less any fee already
     * recorded for that day.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function feeEntries(SumUpConnection $connection, array $entries): array
    {
        $newFees = [];
        $newSales = [];
        foreach ($entries as $entry) {
            if ($entry['kind'] === SumUpImportedItem::KIND_SALE) {
                $newFees[$entry['date']] = ($newFees[$entry['date']] ?? BigDecimal::zero())->plus($entry['fee']);
                $newSales[$entry['date']] = ($newSales[$entry['date']] ?? 0) + 1;
            }
        }
        ksort($newFees);

        $fees = [];
        foreach ($newFees as $date => $newFee) {
            $rows = $connection->importedItems()->whereDate('booked_on', $date)->get(['kind', 'amount', 'fee_amount']);
            $expected = $rows->where('kind', SumUpImportedItem::KIND_SALE)
                ->reduce(fn (BigDecimal $sum, SumUpImportedItem $row) => $sum->plus($row->fee_amount), $newFee);
            $feeRows = $rows->where('kind', SumUpImportedItem::KIND_FEE);
            $booked = $feeRows->reduce(fn (BigDecimal $sum, SumUpImportedItem $row) => $sum->plus($row->amount), BigDecimal::zero());
            $due = $expected->minus($booked)->toScale(2, RoundingMode::HalfUp);
            if (! $due->isPositive()) {
                continue;
            }

            $fees[] = [
                'kind' => SumUpImportedItem::KIND_FEE,
                'reference' => $feeRows->isEmpty() ? $date : $date . '+' . ($feeRows->count() + 1),
                'date' => $date,
                'amount' => (string) $due,
                'fee' => '0.00',
                'items' => [['category_id' => (int) $connection->fee_category_id, 'amount' => (string) $due, 'comment' => null]],
                'uncategorised' => false,
                // Stored data, so plain English like the other SumUp comments, not the locale of whoever ran it
                'comment' => $this->comment('SumUp fees ' . $date, $newSales[$date] . ($newSales[$date] === 1 ? ' sale' : ' sales')),
            ];
        }

        return $fees;
    }

    /**
     * Records one entry as a YAFFA transaction and marks it imported, both or neither.
     *
     * @param  array<string, mixed>  $entry
     */
    private function record(SumUpConnection $connection, array $entry): void
    {
        $user = $connection->user;
        $accountId = (int) $connection->account_entity_id;
        $isDeposit = $entry['kind'] === SumUpImportedItem::KIND_SALE;
        $payeeId = (int) ($entry['kind'] === SumUpImportedItem::KIND_FEE ? $connection->fee_payee_id : $connection->sale_payee_id);

        DB::transaction(function () use ($connection, $entry, $user, $accountId, $isDeposit, $payeeId) {
            $created = $this->creationService->create('standard', [
                'action' => 'create',
                'config_type' => 'standard',
                'transaction_type' => $isDeposit ? 'deposit' : 'withdrawal',
                'date' => $entry['date'],
                'comment' => $entry['comment'],
                'reconciled' => false,
                'schedule' => false,
                'config' => [
                    'account_from_id' => $isDeposit ? $payeeId : $accountId,
                    'account_to_id' => $isDeposit ? $accountId : $payeeId,
                    'amount_from' => $entry['amount'],
                    'amount_to' => $entry['amount'],
                ],
                'items' => $entry['items'],
            ], $user);

            $connection->importedItems()->create([
                'kind' => $entry['kind'],
                'reference' => $entry['reference'],
                'booked_on' => $entry['date'],
                'amount' => $entry['amount'],
                'fee_amount' => $entry['fee'],
                'transaction_id' => $created['transaction']->id,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $entry
     */
    private function count(array &$summary, array $entry): void
    {
        $key = match ($entry['kind']) {
            SumUpImportedItem::KIND_SALE => 'sales',
            SumUpImportedItem::KIND_REFUND => 'refunds',
            default => 'fees',
        };
        $summary[$key]++;
        $summary[$key . '_total'] = (string) BigDecimal::of($summary[$key . '_total'])->plus($entry['amount'])->toScale(2);
        if ($entry['uncategorised']) {
            $summary['uncategorised']++;
        }
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private function productNames(array $detail): string
    {
        $names = [];
        foreach ((array) ($detail['products'] ?? []) as $product) {
            if (is_array($product) && mb_trim((string) ($product['name'] ?? '')) !== '') {
                $quantity = (int) ($product['quantity'] ?? 1);
                $names[] = ($quantity > 1 ? $quantity . ' x ' : '') . mb_trim((string) $product['name']);
            }
        }

        return implode(', ', $names);
    }

    private function comment(string $head, string $tail): string
    {
        $comment = $tail === '' ? $head : $head . ': ' . $tail;

        return Str::limit($comment, self::COMMENT_LENGTH - 3);
    }

    private function money(mixed $value): BigDecimal
    {
        return BigDecimal::of(is_numeric($value) ? (string) $value : '0')->toScale(2, RoundingMode::HalfUp);
    }
}
