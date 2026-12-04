<?php

use App\Models\AccountEntity;
use App\Models\AccountGroup;
use App\Models\AuditorSetting;
use App\Models\Category;
use App\Models\Currency;
use App\Models\User;
use App\Services\Auditor\AuditorService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Auditor settings: each user turns the auditor on and stores their Paperless token (encrypted,
 * never returned) and mappings; the Paperless URL is a server setting.
 *
 * @return array{0: User, 1: AccountEntity}
 */
function auditorSettingsUser(): array
{
    $user = User::factory()->create();
    AccountGroup::factory()->for($user)->create();
    Currency::factory()->for($user)->create(['base' => true]);
    $account = AccountEntity::factory()->asAccount($user)->create(['name' => 'Current account']);
    config(['auditor.paperless_url' => 'https://paperless.test']);

    return [$user, $account];
}

/**
 * @return array<string, mixed>
 */
function auditorSettingsPayload(array $overrides = []): array
{
    return [
        'enabled' => true,
        'paperless_token' => 'new-token',
        'storage_path_id' => 8,
        'statement_document_type_id' => 1,
        'statement_account_field_id' => 2,
        'statement_closing_balance_field_id' => 3,
        'statement_title_prefix' => 'statement-',
        'statement_accounts' => [],
        'proof_document_type_id' => null,
        'invoice_document_type_id' => null,
        'order_field_id' => null,
        'cost_centre_field_id' => null,
        'split_cost_centre_labels' => ['SPLIT'],
        'late_claim_date_field_id' => 1,
        'yaffa_ids_field_name' => 'YAFFA Transactions',
        ...$overrides,
    ];
}

it('shows the settings page', function () {
    [$user] = auditorSettingsUser();

    $this->actingAs($user)->get(route('user.auditor-settings'))->assertOk()->assertSee('<auditor-settings>', false);
});

it('saves the settings with an encrypted token that is never returned', function () {
    [$user, $account] = auditorSettingsUser();

    $response = $this->actingAs($user)->putJson(route('api.v1.auditor.settings.update'), auditorSettingsPayload([
        'statement_accounts' => [['label' => ' 11223344 ', 'account_entity_id' => $account->id]],
    ]));

    $response->assertOk()
        ->assertJsonPath('settings.enabled', true)
        ->assertJsonPath('settings.has_token', true)
        ->assertJsonPath('settings.storage_path_id', 8)
        ->assertJsonPath('settings.statement_accounts.0.label', '11223344')
        ->assertJsonPath('paperless_url', 'https://paperless.test')
        ->assertJsonMissingPath('settings.paperless_token');
    expect($response->getContent())->not->toContain('new-token');

    $setting = $user->auditorSetting()->first();
    expect($setting->paperless_token)->toBe('new-token')
        ->and(DB::table('auditor_settings')->value('paperless_token'))->not->toContain('new-token');

    // the auditor now applies to the user
    $client = app(AuditorService::class)->clientFor($user->fresh());
    expect($client['storage_path_id'])->toBe(8)
        ->and($client['statements']['accounts'])->toBe(['11223344' => $account->id])
        ->and(preg_match($client['statements']['title_pattern'], 'statement-11223344-2026-08-31', $match))->toBe(1)
        ->and($match['account'])->toBe('11223344');
});

it('keeps the stored token unless a new one is given or it is cleared', function () {
    [$user] = auditorSettingsUser();
    $this->actingAs($user)->putJson(route('api.v1.auditor.settings.update'), auditorSettingsPayload())->assertOk();

    $this->actingAs($user)->putJson(route('api.v1.auditor.settings.update'), auditorSettingsPayload(['paperless_token' => null, 'storage_path_id' => 9]))->assertOk();
    expect($user->auditorSetting()->first()->paperless_token)->toBe('new-token');

    $this->actingAs($user)->putJson(route('api.v1.auditor.settings.update'), auditorSettingsPayload(['paperless_token' => null, 'clear_token' => true]))
        ->assertOk()
        ->assertJsonPath('settings.has_token', false);
    expect(app(AuditorService::class)->clientFor($user->fresh()))->toBeNull();
});

it('only maps the user\'s own accounts', function () {
    [$user] = auditorSettingsUser();
    [, $otherAccount] = auditorSettingsUser();

    $this->actingAs($user)
        ->putJson(route('api.v1.auditor.settings.update'), auditorSettingsPayload([
            'statement_accounts' => [['label' => '11223344', 'account_entity_id' => $otherAccount->id]],
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('statement_accounts.0.account_entity_id');
});

it('rejects account labels that are not plain account numbers', function () {
    [$user, $account] = auditorSettingsUser();

    $this->actingAs($user)
        ->putJson(route('api.v1.auditor.settings.update'), auditorSettingsPayload([
            'statement_accounts' => [['label' => '(a+)+$', 'account_entity_id' => $account->id]],
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('statement_accounts.0.label');
});

it('quotes the statement title prefix instead of running it as a pattern', function () {
    $setting = new AuditorSetting(['statement_title_prefix' => 'a.(b']);

    expect(preg_match($setting->statementTitlePattern(), 'a.(b123-2026-01-31'))->toBe(1)
        ->and(preg_match($setting->statementTitlePattern(), 'aX(b123-2026-01-31'))->toBe(0);
});

it('does not apply the auditor when it is disabled or has no storage path', function () {
    [$user] = auditorSettingsUser();
    $this->actingAs($user)->putJson(route('api.v1.auditor.settings.update'), auditorSettingsPayload(['enabled' => false]))->assertOk();
    expect(app(AuditorService::class)->clientFor($user->fresh()))->toBeNull();

    $this->actingAs($user)->putJson(route('api.v1.auditor.settings.update'), auditorSettingsPayload(['storage_path_id' => null]))->assertOk();
    expect(app(AuditorService::class)->clientFor($user->fresh()))->toBeNull();

});

it('needs no storage path when only bank statements are checked', function () {
    [$user] = auditorSettingsUser();

    $this->actingAs($user)
        ->putJson(route('api.v1.auditor.settings.update'), auditorSettingsPayload(['statements_only' => true, 'storage_path_id' => null]))
        ->assertOk()
        ->assertJsonPath('settings.statements_only', true);
    expect(app(AuditorService::class)->clientFor($user->fresh())['statements_only'])->toBeTrue();

    // the other checks' settings are kept for switching back
    $this->actingAs($user)
        ->putJson(route('api.v1.auditor.settings.update'), auditorSettingsPayload(['statements_only' => false, 'cost_centre_field_id' => 6]))
        ->assertOk()
        ->assertJsonPath('settings.statements_only', false)
        ->assertJsonPath('settings.cost_centre_field_id', 6)
        ->assertJsonPath('settings.split_cost_centre_labels', ['SPLIT']);
});

it('has no Auditor page without a storage path', function () {
    [$user] = auditorSettingsUser();
    $user->auditorSetting()->create(['enabled' => true, 'paperless_token' => 'token', 'storage_path_id' => null]);

    $this->actingAs($user)->get(route('reports.auditor'))->assertNotFound();
    $this->actingAs($user)->get(route('user.auditor-settings'))->assertOk()->assertDontSee(route('reports.auditor') . '"', false);
});

it('tests the connection with the stored token and lists what it can see', function () {
    [$user] = auditorSettingsUser();
    $this->actingAs($user)->putJson(route('api.v1.auditor.settings.update'), auditorSettingsPayload())->assertOk();

    Http::fake(function (Request $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            str_ends_with($path, '/api/ui_settings/') => Http::response(['user' => ['username' => 'client'], 'permissions' => ['view_document', 'view_tag', 'change_document']]),
            str_ends_with($path, '/api/custom_fields/') => Http::response(['detail' => 'You do not have permission to perform this action.'], 403),
            str_ends_with($path, '/api/tags/') => Http::response(['next' => null, 'results' => [['id' => 2, 'name' => 'Inbox', 'is_inbox_tag' => true], ['id' => 23, 'name' => 'misc', 'is_inbox_tag' => false]]]),
            str_ends_with($path, '/api/storage_paths/') => Http::response(['next' => null, 'results' => []]),
            str_ends_with($path, '/api/document_types/') => Http::response(['next' => null, 'results' => [['id' => 26, 'name' => 'Invoice', 'document_count' => 36]]]),
            str_ends_with($path, '/api/documents/') => Http::response(['count' => 201, 'next' => null, 'results' => []]),
            default => Http::response([], 404),
        };
    });

    $this->actingAs($user)
        ->postJson(route('api.v1.auditor.settings.test'), ['storage_path_id' => 8])
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('username', 'client')
        ->assertJsonPath('missing_permissions', ['custom_fields'])
        ->assertJsonPath('custom_fields', null)
        ->assertJsonPath('document_types.0.name', 'Invoice')
        ->assertJsonPath('inbox_tags', [['id' => 2, 'name' => 'Inbox']])
        ->assertJsonPath('storage_path_documents', 201);

    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Token new-token'));
});

it('reports a token Paperless refuses', function () {
    [$user] = auditorSettingsUser();
    Http::fake(['*' => Http::response(['detail' => 'Invalid token.'], 401)]);

    $this->actingAs($user)
        ->postJson(route('api.v1.auditor.settings.test'), ['paperless_token' => 'bad'])
        ->assertOk()
        ->assertJsonPath('ok', false);
});

it('saves exemption rules for the user\'s own payees and categories only', function () {
    [$user] = auditorSettingsUser();
    $payee = AccountEntity::factory()->asPayee($user)->create(['name' => 'City Council']);
    $category = Category::factory()->for($user)->create(['name' => 'Bank charges']);
    [$other] = auditorSettingsUser();
    $otherPayee = AccountEntity::factory()->asPayee($other)->create();

    $this->actingAs($user)
        ->putJson(route('api.v1.auditor.settings.update'), auditorSettingsPayload(['exemptions' => [
            ['match' => 'payee', 'id' => $payee->id, 'applies_to' => 'income', 'note' => ' Allowance '],
            ['match' => 'category', 'id' => $category->id, 'applies_to' => 'both', 'note' => ''],
        ]]))
        ->assertOk()
        ->assertJsonPath('settings.exemptions.0.note', 'Allowance')
        ->assertJsonPath('settings.exemptions.1.note', null)
        ->assertJsonPath('payees.0.name', 'City Council');

    $this->actingAs($user)
        ->putJson(route('api.v1.auditor.settings.update'), auditorSettingsPayload(['exemptions' => [
            ['match' => 'payee', 'id' => $otherPayee->id, 'applies_to' => 'income'],
        ]]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('exemptions.0.id');

    $this->actingAs($user)
        ->putJson(route('api.v1.auditor.settings.update'), auditorSettingsPayload(['exemptions' => [
            ['match' => 'everything', 'id' => $payee->id, 'applies_to' => 'income'],
        ]]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('exemptions.0.match');
});
