<?php

use App\Jobs\SyncAuditorPaperless;
use App\Models\AccountBalanceCheckpoint;
use App\Models\AccountEntity;
use App\Models\AccountGroup;
use App\Models\Category;
use App\Models\Currency;
use App\Models\PaperlessDocumentLink;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use App\Services\Auditor\AuditorService;
use App\Services\Auditor\PaperlessSyncService;
use App\Services\Paperless\PaperlessException;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Auditor page: a client's YAFFA records checked against its Paperless NGX documents
 * (statements per month, artwork proofs vs invoices, spend vs supporting documents).
 */
const AUDITOR_STORAGE_PATH = 11;
const AUDITOR_STATEMENT_TYPE = 1;
const AUDITOR_PROOF_TYPE = 39;
const AUDITOR_INVOICE_TYPE = 26;
const AUDITOR_LATE_CLAIM_FIELD = 1;
const AUDITOR_ACCOUNT_FIELD = 2;
const AUDITOR_CLOSING_FIELD = 3;
const AUDITOR_COST_CENTRE_FIELD = 6;
const AUDITOR_ORDER_FIELD = 7;
const AUDITOR_YAFFA_FIELD = 9;
const AUDITOR_INBOX_TAG = 4;

/**
 * A user configured as the auditor client, with one bank account mapped to Paperless label 12345678.
 *
 * @return array{0: User, 1: AccountEntity}
 */
function auditorClient(string $email = 'client@example.test'): array
{
    // fresh(): the start date has a database default
    $user = User::factory()->create(['email' => $email])->fresh();
    AccountGroup::factory()->for($user)->create();
    Currency::factory()->for($user)->create(['base' => true]);
    $account = AccountEntity::factory()->asAccount($user)->create(['name' => 'Day to Day']);
    AccountEntity::factory()->asPayee($user)->create();

    config([
        'auditor.paperless_url' => 'https://paperless.test',
        'auditor.date_tolerance_days' => 7,
    ]);

    $user->auditorSetting()->create([
        'enabled' => true,
        'paperless_token' => 'secret-token',
        'storage_path_id' => AUDITOR_STORAGE_PATH,
        'late_claim_date_field_id' => AUDITOR_LATE_CLAIM_FIELD,
        'yaffa_ids_field_name' => 'YAFFA Transactions',
        'statement_document_type_id' => AUDITOR_STATEMENT_TYPE,
        'statement_account_field_id' => AUDITOR_ACCOUNT_FIELD,
        'statement_closing_balance_field_id' => AUDITOR_CLOSING_FIELD,
        'statement_title_prefix' => 'statement-',
        'statement_accounts' => [['label' => '12345678', 'account_entity_id' => $account->id]],
        'proof_document_type_id' => AUDITOR_PROOF_TYPE,
        'invoice_document_type_id' => AUDITOR_INVOICE_TYPE,
        'order_field_id' => AUDITOR_ORDER_FIELD,
        'cost_centre_field_id' => AUDITOR_COST_CENTRE_FIELD,
    ]);

    return [$user, $account];
}

/**
 * @param  array<int, mixed>  $customFields  fieldId => value
 * @return array<string, mixed>
 */
function paperlessDoc(int $id, string $title, int $type, string $created, array $customFields = [], string $content = '', int $storagePath = AUDITOR_STORAGE_PATH, array $tags = []): array
{
    return [
        'id' => $id,
        'title' => $title,
        'document_type' => $type,
        'correspondent' => null,
        'storage_path' => $storagePath,
        'created' => $created,
        'tags' => $tags,
        'custom_fields' => $customFields,
        'content' => $content,
    ];
}

/**
 * Paperless data in the shape AuditorService::paperlessData() returns.
 *
 * @param  list<array<string, mixed>>  $documents
 * @param  list<array<string, mixed>>  $statements
 * @return array<string, mixed>
 */
function paperlessData(array $documents = [], array $statements = []): array
{
    return [
        'documents' => $documents,
        'statements' => $statements,
        'fields' => [
            AUDITOR_ACCOUNT_FIELD => ['name' => 'Account', 'data_type' => 'select', 'options' => ['opt-5678' => '12345678', 'opt-other' => '99999999']],
            AUDITOR_COST_CENTRE_FIELD => ['name' => 'Cost centre', 'data_type' => 'select', 'options' => ['w-a' => 'NORTH', 'w-b' => 'SOUTH', 'w-s' => 'SPLIT']],
            AUDITOR_ORDER_FIELD => ['name' => 'AssociatedOrder', 'data_type' => 'integer', 'options' => []],
            AUDITOR_YAFFA_FIELD => ['name' => 'YAFFA Transactions', 'data_type' => 'string', 'options' => []],
        ],
        'tags' => [
            AUDITOR_INBOX_TAG => ['name' => 'Inbox', 'is_inbox_tag' => true],
            23 => ['name' => 'misc', 'is_inbox_tag' => false],
        ],
        'fetched_at' => '2026-11-22 12:00:00',
    ];
}

/**
 * A real (non-schedule) withdrawal from the user's account.
 */
function auditorWithdrawal(User $user, AccountEntity $account, string $date, string $amount, ?string $comment = null): Transaction
{
    // make() + save() skips the factory's afterCreating hook, which adds random items and tags
    $transaction = Transaction::factory()->for($user)->withdrawal($user)->make(['date' => $date, 'comment' => $comment]);
    $transaction->save();
    $transaction->config->update(['account_from_id' => $account->id, 'amount_from' => $amount, 'amount_to' => $amount]);

    return $transaction->fresh();
}

/**
 * Fake the Paperless API: documents of the storage path, statements, custom fields, tags, and
 * bulk edits (accepted with $bulkEditStatus; see bulkEdits()).
 *
 * @param  list<array<string, mixed>>  $documents
 */
function fakePaperless(array $documents, bool $inboxVisible = true, int $bulkEditStatus = 200): void
{
    Http::fake(function (Request $request) use ($documents, $inboxVisible, $bulkEditStatus) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if (str_ends_with($path, '/api/documents/bulk_edit/')) {
            return Http::response(['result' => 'OK'], $bulkEditStatus);
        }

        if (str_ends_with($path, '/api/custom_fields/')) {
            return Http::response(['next' => null, 'results' => [
                ['id' => AUDITOR_ORDER_FIELD, 'name' => 'AssociatedOrder', 'data_type' => 'integer', 'extra_data' => ['select_options' => []]],
                ['id' => AUDITOR_YAFFA_FIELD, 'name' => 'YAFFA Transactions', 'data_type' => 'string', 'extra_data' => ['select_options' => []]],
            ]]);
        }

        if (str_ends_with($path, '/api/tags/')) {
            return Http::response(['next' => null, 'results' => array_values(array_filter([
                $inboxVisible ? ['id' => AUDITOR_INBOX_TAG, 'name' => 'Inbox', 'is_inbox_tag' => true] : null,
                ['id' => 23, 'name' => 'misc', 'is_inbox_tag' => false],
            ]))]);
        }

        $results = array_values(array_filter($documents, fn (array $document) => isset($query['storage_path__id'])
            ? $document['storage_path'] === (int) $query['storage_path__id']
            : $document['document_type'] === (int) $query['document_type__id']));

        return Http::response(['next' => null, 'results' => array_map(fn (array $document) => [
            ...$document,
            'custom_fields' => collect($document['custom_fields'])->map(fn ($value, $field) => ['field' => $field, 'value' => $value])->values()->all(),
        ], $results)]);
    });
}

/**
 * The bulk edits sent to Paperless, as [method, documents, parameters].
 *
 * @return list<array{0: string, 1: list<int>, 2: array<string, mixed>}>
 */
function bulkEdits(): array
{
    return Http::recorded()
        ->filter(fn (array $pair) => str_ends_with((string) parse_url($pair[0]->url(), PHP_URL_PATH), '/api/documents/bulk_edit/'))
        ->map(fn (array $pair) => json_decode($pair[0]->body(), true))
        ->map(fn (array $body) => [$body['method'], $body['documents'], $body['parameters']])
        ->values()
        ->all();
}

beforeEach(function () {
    Cache::flush();
});

it('is not available to users who are not an auditor client', function () {
    auditorClient('client@example.test');
    $other = User::factory()->create();

    $this->actingAs($other)->get(route('reports.auditor'))->assertNotFound();
    $this->actingAs($other)->post(route('reports.auditor.links.store'), [])->assertNotFound();
});

it('is not available when the client has no token', function () {
    [$user] = auditorClient();
    $user->auditorSetting()->update(['paperless_token' => null]);

    $this->actingAs($user)->get(route('reports.auditor'))->assertNotFound();
});

it('shows the audit for the client with data from Paperless', function () {
    [$user, $account] = auditorClient();
    fakePaperless([
        paperlessDoc(10, 'statement-12345678-2026-10-01', AUDITOR_STATEMENT_TYPE, '2026-10-02', [AUDITOR_ACCOUNT_FIELD => 'opt-5678']),
        paperlessDoc(20, 'Order-10001-', AUDITOR_PROOF_TYPE, '2026-10-25', [AUDITOR_ORDER_FIELD => 10001]),
    ]);
    auditorWithdrawal($user, $account, '2026-10-25', '219.50', '10001');

    $this->actingAs($user)
        ->get(route('reports.auditor', ['from' => '2026-10-01', 'to' => '2026-10-31']))
        ->assertOk()
        ->assertSee($user->name)
        ->assertSee('statement-12345678-2026-10-01')
        ->assertSee('https://paperless.test/documents/20/details', false)
        ->assertSee(__('No invoice'));

    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Token secret-token'));
});

it('shows an error instead of the audit when Paperless cannot be read', function () {
    [$user] = auditorClient();
    Http::fake(['*' => Http::response(['detail' => 'Invalid token.'], 401)]);

    $this->actingAs($user)
        ->get(route('reports.auditor'))
        ->assertOk()
        ->assertSee(__('Paperless could not be read.'));
});

it('checks every month for a checkpoint and a statement', function () {
    [$user, $account] = auditorClient();
    $client = app(AuditorService::class)->clientFor($user);

    foreach (['2026-08-01' => '100.00', '2026-09-01' => '200.00', '2026-10-01' => '300.00'] as $date => $balance) {
        AccountBalanceCheckpoint::factory()->for($user)->create([
            'account_entity_id' => $account->id, 'checkpoint_date' => $date, 'balance' => $balance, 'checkpoint_type' => 'cash',
        ]);
    }

    $data = paperlessData(statements: [
        // August: title date wins over the scan date in "created"
        paperlessDoc(1, 'statement-12345678-2026-08-01', AUDITOR_STATEMENT_TYPE, '2026-07-30', [AUDITOR_ACCOUNT_FIELD => 'opt-5678']),
        // October: only in another storage path, and with a different closing balance in November
        paperlessDoc(2, 'statement-12345678-2026-10-01', AUDITOR_STATEMENT_TYPE, '2026-10-02', [], '', 8),
        paperlessDoc(3, 'statement-12345678-2026-11-01', AUDITOR_STATEMENT_TYPE, '2026-11-02', [AUDITOR_CLOSING_FIELD => 'GBP123.45']),
        // Another account's statement is ignored
        paperlessDoc(4, 'statement-99999999-2026-09-01', AUDITOR_STATEMENT_TYPE, '2026-09-01', [AUDITOR_ACCOUNT_FIELD => 'opt-other']),
    ]);

    AccountBalanceCheckpoint::factory()->for($user)->create([
        'account_entity_id' => $account->id, 'checkpoint_date' => '2026-11-01', 'balance' => '999.00', 'checkpoint_type' => 'cash',
    ]);

    $rows = collect(app(AuditorService::class)->statementChecks($user, $client, $data, Carbon::parse('2026-07-01'), Carbon::parse('2026-11-30')))
        ->keyBy('month');

    expect($rows['2026-07']['status'])->toBe('missing_both')
        ->and($rows['2026-08']['status'])->toBe('ok')
        ->and($rows['2026-09']['status'])->toBe('missing_statement')
        ->and($rows['2026-10']['status'])->toBe('misfiled')
        ->and($rows['2026-10']['level'])->toBe('warning')
        ->and($rows['2026-11']['status'])->toBe('balance_mismatch')
        ->and($rows['2026-08']['account_name'])->toBe('Day to Day');
});

it('checks every artwork proof against its invoice', function () {
    [$user] = auditorClient();
    $client = app(AuditorService::class)->clientFor($user);

    $data = paperlessData([
        // 100: matching invoice
        paperlessDoc(1, 'Order-100-', AUDITOR_PROOF_TYPE, '2026-10-01', [AUDITOR_ORDER_FIELD => 100, AUDITOR_COST_CENTRE_FIELD => 'w-a']),
        paperlessDoc(2, 'OrderConfirmation-100', AUDITOR_INVOICE_TYPE, '2026-10-01', [AUDITOR_ORDER_FIELD => 100, AUDITOR_COST_CENTRE_FIELD => 'w-a']),
        // 200: cost centre differs, date 3 days apart
        paperlessDoc(3, 'Order-200-', AUDITOR_PROOF_TYPE, '2026-10-05', [AUDITOR_ORDER_FIELD => 200, AUDITOR_COST_CENTRE_FIELD => 'w-b']),
        paperlessDoc(4, 'OrderConfirmation-200', AUDITOR_INVOICE_TYPE, '2026-10-02', [AUDITOR_ORDER_FIELD => 200, AUDITOR_COST_CENTRE_FIELD => 'w-a']),
        // 300: no invoice
        paperlessDoc(5, 'Order-300-', AUDITOR_PROOF_TYPE, '2026-10-06', [AUDITOR_ORDER_FIELD => 300, AUDITOR_COST_CENTRE_FIELD => 'w-a']),
        // no order number
        paperlessDoc(6, 'Proof without order', AUDITOR_PROOF_TYPE, '2026-10-07'),
        // 400: invoice 20 days away
        paperlessDoc(7, 'Order-400-', AUDITOR_PROOF_TYPE, '2026-10-08', [AUDITOR_ORDER_FIELD => 400, AUDITOR_COST_CENTRE_FIELD => 'w-a']),
        paperlessDoc(8, 'OrderConfirmation-400', AUDITOR_INVOICE_TYPE, '2026-10-28', [AUDITOR_ORDER_FIELD => 400, AUDITOR_COST_CENTRE_FIELD => 'w-a']),
        // 500: invoice without a proof
        paperlessDoc(9, 'OrderConfirmation-500', AUDITOR_INVOICE_TYPE, '2026-10-10', [AUDITOR_ORDER_FIELD => 500]),
        // proof outside the range
        paperlessDoc(10, 'Order-600-', AUDITOR_PROOF_TYPE, '2026-01-01', [AUDITOR_ORDER_FIELD => 600]),
    ]);

    $result = app(AuditorService::class)->proofChecks($client, $data, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'));
    $byProof = collect($result['proofs'])->keyBy(fn (array $row) => $row['proof']['id']);
    $codes = fn (int $id) => array_column($byProof[$id]['issues'], 'code');

    expect($byProof)->toHaveCount(5)
        ->and($codes(1))->toBe([])
        ->and($byProof[1]['level'])->toBe('ok')
        ->and($byProof[1]['proof']['cost_centre'])->toBe('NORTH')
        ->and($codes(3))->toBe(['cost_centre_mismatch', 'date_close'])
        ->and($byProof[3]['invoice']['gap_days'])->toBe(3)
        ->and($codes(5))->toBe(['no_invoice'])
        ->and($codes(6))->toBe(['no_order'])
        ->and($codes(7))->toBe(['date_mismatch'])
        ->and(array_column($result['invoices_without_proof'], 'id'))->toBe([9])
        ->and($result['proofs'][0]['level'])->toBe('danger');
});

it('accepts any proof cost centre for an invoice tagged as split', function () {
    [$user] = auditorClient();
    $client = app(AuditorService::class)->clientFor($user);

    $data = paperlessData([
        // 700: one split invoice for proofs in two cost centres; a proof without a cost centre is still a warning
        paperlessDoc(1, 'OrderConfirmation-700', AUDITOR_INVOICE_TYPE, '2026-10-01', [AUDITOR_ORDER_FIELD => 700, AUDITOR_COST_CENTRE_FIELD => 'w-s']),
        paperlessDoc(2, 'Order-700-a', AUDITOR_PROOF_TYPE, '2026-10-01', [AUDITOR_ORDER_FIELD => 700, AUDITOR_COST_CENTRE_FIELD => 'w-a']),
        paperlessDoc(3, 'Order-700-b', AUDITOR_PROOF_TYPE, '2026-10-01', [AUDITOR_ORDER_FIELD => 700, AUDITOR_COST_CENTRE_FIELD => 'w-b']),
        paperlessDoc(4, 'Order-700-none', AUDITOR_PROOF_TYPE, '2026-10-01', [AUDITOR_ORDER_FIELD => 700]),
        // 800: an invoice in the proof's own cost centre wins over a split one
        paperlessDoc(5, 'OrderConfirmation-800-split', AUDITOR_INVOICE_TYPE, '2026-10-02', [AUDITOR_ORDER_FIELD => 800, AUDITOR_COST_CENTRE_FIELD => 'w-s']),
        paperlessDoc(6, 'OrderConfirmation-800-a', AUDITOR_INVOICE_TYPE, '2026-10-04', [AUDITOR_ORDER_FIELD => 800, AUDITOR_COST_CENTRE_FIELD => 'w-a']),
        paperlessDoc(7, 'Order-800-', AUDITOR_PROOF_TYPE, '2026-10-02', [AUDITOR_ORDER_FIELD => 800, AUDITOR_COST_CENTRE_FIELD => 'w-a']),
    ]);

    $byProof = collect(app(AuditorService::class)->proofChecks($client, $data, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'))['proofs'])
        ->keyBy(fn (array $row) => $row['proof']['id']);

    expect(array_column($byProof[2]['issues'], 'code'))->toBe(['cost_centre_split'])
        ->and($byProof[2]['level'])->toBe('ok')
        ->and($byProof[2]['invoice']['split'])->toBeTrue()
        ->and($byProof[3]['level'])->toBe('ok')
        ->and(array_column($byProof[4]['issues'], 'code'))->toBe(['cost_centre_missing'])
        ->and($byProof[7]['invoice']['id'])->toBe(6)
        ->and($byProof[7]['invoice']['split'])->toBeFalse();
});

it('matches spend to documents by link, order number and title, and suggests documents by amount', function () {
    [$user, $account] = auditorClient();
    $client = app(AuditorService::class)->clientFor($user);

    $byOrder = auditorWithdrawal($user, $account, '2026-10-25', '219.50', '10001');
    $byTitle = auditorWithdrawal($user, $account, '2026-10-10', '50.00', 'inv 65100272368');
    $linked = auditorWithdrawal($user, $account, '2026-10-12', '12.00');
    $suggested = auditorWithdrawal($user, $account, '2026-10-15', '1234.56');
    $nothing = auditorWithdrawal($user, $account, '2026-10-20', '77.00');
    $outside = auditorWithdrawal($user, $account, '2026-09-01', '5.00');

    PaperlessDocumentLink::create(['user_id' => $user->id, 'transaction_id' => $linked->id, 'paperless_document_id' => 3]);

    $data = paperlessData([
        paperlessDoc(1, 'OrderConfirmation-10001', AUDITOR_INVOICE_TYPE, '2026-10-25', [AUDITOR_ORDER_FIELD => 10001], 'Total £219.50'),
        paperlessDoc(2, 'Invoice 65100272368 2026-09-16', AUDITOR_INVOICE_TYPE, '2026-10-09'),
        paperlessDoc(3, 'Receipt', AUDITOR_INVOICE_TYPE, '2026-10-12', [], 'Total 1,234.56'),
        paperlessDoc(4, 'Printer invoice', AUDITOR_INVOICE_TYPE, '2026-10-17', [], 'Amount due £1,234.56'),
        paperlessDoc(5, 'Too far away', AUDITOR_INVOICE_TYPE, '2026-11-30', [], '1234.56'),
        paperlessDoc(6, 'Different amount', AUDITOR_INVOICE_TYPE, '2026-10-15', [], '11234.56 and 1234.567'),
        // statements are never evidence for spend
        paperlessDoc(7, 'statement-12345678-2026-10-01', AUDITOR_STATEMENT_TYPE, '2026-10-15', [], '1234.56'),
    ]);

    $rows = collect(app(AuditorService::class)->spendChecks($user, $client, $data, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31')))
        ->keyBy('id');

    expect($rows)->toHaveCount(5)
        ->and($rows->has($outside->id))->toBeFalse()
        ->and($rows[$byOrder->id]['status'])->toBe('matched')
        ->and(array_column($rows[$byOrder->id]['documents'], 'id'))->toBe([1])
        ->and($rows[$byOrder->id]['documents'][0]['via'])->toBe('reference')
        ->and(array_column($rows[$byTitle->id]['documents'], 'id'))->toBe([2])
        ->and($rows[$linked->id]['documents'][0]['via'])->toBe('link')
        ->and($rows[$suggested->id]['status'])->toBe('unmatched')
        // doc 3 also contains the amount but is already linked to another withdrawal
        ->and(array_column($rows[$suggested->id]['suggestions'], 'id'))->toBe([4])
        ->and($rows[$nothing->id]['suggestions'])->toBe([]);
});

it('links a document of the storage path to a withdrawal and unlinks it', function () {
    [$user, $account] = auditorClient();
    fakePaperless([
        paperlessDoc(42, 'Receipt', AUDITOR_INVOICE_TYPE, '2026-10-12'),
        paperlessDoc(43, 'Someone else', AUDITOR_INVOICE_TYPE, '2026-10-12', [], '', 99),
    ]);
    $transaction = auditorWithdrawal($user, $account, '2026-10-12', '12.00');

    $this->actingAs($user)
        ->from(route('reports.auditor'))
        ->post(route('reports.auditor.links.store'), ['transaction_id' => $transaction->id, 'paperless_document_id' => 42])
        ->assertRedirect(route('reports.auditor'));

    $link = PaperlessDocumentLink::sole();
    expect($link->transaction_id)->toBe($transaction->id)
        ->and($link->paperless_document_id)->toBe(42)
        ->and($link->user_id)->toBe($user->id);

    // a document outside the storage path is refused
    $this->actingAs($user)
        ->post(route('reports.auditor.links.store'), ['transaction_id' => $transaction->id, 'paperless_document_id' => 43])
        ->assertSessionHasErrors('paperless_document_id');

    $this->actingAs($user)
        ->delete(route('reports.auditor.links.destroy', $link))
        ->assertRedirect();

    expect(PaperlessDocumentLink::count())->toBe(0);
});

it('does not link or unlink another user\'s transactions', function () {
    [$user] = auditorClient();
    fakePaperless([paperlessDoc(42, 'Receipt', AUDITOR_INVOICE_TYPE, '2026-10-12')]);

    $other = User::factory()->create();
    AccountGroup::factory()->for($other)->create();
    Currency::factory()->for($other)->create(['base' => true]);
    $otherAccount = AccountEntity::factory()->asAccount($other)->create();
    AccountEntity::factory()->asPayee($other)->create();
    $otherTransaction = auditorWithdrawal($other, $otherAccount, '2026-10-12', '12.00');

    $this->actingAs($user)
        ->post(route('reports.auditor.links.store'), ['transaction_id' => $otherTransaction->id, 'paperless_document_id' => 42])
        ->assertSessionHasErrors('transaction_id');

    $otherLink = PaperlessDocumentLink::create(['user_id' => $other->id, 'transaction_id' => $otherTransaction->id, 'paperless_document_id' => 42]);

    $this->actingAs($user)
        ->delete(route('reports.auditor.links.destroy', $otherLink))
        ->assertNotFound();

    expect(PaperlessDocumentLink::count())->toBe(1);
});

it('finds reference numbers of four or more digits, but not years', function () {
    expect(app(AuditorService::class)->references('Order 10001 for 2026-08-18, INV-0472, 123 and 1999'))->toBe(['10001', '472']);
});

/**
 * A withdrawal with one line per [amount, comment] pair.
 *
 * @param  list<array{0: string, 1: string|null}>  $lines
 * @return array{0: Transaction, 1: list<TransactionItem>}
 */
function auditorMultiLineWithdrawal(User $user, AccountEntity $account, string $date, array $lines, ?string $comment = null): array
{
    $total = number_format(array_sum(array_map(fn (array $line) => (float) $line[0], $lines)), 2, '.', '');
    $transaction = auditorWithdrawal($user, $account, $date, $total, $comment);
    $category = Category::factory()->for($user)->create(['name' => 'Broadband']);

    $items = array_map(fn (array $line) => TransactionItem::factory()->create([
        'transaction_id' => $transaction->id,
        'category_id' => $category->id,
        'amount' => $line[0],
        'comment' => $line[1],
    ]), $lines);

    return [$transaction, $items];
}

it('needs a document for every line of a withdrawal, using the Late Claim Date', function () {
    [$user, $account] = auditorClient();
    $client = app(AuditorService::class)->clientFor($user);

    [$transaction, $items] = auditorMultiLineWithdrawal($user, $account, '2026-08-10', [
        ['19.00', '555000000003 2025-08-18'],
        ['21.00', null],
        ['0.21', 'Letter'],
    ], 'Office Broadband Costs 2026-08-18 till 2026-07-06');
    PaperlessDocumentLink::create(['user_id' => $user->id, 'transaction_id' => $transaction->id, 'transaction_item_id' => $items[2]->id, 'paperless_document_id' => 3]);

    $data = paperlessData([
        // invoice dated a year before the payment, claimed late
        paperlessDoc(1, '555000000003', AUDITOR_INVOICE_TYPE, '2025-08-05', [AUDITOR_LATE_CLAIM_FIELD => '2026-08-07'], 'Total £19.00'),
        // filed with the statement document type, but not a statement of an audited account
        paperlessDoc(2, '555000000013', AUDITOR_STATEMENT_TYPE, '2026-06-16', [AUDITOR_LATE_CLAIM_FIELD => '2026-08-07'], 'Total £21.00'),
        paperlessDoc(3, 'Royal Mail receipt', AUDITOR_INVOICE_TYPE, '2026-08-01'),
        // an audited account's statement is never evidence, even when it contains the amount
        paperlessDoc(4, 'statement-12345678-2026-08-01', AUDITOR_STATEMENT_TYPE, '2026-08-09', [], '21.00'),
        // created long ago and no Late Claim Date: not suggested
        paperlessDoc(5, 'Old invoice', AUDITOR_INVOICE_TYPE, '2025-06-16', [], 'Total £21.00'),
    ]);

    $row = collect(app(AuditorService::class)->spendChecks($user, $client, $data, Carbon::parse('2026-08-01'), Carbon::parse('2026-08-31')))
        ->firstWhere('id', $transaction->id);
    $lines = collect($row['items'])->keyBy('id');

    expect($row['status'])->toBe('partial')
        // the years in the transaction comment are not references
        ->and($row['documents'])->toBe([])
        ->and($row['suggestions'])->toBe([])
        ->and($lines[$items[0]->id]['covered_by'])->toBe('item')
        ->and($lines[$items[0]->id]['documents'][0]['id'])->toBe(1)
        ->and($lines[$items[0]->id]['documents'][0]['late_claim_date'])->toBe('2026-08-07')
        ->and($lines[$items[1]->id]['covered_by'])->toBeNull()
        ->and(array_column($lines[$items[1]->id]['suggestions'], 'id'))->toBe([2])
        ->and($lines[$items[2]->id]['covered_by'])->toBe('item')
        ->and($lines[$items[2]->id]['documents'][0]['via'])->toBe('link');

    // a document for the whole transaction covers the remaining line
    PaperlessDocumentLink::create(['user_id' => $user->id, 'transaction_id' => $transaction->id, 'paperless_document_id' => 2]);

    $row = collect(app(AuditorService::class)->spendChecks($user, $client, $data, Carbon::parse('2026-08-01'), Carbon::parse('2026-08-31')))
        ->firstWhere('id', $transaction->id);

    expect($row['status'])->toBe('matched')
        ->and(collect($row['items'])->firstWhere('id', $items[1]->id)['covered_by'])->toBe('transaction');
});

it('links a document to one line of a withdrawal', function () {
    [$user, $account] = auditorClient();
    fakePaperless([paperlessDoc(42, 'Receipt', AUDITOR_INVOICE_TYPE, '2026-08-01')]);
    [$transaction, $items] = auditorMultiLineWithdrawal($user, $account, '2026-08-10', [['19.00', null], ['21.00', null]]);
    [$otherTransaction, $otherItems] = auditorMultiLineWithdrawal($user, $account, '2026-08-11', [['5.00', null], ['6.00', null]]);

    $this->actingAs($user)
        ->post(route('reports.auditor.links.store'), ['transaction_id' => $transaction->id, 'transaction_item_id' => $items[1]->id, 'paperless_document_id' => 42])
        ->assertSessionHasNoErrors();

    expect(PaperlessDocumentLink::sole()->transaction_item_id)->toBe($items[1]->id);

    // a line of another transaction is refused
    $this->actingAs($user)
        ->post(route('reports.auditor.links.store'), ['transaction_id' => $transaction->id, 'transaction_item_id' => $otherItems[0]->id, 'paperless_document_id' => 42])
        ->assertSessionHasErrors('transaction_item_id');

    expect(PaperlessDocumentLink::count())->toBe(1);
});

it('shows each line of a withdrawal with its document or a way to link one', function () {
    [$user, $account] = auditorClient();
    fakePaperless([paperlessDoc(1, '555000000003', AUDITOR_INVOICE_TYPE, '2025-08-05', [AUDITOR_LATE_CLAIM_FIELD => '2026-08-07'])]);
    [$transaction, $items] = auditorMultiLineWithdrawal($user, $account, '2026-08-10', [['19.00', '555000000003'], ['0.21', 'Letter']]);

    $this->actingAs($user)
        ->get(route('reports.auditor', ['from' => '2026-08-01', 'to' => '2026-08-31']))
        ->assertOk()
        ->assertSee('data-transaction-id="' . $transaction->id . '" data-status="partial"', false)
        ->assertSee('name="transaction_item_id" value="' . $items[1]->id . '"', false)
        ->assertSee(__('No document for this line'))
        // the line with a document can take one more, folded away; the transaction has none of its own
        // (the page also embeds every translation, so check the rendered label, not the bare text)
        ->assertSee('name="transaction_item_id" value="' . $items[0]->id . '"', false)
        ->assertSee('<summary class="text-muted">' . e(__('Add another document')) . '</summary>', false)
        ->assertDontSee('<summary class="text-muted">' . e(__('Add another document for the whole transaction')) . '</summary>', false);
});

it('links a second document, such as a rebate, to a transaction that already has one', function () {
    [$user, $account] = auditorClient();
    fakePaperless([
        paperlessDoc(42, 'Parking receipt', AUDITOR_INVOICE_TYPE, '2026-09-22'),
        paperlessDoc(43, 'Parking discount', AUDITOR_INVOICE_TYPE, '2026-09-22'),
    ]);
    // one line for the net cost: the receipt's amount less the discount
    $transaction = auditorWithdrawal($user, $account, '2026-09-22', '76.68');
    $category = Category::factory()->for($user)->create(['name' => 'Conferences']);
    TransactionItem::factory()->create(['transaction_id' => $transaction->id, 'category_id' => $category->id, 'amount' => '76.68']);
    PaperlessDocumentLink::create(['user_id' => $user->id, 'transaction_id' => $transaction->id, 'paperless_document_id' => 42]);
    $page = route('reports.auditor', ['from' => '2026-09-01', 'to' => '2026-09-30', 'show_matched' => 1]);

    $this->actingAs($user)
        ->get($page)
        ->assertOk()
        ->assertSee('data-transaction-id="' . $transaction->id . '" data-status="matched"', false)
        ->assertSee('<summary class="text-muted">' . e(__('Add another document')) . '</summary>', false)
        ->assertSee('name="transaction_id" value="' . $transaction->id . '"', false);

    $this->actingAs($user)
        ->from($page)
        ->post(route('reports.auditor.links.store'), ['transaction_id' => $transaction->id, 'paperless_document_id' => 43])
        ->assertRedirect($page);

    expect(PaperlessDocumentLink::where('transaction_id', $transaction->id)->orderBy('paperless_document_id')->pluck('paperless_document_id')->all())
        ->toBe([42, 43]);

    $this->actingAs($user)
        ->get($page)
        ->assertSee('Parking receipt')
        ->assertSee('Parking discount');
});

it('plans the YAFFA ids and Inbox tag for every document', function () {
    [$user, $account] = auditorClient();
    $client = app(AuditorService::class)->clientFor($user);

    $a = auditorWithdrawal($user, $account, '2026-10-25', '219.50', '10001');
    $b = auditorWithdrawal($user, $account, '2026-10-26', '10.00');
    $c = auditorWithdrawal($user, $account, '2026-10-27', '20.00');
    foreach ([$c, $b] as $transaction) {
        PaperlessDocumentLink::create(['user_id' => $user->id, 'transaction_id' => $transaction->id, 'paperless_document_id' => 2]);
    }

    $data = paperlessData([
        paperlessDoc(1, 'OrderConfirmation-10001', AUDITOR_INVOICE_TYPE, '2026-10-25', [AUDITOR_ORDER_FIELD => 10001], '', AUDITOR_STORAGE_PATH, [23, AUDITOR_INBOX_TAG]),
        paperlessDoc(2, 'Receipt', AUDITOR_INVOICE_TYPE, '2026-10-26', [], '', AUDITOR_STORAGE_PATH, [AUDITOR_INBOX_TAG]),
        // no longer supports anything: the stale value goes, the Inbox tag stays
        paperlessDoc(3, 'Old', AUDITOR_INVOICE_TYPE, '2026-10-01', [AUDITOR_YAFFA_FIELD => '999'], '', AUDITOR_STORAGE_PATH, [AUDITOR_INBOX_TAG]),
        // already up to date
        paperlessDoc(4, 'Order-10001-', AUDITOR_PROOF_TYPE, '2026-10-25', [AUDITOR_ORDER_FIELD => 10001, AUDITOR_YAFFA_FIELD => (string) $a->id]),
        // unmatched with an Inbox tag: left alone
        paperlessDoc(5, 'Unmatched', AUDITOR_INVOICE_TYPE, '2026-10-01', [], '', AUDITOR_STORAGE_PATH, [AUDITOR_INBOX_TAG]),
    ]);

    $plan = collect(app(PaperlessSyncService::class)->plan($user, $client, $data))->keyBy('id');
    $ids = [$b->id, $c->id];
    sort($ids);

    expect($plan->keys()->sort()->values()->all())->toBe([1, 2, 3])
        ->and($plan[1]['desired'])->toBe((string) $a->id)
        ->and($plan[1]['remove_inbox'])->toBe([AUDITOR_INBOX_TAG])
        ->and($plan[2]['desired'])->toBe(implode(',', $ids))
        ->and($plan[3]['current'])->toBe('999')
        ->and($plan[3]['desired'])->toBeNull()
        ->and($plan[3]['remove_inbox'])->toBe([]);
});

it('prepares the sync preview on the queue and shows it when ready', function () {
    [$user, $account] = auditorClient();
    auditorWithdrawal($user, $account, '2026-10-25', '219.50', '10001');
    fakePaperless([
        paperlessDoc(1, 'OrderConfirmation-10001', AUDITOR_INVOICE_TYPE, '2026-10-25', [AUDITOR_ORDER_FIELD => 10001], '', AUDITOR_STORAGE_PATH, [AUDITOR_INBOX_TAG]),
        paperlessDoc(3, 'Old', AUDITOR_INVOICE_TYPE, '2026-10-01', [AUDITOR_YAFFA_FIELD => '999']),
    ]);
    Queue::fake();

    $this->actingAs($user)
        ->get(route('reports.auditor.sync'))
        ->assertOk()
        ->assertSee('data-state="queued"', false);

    Queue::assertPushedOn('auditor', SyncAuditorPaperless::class, fn (SyncAuditorPaperless $job) => $job->mode === SyncAuditorPaperless::MODE_PREVIEW && $job->userId === $user->id);

    // a second visit while it is queued does not queue it again
    $this->actingAs($user)->get(route('reports.auditor.sync'))->assertOk();
    Queue::assertPushed(SyncAuditorPaperless::class, 1);

    app()->call([new SyncAuditorPaperless($user->id, SyncAuditorPaperless::MODE_PREVIEW), 'handle']);

    $this->actingAs($user)
        ->get(route('reports.auditor.sync'))
        ->assertOk()
        ->assertSee('data-document-id="1"', false)
        ->assertSee('data-document-id="3"', false)
        ->assertSee('dusk="button-auditor-sync-apply"', false)
        ->assertDontSee('dusk="auditor-sync-no-inbox"', false);

    // the preview writes nothing
    expect(bulkEdits())->toBe([]);
});

it('applies the sync on the queue with bulk edits', function () {
    [$user, $account] = auditorClient();
    $a = auditorWithdrawal($user, $account, '2026-10-25', '219.50', '10001');
    fakePaperless([
        paperlessDoc(1, 'OrderConfirmation-10001', AUDITOR_INVOICE_TYPE, '2026-10-25', [AUDITOR_ORDER_FIELD => 10001], '', AUDITOR_STORAGE_PATH, [AUDITOR_INBOX_TAG]),
        paperlessDoc(2, 'Order-10001-', AUDITOR_PROOF_TYPE, '2026-10-25', [AUDITOR_ORDER_FIELD => 10001], '', AUDITOR_STORAGE_PATH, [AUDITOR_INBOX_TAG, 23]),
        paperlessDoc(3, 'Old', AUDITOR_INVOICE_TYPE, '2026-10-01', [AUDITOR_YAFFA_FIELD => '999']),
    ]);
    Queue::fake();

    $this->actingAs($user)
        ->post(route('reports.auditor.sync.apply'))
        ->assertRedirect(route('reports.auditor.sync'));

    Queue::assertPushedOn('auditor', SyncAuditorPaperless::class, fn (SyncAuditorPaperless $job) => $job->mode === SyncAuditorPaperless::MODE_APPLY);
    expect(bulkEdits())->toBe([]);

    app()->call([new SyncAuditorPaperless($user->id, SyncAuditorPaperless::MODE_APPLY), 'handle']);

    expect(bulkEdits())->toBe([
        ['modify_custom_fields', [1, 2], ['add_custom_fields' => [(string) AUDITOR_YAFFA_FIELD => (string) $a->id], 'remove_custom_fields' => []]],
        ['modify_custom_fields', [3], ['add_custom_fields' => [], 'remove_custom_fields' => [AUDITOR_YAFFA_FIELD]]],
        ['remove_tag', [1, 2], ['tag' => AUDITOR_INBOX_TAG]],
    ]);

    $this->actingAs($user)
        ->get(route('reports.auditor.sync'))
        ->assertOk()
        ->assertSee('dusk="auditor-sync-done"', false)
        ->assertSee(trans_choice(':count Paperless document updated|:count Paperless documents updated', 3, ['count' => 3]));
});

it('shows why a sync failed', function () {
    [$user, $account] = auditorClient();
    auditorWithdrawal($user, $account, '2026-10-25', '219.50', '10001');
    fakePaperless([
        paperlessDoc(1, 'OrderConfirmation-10001', AUDITOR_INVOICE_TYPE, '2026-10-25', [AUDITOR_ORDER_FIELD => 10001]),
    ], bulkEditStatus: 403);

    $job = new SyncAuditorPaperless($user->id, SyncAuditorPaperless::MODE_APPLY);
    try {
        app()->call([$job, 'handle']);
    } catch (PaperlessException $e) {
        $job->failed($e);
    }

    $this->actingAs($user)
        ->get(route('reports.auditor.sync'))
        ->assertOk()
        ->assertSee('dusk="auditor-sync-error"', false)
        ->assertSee('HTTP 403');
});

it('queues the preview again when a queued one was lost', function () {
    [$user] = auditorClient();
    Queue::fake();
    app(PaperlessSyncService::class)->setStatus($user->id, ['mode' => 'preview', 'state' => 'queued']);

    $this->travel(31)->minutes();
    $this->actingAs($user)->post(route('reports.auditor.sync.prepare'))->assertRedirect(route('reports.auditor.sync'));

    Queue::assertPushed(SyncAuditorPaperless::class, 1);
});

it('warns that Inbox tags stay when the token cannot see them', function () {
    [$user, $account] = auditorClient();
    auditorWithdrawal($user, $account, '2026-10-25', '219.50', '10001');
    fakePaperless([
        paperlessDoc(1, 'OrderConfirmation-10001', AUDITOR_INVOICE_TYPE, '2026-10-25', [AUDITOR_ORDER_FIELD => 10001], '', AUDITOR_STORAGE_PATH, [AUDITOR_INBOX_TAG]),
    ], inboxVisible: false);

    app()->call([new SyncAuditorPaperless($user->id, SyncAuditorPaperless::MODE_PREVIEW), 'handle']);

    $this->actingAs($user)
        ->get(route('reports.auditor.sync'))
        ->assertOk()
        ->assertSee('dusk="auditor-sync-no-inbox"', false);

    app()->call([new SyncAuditorPaperless($user->id, SyncAuditorPaperless::MODE_APPLY), 'handle']);

    expect(array_column(bulkEdits(), 0))->toBe(['modify_custom_fields']);
});

it('queues an update of the document in Paperless when it is linked', function () {
    [$user, $account] = auditorClient();
    $transaction = auditorWithdrawal($user, $account, '2026-10-12', '12.00');
    fakePaperless([paperlessDoc(42, 'Receipt', AUDITOR_INVOICE_TYPE, '2026-10-12', [], '', AUDITOR_STORAGE_PATH, [AUDITOR_INBOX_TAG])]);
    Queue::fake();

    $this->actingAs($user)
        ->post(route('reports.auditor.links.store'), ['transaction_id' => $transaction->id, 'paperless_document_id' => 42])
        ->assertSessionHasNoErrors();

    Queue::assertPushedOn('auditor', SyncAuditorPaperless::class, fn (SyncAuditorPaperless $job) => $job->mode === SyncAuditorPaperless::MODE_DOCUMENTS && $job->documentIds === [42]);
    expect(bulkEdits())->toBe([]);

    app()->call([new SyncAuditorPaperless($user->id, SyncAuditorPaperless::MODE_DOCUMENTS, [42]), 'handle']);

    expect(bulkEdits())->toBe([
        ['modify_custom_fields', [42], ['add_custom_fields' => [(string) AUDITOR_YAFFA_FIELD => (string) $transaction->id], 'remove_custom_fields' => []]],
        ['remove_tag', [42], ['tag' => AUDITOR_INBOX_TAG]],
    ]);
});

it('removes the YAFFA ids from the document in Paperless when it is unlinked', function () {
    [$user, $account] = auditorClient();
    $transaction = auditorWithdrawal($user, $account, '2026-10-12', '12.00');
    fakePaperless([paperlessDoc(42, 'Receipt', AUDITOR_INVOICE_TYPE, '2026-10-12', [AUDITOR_YAFFA_FIELD => (string) $transaction->id])]);
    $link = PaperlessDocumentLink::create(['user_id' => $user->id, 'transaction_id' => $transaction->id, 'paperless_document_id' => 42]);
    Queue::fake();

    $this->actingAs($user)->delete(route('reports.auditor.links.destroy', $link))->assertRedirect();

    Queue::assertPushed(SyncAuditorPaperless::class, fn (SyncAuditorPaperless $job) => $job->documentIds === [42]);
    app()->call([new SyncAuditorPaperless($user->id, SyncAuditorPaperless::MODE_DOCUMENTS, [42]), 'handle']);

    expect(bulkEdits())->toBe([
        ['modify_custom_fields', [42], ['add_custom_fields' => [], 'remove_custom_fields' => [AUDITOR_YAFFA_FIELD]]],
    ])->and(PaperlessDocumentLink::count())->toBe(0);
});

it('removes the Inbox tag from bank statements matched to a checkpoint', function () {
    [$user, $account] = auditorClient();
    $client = app(AuditorService::class)->clientFor($user);
    foreach (['2026-08-01' => '100.00', '2026-09-01' => '200.00', '2026-10-01' => '300.00'] as $date => $balance) {
        AccountBalanceCheckpoint::factory()->for($user)->create([
            'account_entity_id' => $account->id, 'checkpoint_date' => $date, 'balance' => $balance, 'checkpoint_type' => 'cash',
        ]);
    }

    $october = paperlessDoc(10, 'statement-12345678-2026-10-01', AUDITOR_STATEMENT_TYPE, '2026-10-02', [], '', AUDITOR_STORAGE_PATH, [AUDITOR_INBOX_TAG]);
    $statements = [
        $october,
        // matched but filed in another storage path: only the Inbox tag goes, the field is left alone
        paperlessDoc(11, 'statement-12345678-2026-09-01', AUDITOR_STATEMENT_TYPE, '2026-09-02', [AUDITOR_YAFFA_FIELD => '123'], '', 8, [AUDITOR_INBOX_TAG]),
        // no checkpoint in November
        paperlessDoc(12, 'statement-12345678-2026-11-01', AUDITOR_STATEMENT_TYPE, '2026-11-02', [], '', AUDITOR_STORAGE_PATH, [AUDITOR_INBOX_TAG]),
        // closing balance differs from August's checkpoint
        paperlessDoc(13, 'statement-12345678-2026-08-01', AUDITOR_STATEMENT_TYPE, '2026-08-02', [AUDITOR_CLOSING_FIELD => 'GBP999.99'], '', AUDITOR_STORAGE_PATH, [AUDITOR_INBOX_TAG]),
        // another account's statement is never touched
        paperlessDoc(14, 'statement-99999999-2026-10-01', AUDITOR_STATEMENT_TYPE, '2026-10-02', [], '', 5, [AUDITOR_INBOX_TAG]),
    ];
    $data = paperlessData([$october, $statements[2], $statements[3]], $statements);

    $plan = collect(app(PaperlessSyncService::class)->plan($user, $client, $data))->keyBy('id');

    expect($plan->keys()->sort()->values()->all())->toBe([10, 11])
        ->and($plan[10]['matched_statement'])->toBeTrue()
        ->and($plan[10]['remove_inbox'])->toBe([AUDITOR_INBOX_TAG])
        ->and($plan[10]['desired'])->toBeNull()
        ->and($plan[10]['current'])->toBeNull()
        ->and($plan[11]['desired'])->toBe('123');

    fakePaperless($statements);
    app(PaperlessSyncService::class)->apply($client, $data, $plan->values()->all());

    expect(bulkEdits())->toBe([
        ['remove_tag', [10, 11], ['tag' => AUDITOR_INBOX_TAG]],
    ]);
});

/**
 * A real (non-schedule) deposit into the user's account.
 */
function auditorDeposit(User $user, AccountEntity $account, string $date, string $amount, ?string $comment = null): Transaction
{
    $transaction = Transaction::factory()->for($user)->deposit($user)->make(['date' => $date, 'comment' => $comment]);
    $transaction->save();
    $transaction->config->update(['account_to_id' => $account->id, 'amount_from' => $amount, 'amount_to' => $amount]);

    return $transaction->fresh();
}

it('checks income against documents the same way as spend', function () {
    [$user, $account] = auditorClient();
    $client = app(AuditorService::class)->clientFor($user);

    $byReference = auditorDeposit($user, $account, '2026-10-05', '150.00', 'Remittance 445566');
    $suggested = auditorDeposit($user, $account, '2026-10-10', '75.25');
    $spend = auditorWithdrawal($user, $account, '2026-10-10', '75.25');

    $data = paperlessData([
        paperlessDoc(1, 'Remittance advice 445566', AUDITOR_INVOICE_TYPE, '2026-10-04', [], 'Paid £150.00'),
        paperlessDoc(2, 'Donation record', AUDITOR_INVOICE_TYPE, '2026-10-09', [], 'Donation £75.25'),
    ]);

    $income = collect(app(AuditorService::class)->incomeChecks($user, $client, $data, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31')))->keyBy('id');

    expect($income->keys()->sort()->values()->all())->toBe(collect([$byReference->id, $suggested->id])->sort()->values()->all())
        ->and($income[$byReference->id]['status'])->toBe('matched')
        ->and(array_column($income[$byReference->id]['documents'], 'id'))->toBe([1])
        ->and($income[$byReference->id]['account'])->toBe($account->name)
        ->and($income[$suggested->id]['status'])->toBe('unmatched')
        ->and(array_column($income[$suggested->id]['suggestions'], 'id'))->toBe([2])
        // spend is checked separately
        ->and($income->has($spend->id))->toBeFalse();

    // the sync writes the deposit's id to its document
    $plan = collect(app(PaperlessSyncService::class)->plan($user, $client, $data))->keyBy('id');
    expect($plan[1]['desired'])->toBe((string) $byReference->id);
});

it('shows the income section on the auditor page', function () {
    [$user, $account] = auditorClient();
    $deposit = auditorDeposit($user, $account, '2026-10-05', '150.00');
    fakePaperless([]);

    $this->actingAs($user)
        ->get(route('reports.auditor', ['from' => '2026-10-01', 'to' => '2026-10-31']))
        ->assertOk()
        ->assertSee('id="auditor-income"', false)
        ->assertSee('dusk="auditor-unmatched-income">1<', false)
        ->assertSee('data-transaction-id="' . $deposit->id . '" data-status="unmatched"', false);
});

it('exempts income from a payer and spend lines in a category, and totals them per rule', function () {
    [$user, $account] = auditorClient();

    $councilPayee = AccountEntity::factory()->asPayee($user)->create(['name' => 'City Council']);
    $otherPayer = AccountEntity::factory()->asPayee($user)->create(['name' => 'Member']);
    $council = auditorDeposit($user, $account, '2026-10-05', '1200.00');
    $council2 = auditorDeposit($user, $account, '2026-10-20', '300.50');
    $other = auditorDeposit($user, $account, '2026-10-06', '50.00');
    foreach ([$council, $council2] as $deposit) {
        $deposit->config->update(['account_from_id' => $councilPayee->id]);
    }
    $other->config->update(['account_from_id' => $otherPayer->id]);

    // a withdrawal with a bank-charge line (exempt by its parent category) and a line that needs a document
    $parent = Category::factory()->for($user)->create(['name' => 'Bank']);
    $charges = Category::factory()->for($user)->create(['name' => 'Charges', 'parent_id' => $parent->id]);
    [$mixed, $lines] = auditorMultiLineWithdrawal($user, $account, '2026-10-10', [['4.50', null], ['20.00', null]]);
    $lines[0]->update(['category_id' => $charges->id]);

    $user->auditorSetting()->update(['exemptions' => [
        ['match' => 'payee', 'id' => $councilPayee->id, 'applies_to' => 'income', 'note' => 'Council allowance, on the bank statement'],
        ['match' => 'category', 'id' => $parent->id, 'applies_to' => 'spend', 'note' => null],
    ]]);

    $service = app(AuditorService::class);
    $client = $service->clientFor($user->fresh());
    $data = paperlessData();
    $from = Carbon::parse('2026-10-01');
    $to = Carbon::parse('2026-10-31');

    $income = collect($service->incomeChecks($user, $client, $data, $from, $to))->keyBy('id');
    $spend = collect($service->spendChecks($user, $client, $data, $from, $to))->keyBy('id');

    expect($client['exemptions'][0]['label'])->toBe('City Council')
        ->and($client['exemptions'][1]['label'])->toBe('Bank')
        ->and($income[$council->id]['status'])->toBe('exempt')
        ->and($income[$council2->id]['status'])->toBe('exempt')
        ->and($income[$other->id]['status'])->toBe('unmatched')
        ->and($spend[$mixed->id]['status'])->toBe('partial')
        ->and(collect($spend[$mixed->id]['items'])->firstWhere('id', $lines[0]->id)['covered_by'])->toBe('exempt')
        ->and(collect($spend[$mixed->id]['items'])->firstWhere('id', $lines[1]->id)['covered_by'])->toBeNull()
        ->and($service->exemptionTotals($income->values()->all()))->toBe([0 => ['transactions' => 2, 'amount' => '1500.50']])
        ->and($service->exemptionTotals($spend->values()->all()))->toBe([1 => ['transactions' => 1, 'amount' => '4.50']]);
});

it('shows exempt transactions and their totals on the auditor page', function () {
    [$user, $account] = auditorClient();
    $councilPayee = AccountEntity::factory()->asPayee($user)->create(['name' => 'City Council']);
    $council = auditorDeposit($user, $account, '2026-10-05', '1200.00');
    $council->config->update(['account_from_id' => $councilPayee->id]);
    $user->auditorSetting()->update(['exemptions' => [
        ['match' => 'payee', 'id' => $councilPayee->id, 'applies_to' => 'both', 'note' => 'Council allowance'],
    ]]);
    fakePaperless([]);

    $this->actingAs($user)
        ->get(route('reports.auditor', ['from' => '2026-10-01', 'to' => '2026-10-31']))
        ->assertOk()
        ->assertSee('dusk="auditor-unmatched-income">0<', false)
        ->assertSee('dusk="auditor-income-exempt"', false)
        ->assertSee('Council allowance')
        ->assertSee('data-transaction-id="' . $council->id . '" data-status="exempt"', false)
        ->assertSee('data-money-amount="1200.00"', false);
});

it('compares each statement\'s closing balance with its checkpoint', function () {
    [$user, $account] = auditorClient();
    $client = app(AuditorService::class)->clientFor($user);
    foreach (['2026-08-01' => '100.00', '2026-09-01' => '200.00', '2026-10-15' => '300.00'] as $date => $balance) {
        AccountBalanceCheckpoint::factory()->for($user)->create([
            'account_entity_id' => $account->id, 'checkpoint_date' => $date, 'balance' => $balance, 'checkpoint_type' => 'cash',
        ]);
    }

    $data = paperlessData(statements: [
        paperlessDoc(1, 'statement-12345678-2026-08-01', AUDITOR_STATEMENT_TYPE, '2026-08-02', [AUDITOR_CLOSING_FIELD => 'GBP100.00']),
        paperlessDoc(2, 'statement-12345678-2026-09-01', AUDITOR_STATEMENT_TYPE, '2026-09-02', [AUDITOR_CLOSING_FIELD => 'GBP212.50']),
        // checkpoint later in the month: paired as the nearest
        paperlessDoc(3, 'statement-12345678-2026-10-01', AUDITOR_STATEMENT_TYPE, '2026-10-02', [AUDITOR_CLOSING_FIELD => 'GBP300.00']),
        // no checkpoint in November: a candidate
        paperlessDoc(4, 'statement-12345678-2026-11-01', AUDITOR_STATEMENT_TYPE, '2026-11-02', [AUDITOR_CLOSING_FIELD => 'GBP450.25']),
        // no closing balance: not a candidate
        paperlessDoc(5, 'statement-12345678-2026-12-01', AUDITOR_STATEMENT_TYPE, '2026-12-02'),
    ]);

    $statements = collect(app(AuditorService::class)->statementChecks($user, $client, $data, Carbon::parse('2026-08-01'), Carbon::parse('2026-12-31')))
        ->flatMap(fn (array $row) => collect($row['statements'])->map(fn (array $statement) => [...$statement, 'status' => $row['status']]))
        ->keyBy('id');

    expect($statements[1]['balance_check'])->toBe('equal')
        ->and($statements[1]['status'])->toBe('ok')
        ->and($statements[2]['balance_check'])->toBe('differs')
        ->and($statements[2]['difference'])->toBe('12.50')
        ->and($statements[2]['status'])->toBe('balance_mismatch')
        ->and($statements[3]['balance_check'])->toBe('equal')
        ->and($statements[3]['checkpoint']['date'])->toBe('2026-10-15')
        ->and($statements[4]['balance_check'])->toBe('no_checkpoint')
        ->and($statements[4]['checkpoint_candidate'])->toBeTrue()
        ->and($statements[4]['status'])->toBe('missing_checkpoint')
        ->and($statements[5]['balance_check'])->toBe('no_balance')
        ->and($statements[5]['checkpoint_candidate'])->toBeFalse();
});

it('adds a checkpoint from a statement, linked to it, and queues its Paperless update', function () {
    [$user, $account] = auditorClient();
    fakePaperless([
        paperlessDoc(4, 'statement-12345678-2026-11-01', AUDITOR_STATEMENT_TYPE, '2026-11-02', [AUDITOR_CLOSING_FIELD => 'GBP-450.25'], '', AUDITOR_STORAGE_PATH, [AUDITOR_INBOX_TAG]),
        paperlessDoc(7, 'Receipt', AUDITOR_INVOICE_TYPE, '2026-11-02'),
    ]);
    Queue::fake();

    $this->actingAs($user)
        ->get(route('reports.auditor', ['from' => '2026-11-01', 'to' => '2026-11-30']))
        ->assertOk()
        ->assertSee('dusk="button-auditor-add-checkpoint-4"', false);

    $this->actingAs($user)
        ->from(route('reports.auditor'))
        ->post(route('reports.auditor.checkpoints.store'), ['paperless_document_id' => 4, 'balance' => '999', 'checkpoint_date' => '2020-01-01'])
        ->assertRedirect(route('reports.auditor'))
        ->assertSessionHasNoErrors();

    // the request's own balance and date are ignored: they come from the statement
    $checkpoint = AccountBalanceCheckpoint::query()->where('user_id', $user->id)->sole();
    expect($checkpoint->account_entity_id)->toBe($account->id)
        ->and($checkpoint->checkpoint_date->toDateString())->toBe('2026-11-01')
        ->and((string) $checkpoint->balance)->toBe('-450.25')
        ->and($checkpoint->checkpoint_type->value)->toBe('cash')
        ->and($checkpoint->source)->toBe('paperless')
        ->and($checkpoint->source_document_id)->toBe('4')
        ->and($checkpoint->active)->toBeTrue();

    Queue::assertPushed(SyncAuditorPaperless::class, fn (SyncAuditorPaperless $job) => $job->documentIds === [4]);

    // not twice for the same date, and never for a document that is not a statement
    $this->actingAs($user)->post(route('reports.auditor.checkpoints.store'), ['paperless_document_id' => 4])
        ->assertSessionHasErrors('paperless_document_id');
    $this->actingAs($user)->post(route('reports.auditor.checkpoints.store'), ['paperless_document_id' => 7])
        ->assertSessionHasErrors('paperless_document_id');

    expect(AccountBalanceCheckpoint::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('does not add checkpoints for users without the auditor', function () {
    auditorClient();
    $other = User::factory()->create();

    $this->actingAs($other)->post(route('reports.auditor.checkpoints.store'), ['paperless_document_id' => 4])->assertNotFound();
});

it('pairs a statement with a checkpoint a few days away across a month end', function () {
    [$user, $account] = auditorClient();
    $client = app(AuditorService::class)->clientFor($user);
    // the statement dated 1 March closes February
    AccountBalanceCheckpoint::factory()->for($user)->create([
        'account_entity_id' => $account->id, 'checkpoint_date' => '2026-02-28', 'balance' => '13641.52', 'checkpoint_type' => 'cash',
    ]);
    $data = paperlessData(statements: [
        paperlessDoc(1, 'statement-12345678-2026-03-01', AUDITOR_STATEMENT_TYPE, '2026-03-02', [AUDITOR_CLOSING_FIELD => 'GBP13641.52']),
    ]);

    $march = collect(app(AuditorService::class)->statementChecks($user, $client, $data, Carbon::parse('2026-03-01'), Carbon::parse('2026-03-31')))->sole();

    expect($march['statements'][0]['balance_check'])->toBe('equal')
        ->and($march['statements'][0]['checkpoint']['date'])->toBe('2026-02-28')
        ->and($march['statements'][0]['checkpoint_candidate'])->toBeFalse()
        ->and(app(AuditorService::class)->checkpointFromStatement($user, $client, $data, 1))->toBeNull();
});

it('ignores inactive checkpoints when cross-referencing statements', function () {
    [$user, $account] = auditorClient();
    $client = app(AuditorService::class)->clientFor($user);
    AccountBalanceCheckpoint::factory()->for($user)->create([
        'account_entity_id' => $account->id, 'checkpoint_date' => '2026-07-28', 'balance' => '999.99', 'checkpoint_type' => 'cash', 'active' => false,
    ]);
    AccountBalanceCheckpoint::factory()->for($user)->create([
        'account_entity_id' => $account->id, 'checkpoint_date' => '2026-07-31', 'balance' => '120.00', 'checkpoint_type' => 'cash',
    ]);
    $data = paperlessData(statements: [
        paperlessDoc(1, 'statement-12345678-2026-07-28', AUDITOR_STATEMENT_TYPE, '2026-07-29', [AUDITOR_CLOSING_FIELD => 'GBP120.00']),
        // only an inactive checkpoint on this date: still a candidate
        paperlessDoc(2, 'statement-12345678-2026-09-01', AUDITOR_STATEMENT_TYPE, '2026-09-02', [AUDITOR_CLOSING_FIELD => 'GBP50.00']),
    ]);
    AccountBalanceCheckpoint::factory()->for($user)->create([
        'account_entity_id' => $account->id, 'checkpoint_date' => '2026-09-01', 'balance' => '50.00', 'checkpoint_type' => 'cash', 'active' => false,
    ]);

    $rows = collect(app(AuditorService::class)->statementChecks($user, $client, $data, Carbon::parse('2026-07-01'), Carbon::parse('2026-09-30')))->keyBy('month');

    expect(array_column($rows['2026-07']['checkpoints'], 'date'))->toBe(['2026-07-31'])
        ->and($rows['2026-07']['statements'][0]['checkpoint']['date'])->toBe('2026-07-31')
        ->and($rows['2026-07']['statements'][0]['balance_check'])->toBe('equal')
        ->and($rows['2026-09']['checkpoints'])->toBe([])
        ->and($rows['2026-09']['statements'][0]['checkpoint_candidate'])->toBeTrue()
        ->and(app(AuditorService::class)->checkpointFromStatement($user, $client, $data, 2))->not->toBeNull();
});

it('checks only the bank statements when the audit is limited to them', function () {
    [$user, $account] = auditorClient();
    $user->auditorSetting()->update(['statements_only' => true, 'storage_path_id' => null]);
    AccountBalanceCheckpoint::factory()->for($user)->create([
        'account_entity_id' => $account->id, 'checkpoint_date' => '2026-10-01', 'balance' => '300.00', 'checkpoint_type' => 'cash',
    ]);
    $withdrawal = auditorWithdrawal($user, $account, '2026-10-25', '219.50', '10001');
    fakePaperless([
        // without a storage path in the settings, a statement is fine in any storage path
        paperlessDoc(10, 'statement-12345678-2026-10-01', AUDITOR_STATEMENT_TYPE, '2026-10-02', [AUDITOR_CLOSING_FIELD => 'GBP300.00'], '', 8),
        paperlessDoc(20, 'Order-10001-', AUDITOR_PROOF_TYPE, '2026-10-25', [AUDITOR_ORDER_FIELD => 10001]),
    ]);

    $this->actingAs($user)
        ->get(route('reports.auditor', ['from' => '2026-10-01', 'to' => '2026-10-31']))
        ->assertOk()
        ->assertSee('data-status="ok"', false)
        ->assertDontSee('id="auditor-proofs"', false)
        ->assertDontSee('id="auditor-spend"', false)
        ->assertDontSee('id="auditor-income"', false)
        ->assertDontSee('name="show_matched"', false);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'storage_path__id'));

    $this->actingAs($user)
        ->post(route('reports.auditor.links.store'), ['transaction_id' => $withdrawal->id, 'paperless_document_id' => 20])
        ->assertNotFound();
    expect(PaperlessDocumentLink::query()->count())->toBe(0);
});

it('only removes Inbox tags from matched statements when the audit is limited to them', function () {
    [$user, $account] = auditorClient();
    $user->auditorSetting()->update(['statements_only' => true, 'yaffa_ids_field_name' => 'Not in Paperless']);
    AccountBalanceCheckpoint::factory()->for($user)->create([
        'account_entity_id' => $account->id, 'checkpoint_date' => '2026-10-01', 'balance' => '300.00', 'checkpoint_type' => 'cash',
    ]);
    // a full audit linked document 20 and wrote its YAFFA ids before the switch
    $withdrawal = auditorWithdrawal($user, $account, '2026-10-25', '219.50');
    PaperlessDocumentLink::query()->create(['user_id' => $user->id, 'transaction_id' => $withdrawal->id, 'paperless_document_id' => 20]);
    fakePaperless([
        paperlessDoc(10, 'statement-12345678-2026-10-01', AUDITOR_STATEMENT_TYPE, '2026-10-02', [AUDITOR_YAFFA_FIELD => '1'], '', AUDITOR_STORAGE_PATH, [AUDITOR_INBOX_TAG]),
        paperlessDoc(11, 'statement-12345678-2026-11-01', AUDITOR_STATEMENT_TYPE, '2026-11-02', [], '', AUDITOR_STORAGE_PATH, [AUDITOR_INBOX_TAG]),
        paperlessDoc(20, 'Receipt', AUDITOR_INVOICE_TYPE, '2026-10-25', [AUDITOR_YAFFA_FIELD => '1,2'], '', AUDITOR_STORAGE_PATH, [AUDITOR_INBOX_TAG]),
    ]);

    (new SyncAuditorPaperless($user->id, SyncAuditorPaperless::MODE_APPLY))->handle(app(AuditorService::class), app(PaperlessSyncService::class));

    expect(app(PaperlessSyncService::class)->status($user->id)['state'])->toBe('done')
        ->and(bulkEdits())->toBe([
            ['remove_tag', [10], ['tag' => AUDITOR_INBOX_TAG]],
        ]);
});

it('opens on the current financial year and lists its months from the one it starts in', function () {
    $this->travelTo('2026-12-03 12:00');
    [$user] = auditorClient();
    $user->update(['financial_year_start' => '2027-04-06', 'start_date' => '2025-01-01', 'language' => 'en']);
    fakePaperless([]);

    $page = $this->actingAs($user)->get(route('reports.auditor'))->assertOk();

    expect($page->viewData('from')->toDateString())->toBe('2026-04-06')
        ->and($page->viewData('to')->toDateString())->toBe('2026-12-03')
        ->and(array_map(fn ($year) => $year->label(), $page->viewData('financialYears')))->toBe(['2026/27', '2025/26', '2024/25'])
        ->and(array_keys($page->viewData('statementYears')[0]['months']))->toBe(
            ['2026-12', '2026-11', '2026-10', '2026-09', '2026-08', '2026-07', '2026-06', '2026-05', '2026-04'],
        );
    $page->assertSee('April 2026');
});

it('splits a range at the start of the financial year', function (?string $startsOn, array $expected) {
    $this->travelTo('2027-06-01 12:00');
    [$user] = auditorClient();
    $user->update(['financial_year_start' => $startsOn]);
    fakePaperless([]);

    $years = $this->actingAs($user)
        ->get(route('reports.auditor', ['from' => '2026-04-06', 'to' => '2027-04-05']))
        ->assertOk()
        ->viewData('statementYears');

    expect(collect($years)->mapWithKeys(fn (array $year) => [$year['year']->label() => [
        array_key_last($year['months']), array_key_first($year['months']), count($year['months']), $year['problems'],
    ]])->all())->toBe($expected);
})->with([
    // April 2027 belongs to the next financial year, which starts after the range ends
    '6 April' => ['2027-04-06', ['2026/27' => ['2026-04', '2027-03', 12, 12]]],
    '1 January' => ['2027-01-01', ['2027' => ['2027-01', '2027-04', 4, 4], '2026' => ['2026-04', '2026-12', 9, 9]]],
    'not set' => [null, ['2027' => ['2027-01', '2027-04', 4, 4], '2026' => ['2026-04', '2026-12', 9, 9]]],
]);
