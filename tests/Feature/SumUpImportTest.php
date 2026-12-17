<?php

use App\Jobs\ImportSumUpTransactions;
use App\Models\AccountEntity;
use App\Models\AccountGroup;
use App\Models\Category;
use App\Models\Currency;
use App\Models\SumUpConnection;
use App\Models\SumUpImportedItem;
use App\Models\Transaction;
use App\Models\User;
use App\Services\SumUp\SumUpImportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * SumUp import: card sales become deposits into the SumUp account split by category, refunds become
 * withdrawals, and SumUp's fees one withdrawal per day. All SumUp data here is invented.
 *
 * @return array{user: User, account: AccountEntity, salePayee: AccountEntity, feePayee: AccountEntity, raffle: Category, quiz: Category, fallback: Category, fees: Category, connection: SumUpConnection}
 */
function sumUpSetup(): array
{
    $user = User::factory()->create();
    AccountGroup::factory()->for($user)->create();
    $currency = Currency::factory()->for($user)->create(['iso_code' => 'GBP', 'base' => true]);
    $account = AccountEntity::factory()->asAccount($user, ['currency_id' => $currency->id])->create(['name' => 'Card reader', 'active' => true]);
    $salePayee = AccountEntity::factory()->asPayee($user)->create(['name' => 'Event guests', 'active' => true]);
    $feePayee = AccountEntity::factory()->asPayee($user)->create(['name' => 'Card processor', 'active' => true]);
    $raffle = Category::factory()->for($user)->create(['name' => 'Raffle', 'active' => true]);
    $quiz = Category::factory()->for($user)->create(['name' => 'Quiz', 'active' => true]);
    $fallback = Category::factory()->for($user)->create(['name' => 'Other takings', 'active' => true]);
    $fees = Category::factory()->for($user)->create(['name' => 'Card fees', 'active' => true]);

    $connection = new SumUpConnection([
        'enabled' => true,
        'merchant_code' => 'MTEST01',
        'api_key' => 'sup_sk_test_invented',
        'account_entity_id' => $account->id,
        'sale_payee_id' => $salePayee->id,
        'fee_payee_id' => $feePayee->id,
        'default_category_id' => $fallback->id,
        'fee_category_id' => $fees->id,
        'category_rules' => [
            ['match' => 'raffle', 'category_id' => $raffle->id],
            ['match' => 'quiz', 'category_id' => $quiz->id],
        ],
        'import_from' => '2026-03-01',
    ]);
    $connection->user_id = $user->id;
    $connection->save();

    return compact('user', 'account', 'salePayee', 'feePayee', 'raffle', 'quiz', 'fallback', 'fees', 'connection');
}

/**
 * Fakes the SumUp API: the history list, and each transaction's detail by id.
 *
 * @param  list<array<string, mixed>>  $history
 * @param  array<string, array<string, mixed>>  $details
 */
function fakeSumUp(array $history, array $details): void
{
    // Http::fake() stacks its callbacks and the first one wins, so the fake reads the latest data
    app()->instance('sumup.fake', [$history, $details]);

    Http::fake(function (Request $request) {
        [$history, $details] = app('sumup.fake');
        $url = $request->url();
        if (str_contains($url, '/transactions/history')) {
            return Http::response(['items' => $history, 'links' => []]);
        }
        if (str_contains($url, '/v2.1/merchants/MTEST01/transactions')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            return Http::response($details[$query['id']] ?? [], isset($details[$query['id']]) ? 200 : 404);
        }

        return Http::response([], 404);
    });
}

/**
 * @return array<string, mixed>
 */
function sumUpSale(string $id, string $timestamp, float $amount, array $overrides = []): array
{
    return [
        'id' => $id,
        'transaction_code' => 'T' . mb_strtoupper($id),
        'amount' => $amount,
        'currency' => 'GBP',
        'timestamp' => $timestamp,
        'status' => 'SUCCESSFUL',
        'type' => 'PAYMENT',
        'payment_type' => 'POS',
        'product_summary' => '',
        ...$overrides,
    ];
}

function runSumUp(SumUpConnection $connection, bool $dryRun = false): array
{
    return app(SumUpImportService::class)->run($connection->fresh(), $dryRun, CarbonImmutable::parse('2026-03-10 09:00', 'Europe/London'));
}

it('records card sales split by category and one fee entry per day', function () {
    $s = sumUpSetup();
    fakeSumUp([
        sumUpSale('a1', '2026-03-02T19:10:00Z', 12.0),
        sumUpSale('a2', '2026-03-02T20:30:00Z', 5.0, ['product_summary' => 'Quiz entry']),
        // 23:30 UTC in summer time would be the next day; in March it is still 2 March in London
        sumUpSale('a3', '2026-03-02T23:30:00Z', 3.0),
    ], [
        'a1' => ['id' => 'a1', 'fee_amount' => 0.21, 'products' => [
            ['name' => 'Raffle tickets', 'quantity' => 2, 'price' => 5, 'total_price' => 10],
            ['name' => 'Spot the ball', 'quantity' => 1, 'price' => 2, 'total_price' => 2],
        ]],
        'a2' => ['id' => 'a2', 'fee_amount' => 0.09, 'products' => []],
        'a3' => ['id' => 'a3', 'fee_amount' => 0.05, 'products' => [['name' => 'Custom amount', 'quantity' => 1, 'price' => 3]]],
    ]);

    $summary = runSumUp($s['connection']);

    expect($summary)->toMatchArray(['sales' => 3, 'sales_total' => '20.00', 'fees' => 1, 'fees_total' => '0.35', 'uncategorised' => 2]);

    $deposits = Transaction::query()->where('user_id', $s['user']->id)->where('transaction_type', 'deposit')
        ->with(['config', 'transactionItems'])->orderBy('id')->get();
    expect($deposits)->toHaveCount(3);
    expect($deposits[0]->date->toDateString())->toBe('2026-03-02');
    expect($deposits[0]->config->account_from_id)->toBe($s['salePayee']->id);
    expect($deposits[0]->config->account_to_id)->toBe($s['account']->id);
    expect($deposits[0]->comment)->toStartWith('SumUp TA1');
    expect($deposits[0]->transactionItems->mapWithKeys(fn ($item) => [$item->category_id => (string) $item->amount->getAmount()->toScale(2)])->all())
        ->toEqual([$s['raffle']->id => '10.00', $s['fallback']->id => '2.00']);
    expect($deposits[1]->transactionItems->first()->category_id)->toBe($s['quiz']->id);
    expect($deposits[2]->transactionItems->first()->category_id)->toBe($s['fallback']->id);

    $fee = Transaction::query()->where('user_id', $s['user']->id)->where('transaction_type', 'withdrawal')->with(['config', 'transactionItems'])->sole();
    expect($fee->date->toDateString())->toBe('2026-03-02');
    expect((string) $fee->config->amount_from->getAmount()->toScale(2))->toBe('0.35');
    expect($fee->config->account_from_id)->toBe($s['account']->id);
    expect($fee->config->account_to_id)->toBe($s['feePayee']->id);
    expect($fee->transactionItems->sole()->category_id)->toBe($s['fees']->id);
    expect($fee->comment)->toBe('SumUp fees 2026-03-02: 3 sales');
});

it('skips cash and failed sales, and waits for pending ones', function () {
    $s = sumUpSetup();
    fakeSumUp([
        sumUpSale('c1', '2026-03-03T12:00:00Z', 7.0, ['payment_type' => 'CASH']),
        sumUpSale('f1', '2026-03-03T12:05:00Z', 8.0, ['status' => 'FAILED']),
        sumUpSale('p1', '2026-03-03T12:10:00Z', 9.0, ['status' => 'PENDING']),
    ], []);

    $summary = runSumUp($s['connection']);

    expect($summary)->toMatchArray(['sales' => 0, 'fees' => 0, 'skipped_cash' => 1, 'skipped_failed' => 1, 'waiting' => 1]);
    expect(Transaction::query()->where('user_id', $s['user']->id)->count())->toBe(0);
});

it('never records a sale twice, and tops up the fee when a late sale joins a day', function () {
    $s = sumUpSetup();
    $first = sumUpSale('a1', '2026-03-04T10:00:00Z', 10.0);
    $late = sumUpSale('a2', '2026-03-04T11:00:00Z', 20.0);
    $details = ['a1' => ['id' => 'a1', 'fee_amount' => 0.17], 'a2' => ['id' => 'a2', 'fee_amount' => 0.34]];

    fakeSumUp([$first, [...$late, 'status' => 'PENDING']], $details);
    runSumUp($s['connection']);
    fakeSumUp([$first, $late], $details);
    $summary = runSumUp($s['connection']);

    expect($summary)->toMatchArray(['sales' => 1, 'fees' => 1, 'fees_total' => '0.34']);
    expect(SumUpImportedItem::query()->where('kind', 'fee')->orderBy('id')->pluck('reference')->all())
        ->toBe(['2026-03-04', '2026-03-04+2']);
    expect(runSumUp($s['connection']))->toMatchArray(['sales' => 0, 'fees' => 0]);
    expect(Transaction::query()->where('user_id', $s['user']->id)->count())->toBe(4);
});

it('records a refund as a withdrawal back to the sale payee', function () {
    $s = sumUpSetup();
    fakeSumUp([
        sumUpSale('r1', '2026-03-05T15:00:00Z', 5.0, ['type' => 'REFUND', 'product_summary' => 'Raffle tickets']),
    ], []);

    expect(runSumUp($s['connection']))->toMatchArray(['refunds' => 1, 'refunds_total' => '5.00', 'fees' => 0]);

    $refund = Transaction::query()->where('user_id', $s['user']->id)->with(['config', 'transactionItems'])->sole();
    expect($refund->transaction_type->value)->toBe('withdrawal');
    expect($refund->config->account_from_id)->toBe($s['account']->id);
    expect($refund->config->account_to_id)->toBe($s['salePayee']->id);
    expect($refund->transactionItems->sole()->category_id)->toBe($s['raffle']->id);
});

it('writes nothing on a dry run but lists what it would record', function () {
    $s = sumUpSetup();
    fakeSumUp([sumUpSale('a1', '2026-03-06T10:00:00Z', 4.0)], ['a1' => ['id' => 'a1', 'fee_amount' => 0.07]]);

    $summary = runSumUp($s['connection'], dryRun: true);

    expect($summary['entries'])->toHaveCount(2);
    expect(Transaction::query()->where('user_id', $s['user']->id)->count())->toBe(0);
    expect(SumUpImportedItem::query()->count())->toBe(0);
    expect($s['connection']->fresh()->last_run_at)->toBeNull();
});

it('imports only whole days, from the import_from date', function () {
    $s = sumUpSetup();
    fakeSumUp([], []);

    runSumUp($s['connection']);

    Http::assertSent(function (Request $request) {
        if (! str_contains($request->url(), '/transactions/history')) {
            return false;
        }
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $request->hasHeader('Authorization', 'Bearer sup_sk_test_invented')
            && $query['oldest_time'] === '2026-03-01T00:00:00Z'
            && $query['newest_time'] === '2026-03-10T00:00:00Z';
    });
});

it('stores a SumUp error on the connection', function () {
    $s = sumUpSetup();
    Http::fake(['*' => Http::response(['message' => 'unauthorised'], 401)]);

    expect(fn () => runSumUp($s['connection']))->toThrow(App\Services\SumUp\SumUpException::class, 'SumUp did not accept the API key.');
    expect($s['connection']->fresh()->last_error)->toBe('SumUp did not accept the API key.');
});

it('saves the settings without ever returning the API key', function () {
    $s = sumUpSetup();
    $s['connection']->delete();

    $payload = [
        'enabled' => true,
        'api_key' => 'sup_sk_test_secret',
        'merchant_code' => 'mtest01',
        'account_entity_id' => $s['account']->id,
        'sale_payee_id' => $s['salePayee']->id,
        'fee_payee_id' => $s['feePayee']->id,
        'default_category_id' => $s['fallback']->id,
        'fee_category_id' => $s['fees']->id,
        'import_from' => '2026-03-01',
        'category_rules' => [['match' => ' raffle ', 'category_id' => $s['raffle']->id]],
    ];

    $response = $this->actingAs($s['user'])->putJson(route('api.v1.sumup.settings.update'), $payload)->assertOk();

    expect($response->json('settings.has_api_key'))->toBeTrue();
    expect($response->json('settings.merchant_code'))->toBe('MTEST01');
    expect($response->json('settings.category_rules'))->toBe([['match' => 'raffle', 'category_id' => $s['raffle']->id]]);
    expect($response->getContent())->not->toContain('sup_sk_test_secret');
    expect(SumUpConnection::query()->where('user_id', $s['user']->id)->sole()->api_key)->toBe('sup_sk_test_secret');

    // Saving again without a key keeps the stored one
    $this->actingAs($s['user'])->putJson(route('api.v1.sumup.settings.update'), [...$payload, 'api_key' => null])->assertOk();
    expect(SumUpConnection::query()->where('user_id', $s['user']->id)->sole()->api_key)->toBe('sup_sk_test_secret');
});

it('refuses another user\'s account and turning on without a key', function () {
    $s = sumUpSetup();
    $s['connection']->delete();
    $other = sumUpSetup();

    $this->actingAs($s['user'])->putJson(route('api.v1.sumup.settings.update'), [
        'enabled' => true,
        'merchant_code' => 'MTEST01',
        'account_entity_id' => $other['account']->id,
        'sale_payee_id' => $s['salePayee']->id,
        'fee_payee_id' => $s['feePayee']->id,
        'default_category_id' => $s['fallback']->id,
        'fee_category_id' => $s['fees']->id,
        'import_from' => '2026-03-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['account_entity_id', 'enabled']);
});

it('queues an import from the Import now button', function () {
    Queue::fake();
    $s = sumUpSetup();

    $this->actingAs($s['user'])->postJson(route('api.v1.sumup.import'))->assertStatus(202);

    Queue::assertPushed(ImportSumUpTransactions::class, fn ($job) => $job->connectionId === $s['connection']->id);
});

it('shows the settings page', function () {
    $s = sumUpSetup();

    $this->actingAs($s['user'])->get(route('user.sumup-settings'))->assertOk()->assertSee('<sum-up-settings>', false);
});
